<?php

namespace App\Observers;

use App\Events\MatchResultConfirmed;
use App\Models\Matches;
use App\Models\MiniMatch;
use App\Models\MiniTournament;
use App\Models\QuickMatch;
use App\Models\Tournament;
use App\Services\Club\UserAchievementRecorder;
use App\Services\UserSportMatchCounter;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Clears the /me endpoint cache when any match result is confirmed.
 * Also increments total_matches on user_sport when winner_id is set.
 * Only counts matches that have confirmed results (winner_id/team_win_id/participant_win_id is set).
 */
class MatchCacheObserver
{
    public function __construct(
        protected UserSportMatchCounter $matchCounter
    ) {}

    public function updated($match): void
    {
        // Trigger khi winner_id được set (kết quả được xác nhận)
        if ($this->winnerIdSet($match)) {
            Log::info('[MatchCacheObserver] Result confirmed (winner_id set)', [
                'class' => get_class($match),
                'id' => $match->id,
                'winner_id' => $match->winner_id ?? $match->team_win_id ?? $match->participant_win_id,
            ]);
            $this->handleResultConfirmed($match);
            // Trigger khi winner_id bị xóa (kết quả bị hủy xác nhận)
        } elseif ($this->winnerIdRemoved($match)) {
            Log::info('[MatchCacheObserver] Result un-confirmed (winner_id removed)', [
                'class' => get_class($match),
                'id' => $match->id,
            ]);
            $this->handleResultRemoved($match);
        }

        // Auto-complete tournament khi tất cả trận có kết quả
        if ($this->winnerIdSet($match)) {
            $this->checkAndCompleteTournament($match);
        }

        // Revert tournament nếu kết quả bị hủy
        if ($this->winnerIdRemoved($match)) {
            $this->revertTournamentCompletion($match);
        }
    }

    /**
     * Kiểm tra winner_id được set (từ null -> not null)
     */
    protected function winnerIdSet($model): bool
    {
        if ($model instanceof MiniMatch) {
            $original = $model->getOriginal('team_win_id');
            $current = $model->getAttribute('team_win_id');
            if ($original === null && $current !== null) {
                return true;
            }
            $origParticipant = $model->getOriginal('participant_win_id');
            $currParticipant = $model->getAttribute('participant_win_id');

            return $origParticipant === null && $currParticipant !== null;
        }
        if ($model instanceof Matches) {
            $original = $model->getOriginal('winner_id');
            $current = $model->getAttribute('winner_id');

            return $original === null && $current !== null;
        }
        if ($model instanceof QuickMatch) {
            $original = $model->getOriginal('winner');
            $current = $model->getAttribute('winner');

            return $original === null && $current !== null;
        }

        return false;
    }

    /**
     * Kiểm tra winner_id bị xóa (từ not null -> null)
     */
    protected function winnerIdRemoved($model): bool
    {
        if ($model instanceof MiniMatch) {
            $original = $model->getOriginal('team_win_id');
            $current = $model->getAttribute('team_win_id');
            if ($original !== null && $current === null) {
                return true;
            }
            $origParticipant = $model->getOriginal('participant_win_id');
            $currParticipant = $model->getAttribute('participant_win_id');

            return $origParticipant !== null && $currParticipant === null;
        }
        if ($model instanceof Matches) {
            $original = $model->getOriginal('winner_id');
            $current = $model->getAttribute('winner_id');

            return $original !== null && $current === null;
        }
        if ($model instanceof QuickMatch) {
            $original = $model->getOriginal('winner');
            $current = $model->getAttribute('winner');

            return $original !== null && $current === null;
        }

        return false;
    }

    protected function handleResultConfirmed($match): void
    {
        $userIds = $this->extractUserIds($match);
        $sportId = $this->getSportId($match);

        Log::info('[MatchCacheObserver] handleResultConfirmed', [
            'match_id' => $match->id,
            'sport_id' => $sportId,
            'user_ids' => $userIds,
            'user_count' => count($userIds),
        ]);

        foreach (array_unique($userIds) as $userId) {
            Cache::forget("user:{$userId}:me_extras");
        }

        if ($sportId) {
            $this->incrementCounter($match, $sportId);
        } else {
            Log::warning('[MatchCacheObserver] sportId is null, skipping increment', [
                'match_id' => $match->id,
                'class' => get_class($match),
            ]);
        }

        // Bắn event để xử lý các logic như phát huy hiệu
        event(new MatchResultConfirmed($match));
    }

