<?php

namespace App\Services\Mlp;

use App\Http\Controllers\MatchesController;
use App\Models\Matches;
use App\Models\MatchMlpGame;
use App\Models\MatchMlpGameEvent;
use App\Models\MatchResult;
use App\Models\Team;
use App\Models\User;
use App\Services\Dispatch\DispatchScoreValidator;
use App\Services\TournamentRealtimeService;
use App\Services\TournamentScoringTypeInferrer;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class MlpMatchService
{
    public function __construct(
        private DispatchScoreValidator $scoreValidator,
    ) {}

    /**
     * Khởi tạo sẵn các game con theo luật MLP của giải nếu trận chưa có game nào.
     */
    public function ensureGamesInitialized(Matches $match): void
    {
        if ($match->mlpGames()->exists()) {
            return;
        }
        $rules = $this->resolveRules($match);
        foreach ($rules['games'] as $g) {
            MatchMlpGame::firstOrCreate(
                [
                    'parent_match_id' => $match->id,
                    'game_no' => (int) $g['game_no'],
                ],
                [
                    'game_type' => $g['type'],
                    'status' => MatchMlpGame::STATUS_PENDING,
                ]
            );
        }
    }

    /**
     * Lấy chi tiết trận MLP kèm đội hình (có giới tính + cảnh báo mềm), danh sách game con và luật MLP.
     *
     * @return array<string, mixed>
     */
    public function getMatchDetail(Matches $match): array
    {
        $match->loadMissing([
            'tournamentType.tournament',
            'homeTeam.members',
            'homeTeam.guestMembers.participant',
            'awayTeam.members',
            'awayTeam.guestMembers.participant',
            'referee',
            'legReferee',
            'confirmedBy',
            'tournamentCourt',
            'results',
            'mlpGames',
        ]);

        $this->ensureGamesInitialized($match);
        $match->load('mlpGames');

        $rules = $this->resolveRules($match);
        $homeRoster = $this->buildTeamRoster($match->homeTeam, $rules);
        $awayRoster = $this->buildTeamRoster($match->awayTeam, $rules);

        $regularCount = count($rules['games']);
        $regularGames = $match->mlpGames->filter(fn (MatchMlpGame $g) => !$g->isDreamBreaker())->values();
        $dbGame = $match->mlpGames->first(fn (MatchMlpGame $g) => $g->isDreamBreaker());

        [$homeRegWins, $awayRegWins, $doneRegularCount] = $this->countRegularWins($regularGames, $match);
        $isTiedAfterRegular = $doneRegularCount === $regularCount && $homeRegWins === $awayRegWins && $regularCount > 0;
        $dbRequired = $isTiedAfterRegular && (bool) ($rules['db_enabled'] ?? true);

        $gamesPayload = $match->mlpGames->map(function (MatchMlpGame $g) use ($homeRoster, $awayRoster) {
            return [
                'id' => $g->id,
                'game_no' => $g->game_no,
                'game_type' => $g->game_type,
                'type_label' => $g->type_label,
                'home_player_ids' => $g->home_player_ids ?? [],
                'away_player_ids' => $g->away_player_ids ?? [],
                'score_a' => (int) $g->score_a,
                'score_b' => (int) $g->score_b,
                'winner_team_id' => $g->winner_team_id,
                'status' => $g->status,
                'completed_at' => $g->completed_at?->toISOString(),
                'lineup_warnings' => [
                    'home' => $this->checkLineupWarnings($g->game_type, $g->home_player_ids ?? [], $homeRoster['members']),
                    'away' => $this->checkLineupWarnings($g->game_type, $g->away_player_ids ?? [], $awayRoster['members']),
                ],
            ];
        })->values();

        $refUser = $match->leg == 1 ? $match->referee : ($match->legReferee ?? $match->referee);
        $refId = $match->leg == 1 ? $match->referee_id : ($match->leg_referee_id ?? $match->referee_id);
        $courtNumber = $match->court ?? $match->tournamentCourt?->sort_order;
        $sets = $match->results->isEmpty()
            ? (object) []
            : $match->results
                ->groupBy('set_number')
                ->mapWithKeys(fn ($setGroup, $setNumber) => [
                    'set_' . $setNumber => $setGroup->map(fn ($r) => [
                        'team_id' => $r->team_id,
                        'score' => $r->score,
                        'won_match' => $r->won_match,
                    ])->values(),
                ])
                ->toArray();

        $legsPayload = [
            [
                'id' => $match->id,
                'leg' => (int) ($match->leg ?? 1),
                'status' => $match->status,
                'live_status' => $match->live_status,
                'is_completed' => $match->status === Matches::STATUS_COMPLETED,
                'confirmed_at' => ($match->confirmed_at ?? $match->finished_at)?->toIso8601String(),
                'confirmed_by' => $match->confirmedBy ? ['id' => $match->confirmedBy->id, 'name' => $match->confirmedBy->full_name] : null,
                'court' => $courtNumber,
                'court_id' => $match->court_id,
                'court_name' => $match->tournamentCourt?->name,
                'scheduled_at' => $match->scheduled_at,
                'referee_id' => $refId,
                'referee' => $refUser ? ['id' => $refUser->id, 'name' => $refUser->full_name] : null,
                'sets' => $sets,
            ],
        ];

        return [
            'match' => [
                'id' => $match->id,
                'status' => $match->status,
                'live_status' => $match->live_status,
                'winner_id' => $match->winner_id,
                'decided_by' => $match->decided_by,
                'court' => $courtNumber,
                'court_id' => $match->court_id,
                'court_name' => $match->tournamentCourt?->name,
                'scheduled_at' => $match->scheduled_at,
                'referee_id' => $refId,
                'referee' => $refUser ? ['id' => $refUser->id, 'name' => $refUser->full_name] : null,
                'confirmed_at' => ($match->confirmed_at ?? $match->finished_at)?->toIso8601String(),
                'confirmed_by' => $match->confirmedBy ? ['id' => $match->confirmedBy->id, 'name' => $match->confirmedBy->full_name] : null,
                'mlp_home_games_won' => (int) ($match->mlp_home_games_won ?? $homeRegWins),
                'mlp_away_games_won' => (int) ($match->mlp_away_games_won ?? $awayRegWins),
                'home_team_confirm' => (int) $match->home_team_confirm,
                'away_team_confirm' => (int) $match->away_team_confirm,
                'is_final' => (bool) $match->isFinal(),
                'is_third_place' => (bool) $match->is_third_place,
                'locked' => $match->status === Matches::STATUS_COMPLETED,
            ],
            'legs' => $legsPayload,
            'mlp_rules' => $rules,
            'dreambreaker_required' => $dbRequired || ($dbGame !== null),
            'home_team' => $homeRoster,
            'away_team' => $awayRoster,
            'games' => $gamesPayload,
        ];
    }

    /**
     * Lưu đội hình 1 game con (2+2 cho game thường, thứ tự 4+4 cho DreamBreaker).
     * Sai giới tính chỉ trả cảnh báo mềm, vẫn cho lưu theo SPEC Mục 2 & 6.
     */
    public function saveGameLineup(
        Matches $match,
        int $gameNo,
        array $homePlayerIds,
        array $awayPlayerIds,
        User $actor
    ): array {
        if ($match->status === Matches::STATUS_COMPLETED) {
            throw new RuntimeException('MATCH_LOCKED', 409);
        }

        $this->ensureGamesInitialized($match);
        $rules = $this->resolveRules($match);
        $regularCount = count($rules['games']);

        $game = MatchMlpGame::firstOrCreate(
            ['parent_match_id' => $match->id, 'game_no' => $gameNo],
            [
                'game_type' => $gameNo > $regularCount ? MatchMlpGame::TYPE_DREAMBREAKER : ($rules['games'][$gameNo - 1]['type'] ?? MatchMlpGame::TYPE_MIXED),
                'status' => MatchMlpGame::STATUS_PENDING,
            ]
        );

        $game->update([
            'home_player_ids' => array_values($homePlayerIds),
            'away_player_ids' => array_values($awayPlayerIds),
            'referee_id' => $game->referee_id ?? $actor->id,
        ]);

        return $this->getMatchDetail($match->fresh());
    }

    /**
     * Đẩy lô sự kiện chấm của game con (idempotent theo seq — SPEC Mục 7.2 & 7.3).
     *
     * @param  array<int, array<string, mixed>>  $events
     */
    public function pushGameEvents(Matches $match, int $gameNo, array $events, User $actor): array
    {
        if ($match->status === Matches::STATUS_COMPLETED) {
            throw new RuntimeException('MATCH_LOCKED', 409);
        }

        $this->ensureGamesInitialized($match);
        $rules = $this->resolveRules($match);
        $regularCount = count($rules['games']);

        $game = MatchMlpGame::firstOrCreate(
            ['parent_match_id' => $match->id, 'game_no' => $gameNo],
            [
                'game_type' => $gameNo > $regularCount ? MatchMlpGame::TYPE_DREAMBREAKER : ($rules['games'][$gameNo - 1]['type'] ?? MatchMlpGame::TYPE_MIXED),
                'status' => MatchMlpGame::STATUS_PLAYING,
            ]
        );

        $savedCount = 0;
        DB::transaction(function () use ($game, $events, &$savedCount) {
            foreach ($events as $ev) {
                $seq = (int) ($ev['seq'] ?? 0);
                if ($seq <= 0) {
                    continue;
                }
                MatchMlpGameEvent::updateOrCreate(
                    ['match_mlp_game_id' => $game->id, 'seq' => $seq],
                    [
                        'event_type' => (string) ($ev['event_type'] ?? 'rally'),
                        'payload' => $ev['payload'] ?? [],
                        'client_ts' => isset($ev['ts']) ? (int) $ev['ts'] : null,
                    ]
                );
                $savedCount++;
            }

            if ($game->status === MatchMlpGame::STATUS_PENDING && $savedCount > 0) {
                $game->update(['status' => MatchMlpGame::STATUS_PLAYING]);
            }
        });

        return [
            'game_id' => $game->id,
            'game_no' => $game->game_no,
            'events_synced' => $savedCount,
            'total_events' => $game->events()->count(),
        ];
    }

    /**
     * Lưu điểm các game con của trận MLP (nhập tay từ popup hoặc trọng tài gửi chờ BTC xác nhận).
     *
     * @param  array<int, array<string, mixed>>  $gamesInput
     */
    public function saveGames(
        Matches $match,
        array $gamesInput,
        User $actor,
        bool $submitForConfirm = false,
        array $meta = []
    ): array {
        if ($match->status === Matches::STATUS_COMPLETED) {
            throw new RuntimeException('MATCH_LOCKED', 409);
        }

        $match->loadMissing(['tournamentType.tournament', 'homeTeam', 'awayTeam']);
        $rules = $this->resolveRules($match);
        $regularCount = count($rules['games']);
        $majorityTarget = (int) floor($regularCount / 2) + 1;
        $playAll = (bool) ($rules['play_all'] ?? true);
        $dbEnabled = (bool) ($rules['db_enabled'] ?? true);

        return DB::transaction(function () use (
            $match,
            $gamesInput,
            $actor,
            $submitForConfirm,
            $meta,
            $rules,
            $regularCount,
            $majorityTarget,
            $playAll,
            $dbEnabled
        ) {
            $this->ensureGamesInitialized($match);

            foreach ($gamesInput as $row) {
                $isDbByType = (($row['game_type'] ?? null) === MatchMlpGame::TYPE_DREAMBREAKER);
                $gameNo = (int) ($row['game_no'] ?? ($isDbByType ? ($regularCount + 1) : 0));
                if ($isDbByType && ($gameNo < 1 || $gameNo > $regularCount + 1)) {
                    $gameNo = $regularCount + 1;
                }
                if ($gameNo < 1 || $gameNo > $regularCount + 1) {
                    continue;
                }

                $isDb = $gameNo > $regularCount || $isDbByType;
                $gameType = $isDb
                    ? MatchMlpGame::TYPE_DREAMBREAKER
                    : ($row['game_type'] ?? $rules['games'][$gameNo - 1]['type'] ?? MatchMlpGame::TYPE_MIXED);

                $game = MatchMlpGame::firstOrCreate(
                    ['parent_match_id' => $match->id, 'game_no' => $gameNo],
                    ['game_type' => $gameType, 'status' => MatchMlpGame::STATUS_PENDING]
                );

                $scoreA = isset($row['score_a']) ? (int) $row['score_a'] : (int) $game->score_a;
                $scoreB = isset($row['score_b']) ? (int) $row['score_b'] : (int) $game->score_b;
                $reqStatus = $row['status'] ?? null;

                $update = [
                    'game_type' => $gameType,
                    'score_a' => max(0, $scoreA),
                    'score_b' => max(0, $scoreB),
                    'referee_id' => $actor->id,
                ];
                if (array_key_exists('home_player_ids', $row) && is_array($row['home_player_ids'])) {
                    $update['home_player_ids'] = array_values(array_filter($row['home_player_ids'], fn ($id) => $id !== null && $id !== ''));
                }
                if (array_key_exists('away_player_ids', $row) && is_array($row['away_player_ids'])) {
                    $update['away_player_ids'] = array_values(array_filter($row['away_player_ids'], fn ($id) => $id !== null && $id !== ''));
                }

                if ($reqStatus === MatchMlpGame::STATUS_SKIPPED) {
                    $update['status'] = MatchMlpGame::STATUS_SKIPPED;
                    $update['winner_team_id'] = null;
                    $update['completed_at'] = null;
                } elseif ($scoreA > 0 || $scoreB > 0 || $reqStatus === MatchMlpGame::STATUS_DONE) {
                    $targetPts = $isDb ? (int) $rules['db_to'] : (int) $rules['game_to'];
                    $winBy = $isDb ? (int) $rules['db_win_by'] : (int) $rules['win_by'];
                    $check = $this->validateMlpGameScore($scoreA, $scoreB, $targetPts, $winBy);

                    if ($check['valid']) {
                        $update['status'] = MatchMlpGame::STATUS_DONE;
                        $update['winner_team_id'] = $check['winner'] === 'A' ? $match->home_team_id : $match->away_team_id;
                        $update['completed_at'] = $game->completed_at ?? now();
                    } elseif ($reqStatus === MatchMlpGame::STATUS_DONE) {
                        throw ValidationException::withMessages([
                            "games.{$gameNo}" => ["Game {$gameNo}: {$check['error']}"],
                        ]);
                    } else {
                        $update['status'] = MatchMlpGame::STATUS_PLAYING;
                        $update['winner_team_id'] = null;
                    }
                } else {
                    $update['status'] = MatchMlpGame::STATUS_PENDING;
                    $update['winner_team_id'] = null;
                }

                $game->update($update);
            }

            // Recompute parent match tally + auto-skip / auto-spawn DreamBreaker
            $allGames = $match->mlpGames()->orderBy('game_no')->get();
            $regularGames = $allGames->filter(fn (MatchMlpGame $g) => !$g->isDreamBreaker())->values();
            [$homeWins, $awayWins, $doneRegular] = $this->countRegularWins($regularGames, $match);

            // Luật "Dừng khi thắng 3 game" (play_all = false): game chưa đánh -> skipped
            if (!$playAll && ($homeWins >= $majorityTarget || $awayWins >= $majorityTarget)) {
                foreach ($regularGames as $rg) {
                    if ($rg->status === MatchMlpGame::STATUS_PENDING) {
                        $rg->update(['status' => MatchMlpGame::STATUS_SKIPPED, 'winner_team_id' => null]);
                    }
                }
            }

            // Hòa sau các game thường (ví dụ 2-2) + bật DreamBreaker -> tạo dòng DreamBreaker
            $dbGame = $allGames->first(fn (MatchMlpGame $g) => $g->isDreamBreaker());
            if ($doneRegular === $regularCount && $homeWins === $awayWins && $dbEnabled) {
                if (!$dbGame) {
                    $dbGame = MatchMlpGame::create([
                        'parent_match_id' => $match->id,
                        'game_no' => $regularCount + 1,
                        'game_type' => MatchMlpGame::TYPE_DREAMBREAKER,
                        'status' => MatchMlpGame::STATUS_PENDING,
                    ]);
                }
            }

            // Tính tổng game thắng (DreamBreaker tính là +1 game thắng — SPEC Mục 5.4)
            $totalHomeWins = $homeWins;
            $totalAwayWins = $awayWins;
            $decidedBy = null;
            $winnerId = null;

            if ($dbGame && $dbGame->status === MatchMlpGame::STATUS_DONE && $dbGame->winner_team_id) {
                if ((int) $dbGame->winner_team_id === (int) $match->home_team_id) {
                    $totalHomeWins++;
                } elseif ((int) $dbGame->winner_team_id === (int) $match->away_team_id) {
                    $totalAwayWins++;
                }
                $decidedBy = 'dreambreaker';
                $winnerId = $dbGame->winner_team_id;
            } elseif ($homeWins > $awayWins && ($doneRegular === $regularCount || (!$playAll && $homeWins >= $majorityTarget))) {
                $decidedBy = 'games';
                $winnerId = $match->home_team_id;
            } elseif ($awayWins > $homeWins && ($doneRegular === $regularCount || (!$playAll && $awayWins >= $majorityTarget))) {
                $decidedBy = 'games';
                $winnerId = $match->away_team_id;
            }

            // Đồng bộ sang match_results để toàn bộ BXH (StandingsService / GroupStandingRanker / BracketService)
            // tự động cộng đúng Game thắng (kể cả DB = +1) và Hiệu số điểm (kể cả điểm DB)!
            $this->syncGamesToMatchResults($match, $match->mlpGames()->orderBy('game_no')->get(), confirmed: false);

            $matchUpdate = [
                'mlp_home_games_won' => $totalHomeWins,
                'mlp_away_games_won' => $totalAwayWins,
                'decided_by' => $decidedBy,
                'winner_id' => $winnerId,
            ];

            if (array_key_exists('court', $meta)) {
                $matchUpdate['court'] = $meta['court'];
            }
            if (array_key_exists('court_id', $meta)) {
                $matchUpdate['court_id'] = $meta['court_id'];
            }
            if (array_key_exists('referee_id', $meta)) {
                if ((int) ($match->leg ?? 1) > 1) {
                    $matchUpdate['leg_referee_id'] = $meta['referee_id'];
                } else {
                    $matchUpdate['referee_id'] = $meta['referee_id'];
                }
            }

            if ($submitForConfirm) {
                if (!$winnerId && !($doneRegular === $regularCount && $homeWins === $awayWins && !$dbEnabled)) {
                    throw ValidationException::withMessages([
                        'games' => ['Trận MLP chưa có đội thắng (cần hoàn thành các game hoặc DreamBreaker).'],
                    ]);
                }
                $matchUpdate['status'] = Matches::STATUS_PENDING_CONFIRMATION;
                $matchUpdate['live_status'] = Matches::LIVE_STATUS_FINISHED;
                $matchUpdate['submitted_by'] = $actor->id;
                $matchUpdate['submitted_at'] = now();
            }

            $match->update($matchUpdate);

            return $this->getMatchDetail($match->fresh());
        });
    }

    /**
     * BTC xác nhận trận cha MLP (khóa mọi game con, cập nhật BXH & đẩy nhánh knockout).
     */
    public function confirmMatch(Matches $match, ?array $gamesInput, User $btc, array $meta = []): array
    {
        if ($match->status === Matches::STATUS_COMPLETED) {
            throw new RuntimeException('ALREADY_CONFIRMED', 409);
        }

        if (($gamesInput !== null && !empty($gamesInput)) || !empty($meta)) {
            $this->saveGames($match, $gamesInput ?? [], $btc, submitForConfirm: false, meta: $meta);
            $match->refresh();
        }

        $rules = $this->resolveRules($match);
        $dbEnabled = (bool) ($rules['db_enabled'] ?? true);

        if (!$match->winner_id && $dbEnabled) {
            throw ValidationException::withMessages([
                'games' => ['Chưa xác định được đội thắng trận MLP. Vui lòng hoàn thành các game (hoặc DreamBreaker) trước khi xác nhận.'],
            ]);
        }

        $wasFinalBeforeConfirm = $match->isFinal();

        DB::transaction(function () use ($match, $btc) {
            $allGames = $match->mlpGames()->orderBy('game_no')->get();
            $this->syncGamesToMatchResults($match, $allGames, confirmed: true);

            $match->update([
                'status' => Matches::STATUS_COMPLETED,
                'live_status' => Matches::LIVE_STATUS_FINISHED,
                'home_team_confirm' => 1,
                'away_team_confirm' => 1,
                'confirmed_by' => $btc->id,
                'confirmed_at' => now(),
                'finished_at' => $match->finished_at ?? now(),
            ]);
        });

        $fresh = $match->fresh(['tournamentType.tournament', 'group', 'results', 'mlpGames']);
        if ($wasFinalBeforeConfirm) {
            $fresh->setIsFinalOverride(true);
        }

        // Đẩy đội nhất/nhì bảng vào vòng knockout (Mixed) hoặc đẩy đội thắng/thua sang vòng tiếp theo (Elimination)
        if ($fresh->tournamentType) {
            app(MatchesController::class)->advanceAfterMatchCompleted($fresh, $fresh->winner_id);
        }

        try {
            if ($fresh->tournamentType) {
                $tId = $fresh->tournamentType->tournament_id;
                TournamentRealtimeService::broadcastScheduleUpdated($tId, $fresh->tournament_type_id, 'match_confirmed', $fresh);
                TournamentRealtimeService::broadcastStandingsUpdated($tId, $fresh->tournament_type_id, 'match_confirmed');
            }
        } catch (Throwable $e) {
            // Không chặn kết quả confirm nếu realtime gặp sự cố
        }

        return $this->getMatchDetail($fresh);
    }

    /**
     * Kiểm tra tỉ số game MLP: chỉ chặn đầu tối thiểu (>= targetPoints, >= winBy, không hòa),
     * không chặn chặt hiệu số khi vượt mốc (vd 12-10, 13-9 đều hợp lệ).
     *
     * @return array{valid: bool, error: ?string, winner: ?string}
     */
    private function validateMlpGameScore(int $scoreA, int $scoreB, int $targetPoints, int $winBy): array
    {
        if ($scoreA < 0 || $scoreB < 0) {
            return ['valid' => false, 'error' => 'Điểm số không được âm', 'winner' => null];
        }
        if ($scoreA === $scoreB) {
            return ['valid' => false, 'error' => 'Hai đội không thể bằng điểm', 'winner' => null];
        }

        $high = max($scoreA, $scoreB);
        $low = min($scoreA, $scoreB);

        if ($high < $targetPoints) {
            return ['valid' => false, 'error' => "Chưa đủ {$targetPoints} điểm", 'winner' => null];
        }
        if (($high - $low) < $winBy) {
            return ['valid' => false, 'error' => "Chưa cách {$winBy} điểm", 'winner' => null];
        }

        return [
            'valid' => true,
            'error' => null,
            'winner' => $scoreA > $scoreB ? 'A' : 'B',
        ];
    }

    /**
     * Đếm số nam/nữ và cảnh báo mềm cho 1 đội theo luật MLP của giải (SPEC Mục 5.1).
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public function buildTeamRoster(?Team $team, array $rules): array
    {
        if (!$team) {
            return [
                'id' => null,
                'name' => 'Chưa xác định',
                'members' => [],
                'male_count' => 0,
                'female_count' => 0,
                'gender_warnings' => [],
            ];
        }

        $members = [];
        $maleCount = 0;
        $femaleCount = 0;

        foreach ($team->members ?? [] as $u) {
            $g = $this->normalizeGender($u->gender ?? null);
            if ($g === 'male') {
                $maleCount++;
            } elseif ($g === 'female') {
                $femaleCount++;
            }
            $members[] = [
                'id' => 'u:' . $u->id,
                'user_id' => $u->id,
                'name' => $u->full_name,
                'avatar' => $u->avatar_url ?? null,
                'gender' => $g,
                'is_guest' => false,
            ];
        }

        foreach ($team->guestMembers ?? [] as $gm) {
            $g = $this->normalizeGender($gm->gender ?? $gm->participant?->guest_gender ?? null);
            if ($g === 'male') {
                $maleCount++;
            } elseif ($g === 'female') {
                $femaleCount++;
            }
            $members[] = [
                'id' => 'g:' . $gm->id,
                'user_id' => null,
                'name' => $gm->name ?? $gm->participant?->guest_name ?? 'Khách',
                'avatar' => null,
                'gender' => $g,
                'is_guest' => true,
            ];
        }

        $gameTypes = collect($rules['games'] ?? [])->pluck('type')->all();
        $warnings = [];
        if (in_array(MatchMlpGame::TYPE_WOMEN, $gameTypes, true) && $femaleCount < 2) {
            $warnings[] = 'Thiếu nữ';
        }
        if (in_array(MatchMlpGame::TYPE_MEN, $gameTypes, true) && $maleCount < 2) {
            $warnings[] = 'Thiếu nam';
        }
        if (in_array(MatchMlpGame::TYPE_MIXED, $gameTypes, true) && ($maleCount < 1 || $femaleCount < 1)) {
            if ($femaleCount < 1 && !in_array('Thiếu nữ', $warnings, true)) {
                $warnings[] = 'Thiếu nữ';
            }
            if ($maleCount < 1 && !in_array('Thiếu nam', $warnings, true)) {
                $warnings[] = 'Thiếu nam';
            }
        }

        return [
            'id' => $team->id,
            'name' => $team->name,
            'members' => $members,
            'male_count' => $maleCount,
            'female_count' => $femaleCount,
            'gender_summary' => "{$maleCount} nam · {$femaleCount} nữ",
            'gender_warnings' => $warnings,
        ];
    }

    /**
     * Cảnh báo mềm nếu chọn sai giới tính cho loại game (không chặn lưu).
     *
     * @param  array<int, string|int>  $playerIds
     * @param  array<int, array<string, mixed>>  $rosterMembers
     * @return array<int, string>
     */
    protected function checkLineupWarnings(string $gameType, array $playerIds, array $rosterMembers): array
    {
        if (empty($playerIds) || $gameType === MatchMlpGame::TYPE_DREAMBREAKER) {
            return [];
        }

        $byId = collect($rosterMembers)->keyBy('id');
        $byUserId = collect($rosterMembers)->whereNotNull('user_id')->keyBy('user_id');

        $genders = [];
        foreach ($playerIds as $pid) {
            $m = $byId->get((string) $pid) ?? $byUserId->get((int) $pid);
            if ($m) {
                $genders[] = $m['gender'];
            }
        }

        $warnings = [];
        if ($gameType === MatchMlpGame::TYPE_WOMEN && in_array('male', $genders, true)) {
            $warnings[] = 'Có VĐV nam trong game Đôi nữ';
        } elseif ($gameType === MatchMlpGame::TYPE_MEN && in_array('female', $genders, true)) {
            $warnings[] = 'Có VĐV nữ trong game Đôi nam';
        } elseif ($gameType === MatchMlpGame::TYPE_MIXED && count($genders) >= 2) {
            if (!in_array('male', $genders, true) || !in_array('female', $genders, true)) {
                $warnings[] = 'Đôi nam nữ cần 1 nam + 1 nữ';
            }
        }

        return $warnings;
    }

    protected function resolveRules(Matches $match): array
    {
        if ($match->tournamentType) {
            return $match->tournamentType->getMlpRules();
        }

        return app(TournamentScoringTypeInferrer::class)->defaultMlpConfig();
    }

    protected function countRegularWins($regularGames, Matches $match): array
    {
        $homeWins = 0;
        $awayWins = 0;
        $doneCount = 0;

        foreach ($regularGames as $g) {
            if ($g->status === MatchMlpGame::STATUS_DONE) {
                $doneCount++;
                if ((int) $g->winner_team_id === (int) $match->home_team_id) {
                    $homeWins++;
                } elseif ((int) $g->winner_team_id === (int) $match->away_team_id) {
                    $awayWins++;
                }
            }
        }

        return [$homeWins, $awayWins, $doneCount];
    }

    /**
     * Đồng bộ các game con đã đấu (kể cả DreamBreaker) sang bảng match_results (set_number = game_no)
     * để BXH tính đúng Game thắng (+1 cho DB) và Hiệu số điểm (cộng cả điểm DB).
     */
    protected function syncGamesToMatchResults(Matches $match, $games, bool $confirmed): void
    {
        if (!$match->home_team_id || !$match->away_team_id) {
            return;
        }

        $doneGameNos = [];
        foreach ($games as $g) {
            if ($g->status !== MatchMlpGame::STATUS_DONE && $g->status !== MatchMlpGame::STATUS_PLAYING) {
                continue;
            }
            $setNo = (int) $g->game_no;
            $doneGameNos[] = $setNo;
            $scoreA = (int) $g->score_a;
            $scoreB = (int) $g->score_b;

            MatchResult::updateOrCreate(
                ['match_id' => $match->id, 'team_id' => $match->home_team_id, 'set_number' => $setNo],
                [
                    'score' => $scoreA,
                    'team_score' => $scoreA,
                    'opponent_score' => $scoreB,
                    'won_match' => $g->status === MatchMlpGame::STATUS_DONE && (int) $g->winner_team_id === (int) $match->home_team_id,
                    'confirmed' => $confirmed ? 1 : 0,
                ]
            );
            MatchResult::updateOrCreate(
                ['match_id' => $match->id, 'team_id' => $match->away_team_id, 'set_number' => $setNo],
                [
                    'score' => $scoreB,
                    'team_score' => $scoreB,
                    'opponent_score' => $scoreA,
                    'won_match' => $g->status === MatchMlpGame::STATUS_DONE && (int) $g->winner_team_id === (int) $match->away_team_id,
                    'confirmed' => $confirmed ? 1 : 0,
                ]
            );
        }

        // Xóa các set dư (ví dụ game bị chuyển sang skipped)
        $query = MatchResult::where('match_id', $match->id);
        if (!empty($doneGameNos)) {
            $query->whereNotIn('set_number', $doneGameNos);
        }
        $query->delete();
    }

    protected function normalizeGender(mixed $raw): string
    {
        if ($raw === null || $raw === '') {
            return 'unknown';
        }
        $str = mb_strtolower(trim((string) $raw));
        if (in_array($str, ['1', 'male', 'nam', 'm'], true)) {
            return 'male';
        }
        if (in_array($str, ['2', '0', 'female', 'nữ', 'nu', 'f'], true)) {
            return 'female';
        }

        return 'unknown';
    }
}
