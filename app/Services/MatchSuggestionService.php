<?php

namespace App\Services;

use App\DTO\MatchSuggestionRequestDTO;
use App\DTO\MatchSuggestionResponseDTO;
use App\DTO\PlayerContextDTO;
use App\Enums\PaymentStatusEnum;
use App\Models\MiniParticipant;
use App\Models\MiniTournament;
use App\Models\MiniTournamentSession;
use App\Models\MiniTournamentStaff;
use App\Models\User;
use App\Models\UserSportScore;
use App\Repositories\MatchHistoryRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MatchSuggestionService
{
    public function __construct(
        private MatchHistoryRepository $matchHistoryRepository,
        private SchedulerService $schedulerService,
    ) {}

    /**
     * Generate match suggestion.
     * - Participants list & tier from Frontend (source of truth)
     * - Stats from Database
     * - Gender from Database (not FE)
     *
     * Also seeds a MiniTournamentSession row with the first picked combo so
     * that the very first /regenerate call has a baseline to compare against.
     *
     * FEATURE: Excludes candidates that match existing (pending/playing/completed) matches.
     */
    public function generate(MatchSuggestionRequestDTO $request): MatchSuggestionResponseDTO
    {
        $miniTournamentId = $request->mini_tournament_id;

        // Get mini tournament to check payment requirement and single vs double format
        $miniTournament = MiniTournament::find($miniTournamentId);
        $isSingle = $miniTournament?->isSingleFormat() ?? false;
        $needsPaymentCheck = $miniTournament
            && $miniTournament->has_fee
            && !$miniTournament->auto_split_fee
            && !$miniTournament->use_club_fund;

        // Build player contexts: merge FE tier with DB stats
        $players = $this->buildPlayerContexts($miniTournamentId, $request->participants, $needsPaymentCheck);

        // Apply backup filter
        $players = $this->filterByBackup($players, $request->settings->organizer_as_backup);

        // Load user data with sports for response
        $userDataMap = $this->loadUserDataMap($players);

        // Get signatures of existing matches to avoid duplicates
        $existingSignatures = $this->matchHistoryRepository->getExistingMatchSignatures($miniTournamentId, $isSingle ? 2 : 4);

        // Load session to track tried suggestions (for rotation)
        $session = $this->loadOrCreateSession($miniTournamentId);
        // NOTE: Do NOT clearHistory() here - we want to avoid repeating suggestions
        // from previous rounds. The history is only cleared when rotation wraps around.

        $response = $this->schedulerService->generate(
            $players,
            $request,
            $userDataMap,
            $needsPaymentCheck,
            false,
            $existingSignatures,
            $isSingle
        );

        $this->rememberPickedCombo($response, $session);

        return $response;
    }

    /**
     * Regenerate suggestion - excludes players from previous suggestion and
     * rotates to the next unseen combo.
     *
     * State is persisted in `mini_tournament_sessions`. The caller passes the
     * previous suggestion (so we know where to start from in the rotation
     * cycle); on subsequent calls the state alone is enough.
     *
     * FEATURE: Excludes candidates that match existing (pending/playing/completed) matches.
     */
    public function regenerate(
        MatchSuggestionRequestDTO $request,
        ?MatchSuggestionResponseDTO $previousSuggestion
    ): MatchSuggestionResponseDTO {
        $miniTournamentId = $request->mini_tournament_id;

        Log::info('[MatchSuggestion/regenerate] Request fixed_pairs count: ' . count($request->fixed_pairs));
        foreach ($request->fixed_pairs as $idx => $pair) {
            Log::info("[MatchSuggestion/regenerate] Fixed pair $idx: p1={$pair->player1_id}, p2={$pair->player2_id}");
        }

        // Get mini tournament to check payment requirement and single vs double format
        $miniTournament = MiniTournament::find($miniTournamentId);
        $isSingle = $miniTournament?->isSingleFormat() ?? false;
        $minPlayers = $isSingle ? 2 : 4;
        $needsPaymentCheck = $miniTournament
            && $miniTournament->has_fee
            && !$miniTournament->auto_split_fee
            && !$miniTournament->use_club_fund;

        // Build player contexts (full pool, no exclusion - rotation handles dedup)
        $players = $this->buildPlayerContexts($miniTournamentId, $request->participants, $needsPaymentCheck);

        // Apply backup filter
        $players = $this->filterByBackup($players, $request->settings->organizer_as_backup);

        // Load user data with sports for response
        $userDataMap = $this->loadUserDataMap($players);

        // Get signatures of existing matches to avoid duplicates
        $existingSignatures = $this->matchHistoryRepository->getExistingMatchSignatures($miniTournamentId, $minPlayers);

        $session = $this->loadOrCreateSession($miniTournamentId);

        // Forward-compat: prepend the previous suggestion's signature to history
        // so the very first regenerate() respects the rule "current != previous".
        if ($previousSuggestion && $previousSuggestion->match) {
            $previousSignature = $this->extractSignatureFromResponse($previousSuggestion);
            if ($previousSignature !== null) {
                $session->remember($previousSignature);
            }
        }

        // Enumerate all valid candidates
        $pool = $this->buildPoolForRotation($players, $request, $needsPaymentCheck);

        if (count($pool) < $minPlayers) {
            return $this->schedulerService->generate(
                $players,
                $request,
                $userDataMap,
                $needsPaymentCheck,
                false,
                $existingSignatures,
                $isSingle
            );
        }

        $evaluation = $this->schedulerService->enumerateCandidates($pool, $request, $userDataMap, $existingSignatures, $isSingle);
        $candidates = $evaluation['candidates'];
        $totalCandidates = (int) $evaluation['total_candidates'];

        Log::info('[MatchSuggestion/regenerate] Total candidates after enumerate: ' . count($candidates));
        Log::info('[MatchSuggestion/regenerate] Pool size for rotation: ' . count($pool));

        if (empty($candidates)) {
            return $this->schedulerService->generate(
                $players,
                $request,
                $userDataMap,
                $needsPaymentCheck,
                false,
                $existingSignatures,
                $isSingle
            );
        }

        // Pick the first candidate whose signature is not in the history.
        $picked = null;
        $pickedIndex = -1;
        foreach ($candidates as $idx => $candidate) {
            if (!$session->hasTried($candidate['signature'])) {
                $picked = $candidate;
                $pickedIndex = $idx;
                break;
            }
        }

        // DEBUG: log what we picked (and why earlier candidates were skipped)
        $firstSig = $candidates[0]['signature'] ?? null;
        $firstSat = $candidates[0]['satisfied_fixed_pairs'] ?? 0;
        $pickedSig = $picked['signature'] ?? null;
        $pickedSat = $picked['satisfied_fixed_pairs'] ?? 0;
        Log::info('[MatchSuggestion/regenerate] Picked candidate', [
            'picked_idx' => $pickedIndex,
            'picked_satisfied_pairs' => $pickedSat,
            'picked_signature' => $pickedSig,
            'top_candidate_signature' => $firstSig,
            'top_candidate_satisfied_pairs' => $firstSat,
            'top_skipped_reason' => ($firstSig !== null && $session->hasTried($firstSig)) ? 'history' : 'n/a',
        ]);

        $wrapped = false;

        // If everything's been tried, wrap around: clear history and pick first.
        if ($picked === null) {
            $wrapped = true;
            $session->clearHistory();
            // Re-add only the previous suggestion so we don't immediately
            // repeat it on the wrap-around.
            if ($previousSuggestion && $previousSuggestion->match) {
                $previousSignature = $this->extractSignatureFromResponse($previousSuggestion);
                if ($previousSignature !== null) {
                    $session->remember($previousSignature);
                }
            }
            // Find first candidate again
            foreach ($candidates as $idx => $candidate) {
                if (!$session->hasTried($candidate['signature'])) {
                    $picked = $candidate;
                    $pickedIndex = $idx;
                    break;
                }
            }
        }

        if ($picked === null) {
            // Shouldn't happen unless history contains every signature.
            $picked = $candidates[0];
            $pickedIndex = 0;
        }

        $response = $this->buildRotationResponse($players, $request, $userDataMap, $picked, $pickedIndex, $totalCandidates, $wrapped);

        // Persist new picked combo; bump rotation_index.
        $this->rememberPickedCombo($response, $session);
        $session->rotation_index = ($session->rotation_index ?? 0) + 1;
        $session->last_generated_at = now();
        $session->save();

        return $response;
    }

    /**
     * Helper: build the (real) pool used by the scheduler, mirroring the
     * scheduler's filters but without `exclude_player_ids`. Rotation handles
     * dedup by skipping signatures that were previously returned.
     */
    private function buildPoolForRotation(array $players, MatchSuggestionRequestDTO $request, bool $needsPaymentCheck): array
    {
        // The scheduler exposes buildPool() only privately; use the wrapper
        // generate() to enforce filters via a temporary request.
        // Instead, replicate the filter logic here (kept in sync with SchedulerService::buildPool).
        $pool = [];
        foreach ($players as $player) {
            if ($player->is_absent) {
                continue;
            }
            if ($needsPaymentCheck && $player->payment_status !== null && $player->payment_status !== PaymentStatusEnum::CONFIRMED->value) {
                continue;
            }
            if ($player->is_playing) {
                continue;
            }
            if ($player->skip_next_round) {
                continue;
            }
            if ($request->settings->prevent_three_consecutive && $player->consecutive_count >= 2) {
                continue;
            }
            if (!$request->settings->organizer_as_backup && $player->is_backup) {
                continue;
            }

            $pool[] = $player;
        }

        // Skip exclude_player_ids for rotation - the rotation manager removes
        // candidates by signature, not by hard exclusion.
        // Handle null user_id (guests) - they cannot be excluded by user_id.
        if ($request->exclude_player_ids) {
            $excludeIds = $request->exclude_player_ids;
            $pool = array_filter($pool, function ($p) use ($excludeIds) {
                // Guest has null user_id, cannot be excluded
                if ($p->user_id === null) {
                    return true;
                }

                return !in_array($p->user_id, $excludeIds);
            });
            $pool = array_values($pool);
        }

        $pool = $this->stableShuffle($pool, $request->seed);

        return $pool;
    }

    /**
     * Stable shuffle using a deterministic seed (same as SchedulerService).
     */
    private function stableShuffle(array $pool, ?int $seed): array
    {
        if ($seed === null) {
            return $pool;
        }
        mt_srand($seed);
        $shuffled = $pool;
        for ($i = count($shuffled) - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$shuffled[$i], $shuffled[$j]] = [$shuffled[$j], $shuffled[$i]];
        }
        mt_srand();

        return $shuffled;
    }

    /**
     * Extract the sorted signature from a previous suggestion response.
     * Uses mini_participant_id so guest participants are also captured.
     */
    private function extractSignatureFromResponse(MatchSuggestionResponseDTO $response): ?array
    {
        if (!$response->match) {
            return null;
        }
        $team1Ids = array_column($response->match->team1->members, 'mini_participant_id');
        $team2Ids = array_column($response->match->team2->members, 'mini_participant_id');
        $ids = array_merge($team1Ids, $team2Ids);
        $ids = array_values(array_filter($ids, fn ($v) => $v !== null));
        if (!in_array(count($ids), [2, 4], true)) {
            return null;
        }
        sort($ids);

        return $ids;
    }

    /**
     * Build a MatchSuggestionResponseDTO from a single candidate (used by rotation).
     */
    private function buildRotationResponse(
        array $players,
        MatchSuggestionRequestDTO $request,
        array $userDataMap,
        array $candidate,
        int $selectedOffset,
        int $totalCandidates,
        bool $wrapped,
    ): MatchSuggestionResponseDTO {
        $seed = $request->seed ?? random_int(1, 999999);

        // Compute the full pool (same as scheduler would) so waiting/backup
        // statistics reflect the full rotation pool.
        $pool = $this->buildPoolForRotation($players, $request, false);

        $match = $this->schedulerService->buildMatchDTOForCandidate(
            $candidate['team_a'],
            $candidate['team_b'],
            $userDataMap,
            $candidate['is_high_tier'],
        );

        $selectedIds = array_column(array_merge($candidate['team_a'], $candidate['team_b']), 'user_id');
        $selectedMiniParticipantIds = array_column(array_merge($candidate['team_a'], $candidate['team_b']), 'mini_participant_id');
        $waiting = $this->schedulerService->buildWaitingListPublic($pool, $selectedIds, $selectedMiniParticipantIds);
        $backup = $this->schedulerService->getBackupIfNeededPublic($selectedIds, $request->settings->organizer_as_backup);
        $statistics = $this->schedulerService->calculateStatisticsPublic($match, $pool, $selectedIds, $selectedMiniParticipantIds);

        return new MatchSuggestionResponseDTO(
            match: $match,
            waiting_players: $waiting,
            backup_used: $backup !== null,
            backup_player: $backup,
            statistics: $statistics,
            seed: $seed,
            rules_applied: array_values(array_unique($candidate['rules_applied'] ?? [])),
            messages: $wrapped ? ['Rotation wrapped - showing first combo again.'] : [],
            total_candidates: $totalCandidates,
            selected_offset: $selectedOffset,
            wrapped: $wrapped,
        );
    }

    /**
     * Store the picked combo signature on the session row (idempotent).
     */
    private function rememberPickedCombo(MatchSuggestionResponseDTO $response, MiniTournamentSession $session): void
    {
        $sig = $this->extractSignatureFromResponse($response);
        if ($sig === null) {
            return;
        }
        $session->remember($sig);
        $session->last_generated_at = now();
        $session->save();
    }

    /**
     * Load or create the per-tournament session row.
     */
    private function loadOrCreateSession(int $miniTournamentId): MiniTournamentSession
    {
        return MiniTournamentSession::firstOrCreate(
            ['mini_tournament_id' => $miniTournamentId],
            [
                'tried_suggestions' => [],
                'rotation_index' => 0,
            ],
        );
    }

    /**
     * Build player contexts: merge FE data (tier) with DB data (stats, vndupr).
     *
     * IMPORTANT: Tier is read from Frontend request if provided.
     * Gender is always read from users table (not modify_gender).
     * Guests are included in the pool - they should be treated as normal participants.
     */
    private function buildPlayerContexts(int $miniTournamentId, array $feParticipants, bool $needsPaymentCheck): array
    {
        // FE sends mini_participant_id + tier
        // Create lookup map for tier only
        $feTierMap = [];
        foreach ($feParticipants as $feP) {
            $feTierMap[$feP->mini_participant_id] = $feP->tier;
        }

        // Query DB for participant details
        $participantIds = array_column($feParticipants, 'mini_participant_id');
        $participants = MiniParticipant::where('mini_tournament_id', $miniTournamentId)
            ->whereIn('id', $participantIds)
            ->with(['user:id,full_name,avatar_url,gender', 'guarantor'])
            ->get()
            ->keyBy('id');

        // Query stats from DB
        $playedCounts = $this->matchHistoryRepository->getPlayedCounts($miniTournamentId);
        $consecutiveCounts = $this->matchHistoryRepository->getConsecutiveCounts($miniTournamentId);
        $waitingRounds = $this->matchHistoryRepository->getWaitingRounds($miniTournamentId);
        $lastPlayedRounds = $this->matchHistoryRepository->getLastPlayedRounds($miniTournamentId);
        $partnerHistory = $this->matchHistoryRepository->getPartnerHistory($miniTournamentId);
        $playingParticipants = $this->matchHistoryRepository->getPlayingParticipants($miniTournamentId);

        // Get VN DUPR scores
        $vnduprScores = $this->getVnduprScores($miniTournamentId);

        // Get organizer/staff user IDs for backup flag
        // RBAC v2: include Admin (organizer) + BTC (staff) + Trọng tài (referee)
        $staffUserIds = MiniTournamentStaff::where('mini_tournament_id', $miniTournamentId)
            ->whereIn('role', [
                MiniTournamentStaff::ROLE_ADMIN,
                MiniTournamentStaff::ROLE_STAFF,
                MiniTournamentStaff::ROLE_REFEREE,
            ])
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->toArray();

        $players = [];

        foreach ($feParticipants as $feP) {
            $participant = $participants->get($feP->mini_participant_id);
            if (!$participant) {
                continue;
            }

            $user = $participant->user;
            $userId = $user?->id;

            // Guest: get name from participant data if user is null
            $fullName = $user?->full_name
                ?? $participant->guest_name
                ?? 'Guest';

            $avatarUrl = $user?->avatar_url
                ?? $participant->guest_avatar;

            // Gender: from user.gender (not modify_gender)
            $gender = $user?->gender ?? null;

            // VN DUPR score
            $vnduprScore = $userId ? ($vnduprScores[$userId] ?? null) : null;

            // Partner IDs (now keyed by mini_participant_id)
            $miniParticipantId = $participant->id;
            $partnerIds = $partnerHistory[$miniParticipantId] ?? [];

            // Use tier from Frontend (source of truth), don't recalculate
            $tier = $feP->tier;

            $isPlaying = in_array($miniParticipantId, $playingParticipants);
            $skipNextRound = $participant->skip_next_round ?? false;
            $isAbsent = $participant->is_absent;
            $isBackup = in_array($userId, $staffUserIds);

            $players[] = new PlayerContextDTO(
                mini_participant_id: $miniParticipantId,
                user_id: $userId,
                full_name: $fullName,
                avatar_url: $avatarUrl,
                tier: $tier,
                is_manual_override: true,
                gender: $gender,
                is_guest: $participant->is_guest,
                played_count: $playedCounts[$miniParticipantId] ?? 0,
                consecutive_count: $consecutiveCounts[$miniParticipantId] ?? 0,
                waiting_rounds: $waitingRounds[$miniParticipantId] ?? 0,
                last_played_round: $lastPlayedRounds[$miniParticipantId] ?? null,
                vndupr_score: $vnduprScore,
                partner_ids: $partnerIds,
                is_checked_in: $participant->checked_in_at !== null,
                is_playing: $isPlaying,
                skip_next_round: $skipNextRound,
                is_absent: $isAbsent,
                payment_status: $needsPaymentCheck ? ($participant->payment_status?->value ?? null) : null,
                is_backup: $isBackup,
            );

            // Debug log
            Log::info("[MatchSuggestion] Player: {$fullName} (ID: {$miniParticipantId})", [
                'is_playing' => $isPlaying,
                'skip_next_round' => $skipNextRound,
                'is_absent' => $isAbsent,
                'is_backup' => $isBackup,
                'consecutive_count' => $consecutiveCounts[$miniParticipantId] ?? 0,
            ]);
        }

        Log::info('[MatchSuggestion] Total players built: ' . count($players));
        Log::info('[MatchSuggestion] Playing participants: ' . json_encode($playingParticipants));

        return $players;
    }

    /**
     * Get VN DUPR scores for all participants.
     * Returns array: user_id => score_value
     */
    private function getVnduprScores(int $miniTournamentId): array
    {
        // Get all user IDs from participants
        $participantUserIds = MiniParticipant::where('mini_tournament_id', $miniTournamentId)
            ->whereNotNull('user_id')
            ->where('is_guest', false)
            ->pluck('user_id')
            ->unique()
            ->values()
            ->toArray();

        if (empty($participantUserIds)) {
            return [];
        }

        // Get user_sport IDs for these users (sport_id = 1 for Pickleball)
        $userSportIds = DB::table('user_sport')
            ->whereIn('user_id', $participantUserIds)
            ->where('sport_id', 1)
            ->pluck('id')
            ->values()
            ->toArray();

        if (empty($userSportIds)) {
            return [];
        }

        // Get latest VN DUPR scores
        $scores = UserSportScore::whereIn('user_sport_id', $userSportIds)
            ->where('score_type', 'vndupr_score')
            ->get()
            ->groupBy(fn ($s) => $s->userSport?->user_id)
            ->map(fn ($col) => $col->sortByDesc('created_at')->first()?->score_value)
            ->filter()
            ->toArray();

        return $scores;
    }

    /**
     * Load user data with sports for response formatting.
     *
     * @param  PlayerContextDTO[]  $players
     * @return array [user_id => ['visibility' => string, 'sports' => array]]
     */
    private function loadUserDataMap(array $players): array
    {
        $userIds = array_filter(array_column($players, 'user_id'));

        if (empty($userIds)) {
            return [];
        }

        $users = User::whereIn('id', $userIds)
            ->with('sports.scores')
            ->get()
            ->keyBy('id');

        $userDataMap = [];
        foreach ($players as $player) {
            if (!$player->user_id) {
                continue;
            }

            $user = $users->get($player->user_id);
            if (!$user) {
                continue;
            }

            $sports = [];
            foreach ($user->sports as $userSport) {
                $scores = [];
                foreach ($userSport->scores as $score) {
                    $scores[$score->score_type] = (string) $score->score_value;
                }

                $sports[] = [
                    'sport_id' => $userSport->sport_id,
                    'scores' => [
                        'personal_score' => $scores['personal_score'] ?? '0.000',
                        'dupr_score' => $scores['dupr_score'] ?? '0.000',
                        'vndupr_score' => $scores['vndupr_score'] ?? '0.000',
                        'trinh_score' => $scores['trinh_score'] ?? '0.000',
                    ],
                ];
            }

            $userDataMap[$player->user_id] = [
                'visibility' => $user->visibility ?? 'open',
                'sports' => $sports,
            ];
        }

        return $userDataMap;
    }

    private function filterByBackup(array $players, bool $organizerAsBackup): array
    {
        if (!$organizerAsBackup) {
            return array_values(array_filter($players, fn ($p) => !$p->is_backup));
        }

        return $players;
    }
}