    protected function handleResultRemoved($match): void
    {
        $userIds = $this->extractUserIds($match);
        $sportId = $this->getSportId($match);

        foreach (array_unique($userIds) as $userId) {
            Cache::forget("user:{$userId}:me_extras");
        }

        if ($sportId) {
            $this->decrementCounter($match, $sportId);
        }
    }

    protected function checkAndCompleteTournament($match): void
    {
        if ($match instanceof Matches) {
            $this->completeTournamentIfAllMatchesDone($match);
        } elseif ($match instanceof MiniMatch) {
            $this->completeMiniTournamentIfAllMatchesDone($match);
        }
    }

    protected function completeTournamentIfAllMatchesDone(Matches $match): void
    {
        $tournament = $this->resolveTournament($match);
        if (!$tournament) {
            return;
        }

        if ($tournament->status === Tournament::CLOSED) {
            // Giải đã đóng trước (theo end_date) nhưng trận cuối vừa xong
            // → giờ đã đủ điều kiện ghi cup. Trước đây nhánh này return
            // luôn nên cup bị mất vĩnh viễn.
            $this->recordAchievementIfComplete($tournament, $match->id);

            return;
        }

        if ($tournament->status !== Tournament::OPEN) {
            // Chỉ tự động đóng giải đang công bố (OPEN = 2) → CLOSED (3).
            // Không đổi trạng thái giải đang DRAFT (1 — chưa công bố) để tránh
            // UI hiểu nhầm đã công bố / hiển thị "Huỷ công bố".
            return;
        }

        $tournamentTypes = $tournament->tournamentTypes;
        if ($tournamentTypes->isEmpty()) {
            return;
        }

        // Giải có thể có nhiều tournament_type (và nhiều group trong 1 type).
        // Phải kiểm tra TẤT CẢ — trước đây chỉ lấy type đầu tiên nên giải bị đóng
        // sớm khi type[0] xong trong khi type[1] còn trận chưa đá.
        // Trận bye (is_bye) không có winner_id nên không tính vào "đã có kết quả".
        $allHasResult = true;
        $hasRealMatch = false;

        foreach ($tournamentTypes as $type) {
            $typeMatches = $type->matches()->get();

            foreach ($typeMatches as $typeMatch) {
                if ($typeMatch->is_bye) {
                    continue;
                }

                $hasRealMatch = true;

                if ($typeMatch->winner_id === null) {
                    $allHasResult = false;
                    break 2;
                }
            }
        }

        if (!$hasRealMatch || !$allHasResult) {
            return;
        }

        Log::info('[MatchCacheObserver] All matches have results, auto-completing tournament', [
            'tournament_id' => $tournament->id,
            'match_id' => $match->id,
        ]);
        $tournament->update(['status' => Tournament::CLOSED]);
    }

    /**
     * Resolve tournament từ match.
     *
     * KHÔNG dùng `$match->group?->tournamentType?->tournament`: 506 trận có
     * `group_id = NULL` (trận TH không có group) → resolve ra null → observer
     * bỏ qua, giải không bao giờ tự đóng. Phải đi qua `tournament_type_id`
     * (luôn có, FK NOT NULL) rồi tới tournament.
     */
    protected function resolveTournament(Matches $match): ?Tournament
    {
        return $match->tournamentType?->tournament;
    }

    /**
     * Ghi cup khi giải đã CLOSED và mọi trận đã đá xong.
     */
    protected function recordAchievementIfComplete(Tournament $tournament, int $matchId): void
    {
        if (!$tournament->hasAllMatchesCompleted()) {
            return;
        }

        try {
            $written = app(UserAchievementRecorder::class)
                ->recordForTournament($tournament);

            if ($written > 0) {
                Log::info('[MatchCacheObserver] Recorded cup for closed tournament', [
                    'tournament_id' => $tournament->id,
                    'match_id' => $matchId,
                    'rows' => $written,
                ]);
            }
        } catch (Exception $e) {
            Log::error('MatchCacheObserver: Failed to record achievement', [
                'tournament_id' => $tournament->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function completeMiniTournamentIfAllMatchesDone(MiniMatch $match): void
    {
        $miniTournament = $match->miniTournament;
        if (!$miniTournament) {
            return;
        }

        if ($miniTournament->status === MiniTournament::STATUS_CLOSED) {
            // Kèo đã đóng trước (theo end_time hoặc đóng tay) nhưng trận cuối vừa xong
            // → giờ đã đủ điều kiện ghi star.
            $this->recordMiniAchievementIfComplete($miniTournament, $match->id);

            return;
        }

        if ($miniTournament->status !== MiniTournament::STATUS_OPEN) {
            // Chỉ tự động đóng kèo đang công bố (STATUS_OPEN = 2) → STATUS_CLOSED (3).
            // Không đổi trạng thái kèo đang STATUS_DRAFT (1) hoặc STATUS_CANCELLED (4).
            return;
        }

        // Lifecycle `status` should be driven by end_time via
        // AutoCloseMiniTournaments, not by match results — a single confirmed
        // match must not close a tournament whose end_time is still in the
        // future. session_status is flipped separately in
        // MiniMatchController::checkRoundActivation.
        if (!$miniTournament->hasAllMatchesCompleted()) {
            return;
        }

        $endTime = $miniTournament->end_time;
        if ($endTime && $endTime->gt(now())) {
            return;
        }

        Log::info('[MatchCacheObserver] All mini matches have results and end_time has passed, auto-completing mini tournament', [
            'mini_tournament_id' => $miniTournament->id,
            'match_id' => $match->id,
        ]);
        $miniTournament->update(['status' => MiniTournament::STATUS_CLOSED]);
    }

    /**
     * Ghi star khi kèo đã CLOSED và mọi trận thật đã đá xong.
     */
    protected function recordMiniAchievementIfComplete(MiniTournament $miniTournament, int $matchId): void
    {
        if (!$miniTournament->hasAllMatchesCompleted()) {
            return;
        }

        try {
            $written = app(UserAchievementRecorder::class)
                ->recordForMiniTournament($miniTournament);

            if ($written > 0) {
                Log::info('[MatchCacheObserver] Recorded star for closed mini tournament', [
                    'mini_tournament_id' => $miniTournament->id,
                    'match_id' => $matchId,
                    'rows' => $written,
                ]);
            }
        } catch (Exception $e) {
            Log::error('MatchCacheObserver: Failed to record mini achievement', [
                'mini_tournament_id' => $miniTournament->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function revertTournamentCompletion($match): void
    {
        if ($match instanceof Matches) {
            $this->revertTournamentStatus($match);
        } elseif ($match instanceof MiniMatch) {
            $this->revertMiniTournamentStatus($match);
        }
    }

    protected function revertTournamentStatus(Matches $match): void
    {
        $tournament = $this->resolveTournament($match);
        if (!$tournament) {
            return;
        }

        if ($tournament->status !== Tournament::CLOSED) {
            return;
        }

        $tournamentTypes = $tournament->tournamentTypes;
        if ($tournamentTypes->isEmpty()) {
            return;
        }

        // Xem tất cả tournament_type và bỏ qua trận bye (không có winner_id
        // nhưng cũng không phải trận chưa đá) — khớp với điều kiện đóng giải.
        $hasIncomplete = false;

        foreach ($tournamentTypes as $type) {
            $hasIncomplete = $type->matches()
                ->where('is_bye', false)
                ->whereNull('winner_id')
                ->exists();

            if ($hasIncomplete) {
                break;
            }
        }

        if ($hasIncomplete) {
            Log::info('[MatchCacheObserver] Result removed, reverting tournament status', [
                'tournament_id' => $tournament->id,
                'match_id' => $match->id,
            ]);

            // Gỡ cup đã ghi: giải không còn đá xong hết trận → thành tích
            // phải bị rút lại (nếu không cup vẫn còn trong BXH CLB).
            try {
                app(UserAchievementRecorder::class)
                    ->purgeForTournament($tournament);
            } catch (Exception $e) {
                Log::error('MatchCacheObserver: Failed to purge achievement', [
                    'tournament_id' => $tournament->id,
                    'error' => $e->getMessage(),
                ]);
            }

            if ($tournament->status === Tournament::CLOSED) {
                $tournament->update(['status' => Tournament::OPEN]);
            }
        }
    }

    protected function revertMiniTournamentStatus(MiniMatch $match): void
    {
        $miniTournament = $match->miniTournament;
        if (!$miniTournament) {
            return;
        }

        if ($miniTournament->status !== MiniTournament::STATUS_CLOSED) {
            return;
        }

        // Bỏ qua trận bye (không có winner) — khớp với hasAllMatchesCompleted().
        $hasIncomplete = $miniTournament->matches()
            ->where('is_bye', false)
            ->where(function ($q) {
                $q->whereNull('team_win_id')
                    ->whereNull('participant_win_id');
            })
            ->exists();

        if ($hasIncomplete) {
            Log::info('[MatchCacheObserver] Result removed, reverting mini tournament status', [
                'mini_tournament_id' => $miniTournament->id,
                'match_id' => $match->id,
            ]);

            // Gỡ star đã ghi — kèo không còn đá xong hết trận.
            try {
                app(UserAchievementRecorder::class)
                    ->purgeForMiniTournament($miniTournament);
            } catch (Exception $e) {
                Log::error('MatchCacheObserver: Failed to purge achievement', [
                    'mini_tournament_id' => $miniTournament->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $miniTournament->update(['status' => MiniTournament::STATUS_OPEN]);
        }
    }

    public function deleted($match): void
    {
        if (!$this->hadWinner($match)) {
            return;
        }

        $userIds = $this->extractUserIds($match);
        $sportId = $this->getSportId($match);

        foreach (array_unique($userIds) as $userId) {
            Cache::forget("user:{$userId}:me_extras");
        }

        if ($sportId) {
            $this->decrementCounter($match, $sportId);
        }
    }

    /**
     * Kiểm tra match có winner trước khi bị xóa
     */
    protected function hadWinner($model): bool
    {
        if ($model instanceof MiniMatch) {
            return $model->getOriginal('team_win_id') !== null || $model->getOriginal('participant_win_id') !== null;
        }
        if ($model instanceof QuickMatch) {
            return $model->getOriginal('winner') !== null;
        }
        if ($model instanceof Matches) {
            return $model->getOriginal('winner_id') !== null;
        }

        return false;
    }

    protected function getSportId($match): ?int
    {
        if ($match instanceof MiniMatch) {
            // miniTournament() is the relationship method — NOT mini_tournament (snake_case).
            $sportId = $match->miniTournament?->sport_id;

            return $sportId;
        }
        if ($match instanceof QuickMatch) {
            return $match->sport_id;
        }
        if ($match instanceof Matches) {
            $groupLoaded = $match->relationLoaded('group');
            $tournamentTypeLoaded = $groupLoaded && $match->group?->relationLoaded('tournamentType');
            $tournamentLoaded = $tournamentTypeLoaded && $match->group?->tournamentType?->relationLoaded('tournament');
            $sportId = $match->group?->tournamentType?->tournament?->sport_id;

            return $sportId;
        }

        return null;
    }

    protected function incrementCounter($match, int $sportId): void
    {
        if ($match instanceof MiniMatch) {
            Log::info('[MatchCacheObserver] increment MiniMatch', [
                'match_id' => $match->id,
                'team1_id' => $match->team1_id,
                'team2_id' => $match->team2_id,
                'participant1_id' => $match->participant1_id,
                'participant2_id' => $match->participant2_id,
            ]);
            if ($match->team1_id) {
                $this->matchCounter->incrementForMiniTeam($match->team1_id, $sportId);
            }
            if ($match->team2_id) {
                $this->matchCounter->incrementForMiniTeam($match->team2_id, $sportId);
            }
            // Individual participants
            if ($match->participant1_id) {
                $userId = $match->participant1?->user_id;
                if ($userId) {
                    $this->matchCounter->incrementForQuickMatchUser($userId, $sportId);
                }
            }
            if ($match->participant2_id) {
                $userId = $match->participant2?->user_id;
                if ($userId) {
                    $this->matchCounter->incrementForQuickMatchUser($userId, $sportId);
                }
            }

            return;
        }

        if ($match instanceof QuickMatch) {
            foreach ($match->team_a ?? [] as $userId) {
                $this->matchCounter->incrementForQuickMatchUser($userId, $sportId);
            }
            foreach ($match->team_b ?? [] as $userId) {
                $this->matchCounter->incrementForQuickMatchUser($userId, $sportId);
            }

            return;
        }

        if ($match instanceof Matches) {
            Log::info('[MatchCacheObserver] increment Matches', [
                'match_id' => $match->id,
                'home_team_id' => $match->home_team_id,
                'away_team_id' => $match->away_team_id,
            ]);
            if ($match->home_team_id) {
                $this->matchCounter->incrementForTeam($match->home_team_id, $sportId);
            }
            if ($match->away_team_id) {
                $this->matchCounter->incrementForTeam($match->away_team_id, $sportId);
            }
        }
    }

    protected function decrementCounter($match, int $sportId): void
    {
        if ($match instanceof MiniMatch) {
            if ($match->team1_id) {
                $this->matchCounter->decrementForMiniTeam($match->team1_id, $sportId);
            }
            if ($match->team2_id) {
                $this->matchCounter->decrementForMiniTeam($match->team2_id, $sportId);
            }
            if ($match->participant1_id) {
                $userId = $match->participant1?->user_id;
                if ($userId) {
                    $this->matchCounter->decrementForQuickMatchUser($userId, $sportId);
                }
            }
            if ($match->participant2_id) {
                $userId = $match->participant2?->user_id;
                if ($userId) {
                    $this->matchCounter->decrementForQuickMatchUser($userId, $sportId);
                }
            }

            return;
        }

        if ($match instanceof QuickMatch) {
            foreach ($match->team_a ?? [] as $userId) {
                $this->matchCounter->decrementForQuickMatchUser($userId, $sportId);
            }
            foreach ($match->team_b ?? [] as $userId) {
                $this->matchCounter->decrementForQuickMatchUser($userId, $sportId);
            }

            return;
        }

        if ($match instanceof Matches) {
            if ($match->home_team_id) {
                $this->matchCounter->decrementForTeam($match->home_team_id, $sportId);
            }
            if ($match->away_team_id) {
                $this->matchCounter->decrementForTeam($match->away_team_id, $sportId);
            }
        }
    }

    protected function extractUserIds($match): array
    {
        if ($match instanceof MiniMatch) {
            return $this->extractMiniMatchUserIds($match);
        }
        if ($match instanceof QuickMatch) {
            return $this->extractQuickMatchUserIds($match);
        }
        if ($match instanceof Matches) {
            return $this->extractTournamentMatchUserIds($match);
        }

        return [];
    }

    protected function extractMiniMatchUserIds(MiniMatch $miniMatch): array
    {
        $userIds = [];

        if ($miniMatch->team1_id && $miniMatch->team1) {
            $userIds = array_merge(
                $userIds,
                $miniMatch->team1->members->pluck('user_id')->filter()->toArray()
            );
        }
        if ($miniMatch->team2_id && $miniMatch->team2) {
            $userIds = array_merge(
                $userIds,
                $miniMatch->team2->members->pluck('user_id')->filter()->toArray()
            );
        }
        if ($miniMatch->participant1_id && $miniMatch->participant1?->user_id) {
            $userIds[] = $miniMatch->participant1->user_id;
        }
        if ($miniMatch->participant2_id && $miniMatch->participant2?->user_id) {
            $userIds[] = $miniMatch->participant2->user_id;
        }

        return $userIds;
    }

    protected function extractQuickMatchUserIds(QuickMatch $quickMatch): array
    {
        return array_merge($quickMatch->team_a ?? [], $quickMatch->team_b ?? []);
    }

    protected function extractTournamentMatchUserIds(Matches $match): array
    {
        $userIds = [];

        if ($match->home_team_id && $match->homeTeam) {
            $userIds = array_merge(
                $userIds,
                $match->homeTeam->members->pluck('user_id')->filter()->toArray()
            );
        }
        if ($match->away_team_id && $match->awayTeam) {
            $userIds = array_merge(
                $userIds,
                $match->awayTeam->members->pluck('user_id')->filter()->toArray()
            );
        }

        return $userIds;
    }
}
