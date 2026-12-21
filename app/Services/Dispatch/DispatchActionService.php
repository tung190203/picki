<?php

namespace App\Services\Dispatch;

use App\Events\DispatchSessionUpdated;
use App\Http\Controllers\MatchesController;
use App\Models\DispatchLog;
use App\Models\DispatchSession;
use App\Models\DispatchTvScreen;
use App\Models\Matches;
use App\Models\MatchResult;
use App\Models\Tournament;
use App\Models\User;
use App\Services\Tournament\TournamentCourtNotificationService;
use App\Services\TournamentRealtimeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Xử lý toàn bộ hành động điều phối (ghi dữ liệu + nhật ký bất biến + push + Pusher realtime)
 * theo SPEC Màn điều phối giải (Mục 2, 3, 4, 5, 6, 7, 9).
 */
class DispatchActionService
{
    public function __construct(
        private DispatchBoardService $boardService,
        private DispatchScoreValidator $scoreValidator,
        private TournamentCourtNotificationService $notifier,
    ) {}

    /**
     * Tạo mới hoặc mở lại phiên điều phối đã tồn tại (idempotent theo bộ tournament_ids).
     * Truyền $forceNew = true nếu muốn ép tạo phiên mới.
     * Tự động tạo sẵn Màn 1 TV (`courts_all`) theo SPEC Mục 8.
     */
    public function createSession(array $tournamentIds, User $actor, ?string $name = null, bool $forceNew = false): DispatchSession
    {
        $ids = array_values(array_unique(array_map('intval', $tournamentIds)));
        sort($ids);
        $tournaments = Tournament::with(['courts', 'staff'])->whereIn('id', $ids)->get();

        if ($tournaments->isEmpty()) {
            throw ValidationException::withMessages(['tournament_ids' => ['Không tìm thấy giải đấu hợp lệ.']]);
        }

        foreach ($tournaments as $t) {
            if (!$t->hasOrganizerOrStaff($actor->id) && !User::isAppAdmin($actor->id)) {
                throw new RuntimeException('FORBIDDEN', 403);
            }
        }

        if (!$forceNew) {
            $existing = $this->findMatchingSession($ids);
            if ($existing) {
                return $existing->load('tvScreens');
            }
        }

        return DB::transaction(function () use ($ids, $tournaments, $actor, $name) {
            $first = $tournaments->first();
            $defaultCourtCount = max(1, min(99, $tournaments->flatMap->courts->count() ?: 4));
            $defaultDuration = $this->inferDefaultDuration($first);

            $courtConfigs = [];
            $existingCourts = $tournaments->flatMap->courts->sortBy('sort_order')->values();
            for ($c = 1; $c <= $defaultCourtCount; $c++) {
                $orig = $existingCourts->get($c - 1);
                $courtConfigs[] = [
                    'court_no' => $c,
                    'name' => $orig?->name ?? "Sân {$c}",
                    'referee_user_id' => $orig?->referee_user_id,
                ];
            }

            $session = DispatchSession::create([
                'name' => $name ?: ($tournaments->count() === 1 ? $first->name : "Điều phối {$tournaments->count()} hạng mục"),
                'tournament_ids' => $ids,
                'match_duration_minutes' => $defaultDuration,
                'court_count' => $defaultCourtCount,
                'court_configs' => $courtConfigs,
                'court_queues' => [],
                'court_active_matches' => [],
                'is_started' => false,
                'created_by' => $actor->id,
            ]);

            // Mặc định luôn có Màn 1 TV (không thể xóa — SPEC Mục 8)
            DispatchTvScreen::create([
                'dispatch_session_id' => $session->id,
                'screen_no' => 1,
                'slug' => "{$session->code}-1",
                'display_mode' => DispatchTvScreen::MODE_COURTS_ALL,
            ]);

            return $session->load('tvScreens');
        });
    }

    /**
     * Tìm phiên điều phối mới nhất khớp đúng bộ tournament_ids (đã sắp xếp).
     */
    public function findMatchingSession(array $sortedTournamentIds): ?DispatchSession
    {
        $candidates = DispatchSession::query()
            ->whereJsonContains('tournament_ids', $sortedTournamentIds[0])
            ->orderByDesc('id')
            ->get();

        foreach ($candidates as $s) {
            $sIds = array_values(array_unique(array_map('intval', $s->tournament_ids ?? [])));
            sort($sIds);
            if ($sIds === $sortedTournamentIds) {
                return $s;
            }
        }

        return null;
    }

    /**
     * Tìm phiên điều phối mới nhất có chứa tournamentId (dùng cho GET /api/dispatch/sessions?tournament_id=).
     */
    public function findSessionByTournament(int $tournamentId, User $actor): ?DispatchSession
    {
        $tournament = Tournament::with(['staff', 'courts'])->findOrFail($tournamentId);
        $isAllowed = $tournament->hasOrganizerOrStaff($actor->id)
            || $tournament->courts->contains('referee_user_id', $actor->id)
            || User::isAppAdmin($actor->id);

        if (!$isAllowed) {
            throw new RuntimeException('FORBIDDEN', 403);
        }

        return DispatchSession::with('tvScreens')
            ->whereJsonContains('tournament_ids', $tournamentId)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Áp dụng kịch bản lần đầu hoặc đổi kịch bản giữa chừng (SPEC Mục 3).
     * Đổi ở đây KHÔNG sửa thiết lập gốc của giải.
     */
    public function applyScenario(DispatchSession $session, array $payload, User $actor): DispatchSession
    {
        $this->assertBtc($session, $actor);

        $newCourtCount = max(1, min(99, (int) ($payload['court_count'] ?? $session->court_count)));
        $newDuration = max(5, min(60, (int) ($payload['match_duration_minutes'] ?? $session->match_duration_minutes)));
        $scenario = (string) $payload['scenario'];

        // Không cho bớt sân xuống dưới sân cao nhất đang có trận (SPEC Mục 3 & 9)
        $activeMap = $session->court_active_matches ?? [];
        foreach ($activeMap as $cNo => $mId) {
            if ($mId !== null && (int) $cNo > $newCourtCount) {
                throw ValidationException::withMessages([
                    'court_count' => ["Không thể bớt xuống {$newCourtCount} sân khi Sân {$cNo} đang có trận thi đấu."],
                ]);
            }
        }

        $oldCourtCount = (int) $session->court_count;
        $wasStarted = (bool) $session->is_started;

        // Chạy mô phỏng để lấy court_queues chuẩn
        $sim = $this->boardService->simulateForSession($session, $newCourtCount, $newDuration);
        $chosen = collect($sim['scenarios'])->firstWhere('scenario', $scenario)
            ?? $sim['scenarios'][0];

        $oldRefereesByCourt = [];
        foreach ($session->court_configs ?? [] as $cfg) {
            $oldRefereesByCourt[(int) $cfg['court_no']] = $cfg['referee_user_id'] ?? null;
        }

        $newConfigs = $payload['court_configs'] ?? $session->court_configs ?? [];
        $normalizedConfigs = [];
        for ($c = 1; $c <= $newCourtCount; $c++) {
            $found = collect($newConfigs)->firstWhere('court_no', $c);
            $normalizedConfigs[] = [
                'court_no' => $c,
                'name' => $found['name'] ?? "Sân {$c}",
                'referee_user_id' => $found['referee_user_id'] ?? ($oldRefereesByCourt[$c] ?? null),
            ];
        }

        $updated = DB::transaction(function () use ($session, $scenario, $newDuration, $newCourtCount, $normalizedConfigs, $chosen, $wasStarted, $oldCourtCount, $actor) {
            $queues = [];
            foreach ($chosen['court_queues'] as $cNo => $mIds) {
                $queues[(string) $cNo] = array_values(array_map('intval', $mIds));
            }

            $session->update([
                'scenario' => $scenario,
                'match_duration_minutes' => $newDuration,
                'court_count' => $newCourtCount,
                'court_configs' => $normalizedConfigs,
                'court_queues' => $queues,
                'started_at' => $session->started_at ?? now(),
                'is_started' => true,
            ]);

            $label = DispatchSession::SCENARIO_LABELS[$scenario] ?? $scenario;
            $msg = $wasStarted
                ? "Đổi kịch bản sang \"{$label}\", {$newCourtCount} sân (trước đó {$oldCourtCount} sân)"
                : "Áp dụng kịch bản \"{$label}\", {$newDuration}′/trận, {$newCourtCount} sân";

            $this->log($session, $actor, DispatchLog::EVENT_SCENARIO_APPLIED, $msg);

            return $session->fresh(['tvScreens']);
        });

        // Push thông báo nếu BTC đổi sân của trọng tài (SPEC Mục 9)
        foreach ($normalizedConfigs as $cfg) {
            $cNo = (int) $cfg['court_no'];
            $newRef = $cfg['referee_user_id'] ?? null;
            if ($newRef && ($oldRefereesByCourt[$cNo] ?? null) != $newRef) {
                $this->notifier->notifyDispatchRefereeCourtChanged((int) $newRef, $cNo, $session->name ?? 'Giải đấu');
            }
        }

        $this->broadcast($updated, 'scenario_applied');

        return $updated;
    }

    /**
     * BTC bấm "Gọi <mã> lên sân" (SPEC Mục 4 & 9).
     */
    public function callNextMatch(DispatchSession $session, int $courtNo, User $actor): array
    {
        $this->assertBtc($session, $actor);

        return DB::transaction(function () use ($session, $courtNo, $actor) {
            /** @var DispatchSession $locked */
            $locked = DispatchSession::lockForUpdate()->findOrFail($session->id);
            $this->assertCourtEmptyOrHeal($locked, $courtNo);

            $board = $this->boardService->getBoardSnapshot($locked);
            $court = collect($board['courts'])->firstWhere('court_no', $courtNo);
            $next = $court['next_ready_match'] ?? null;
            if (!$next) {
                throw new RuntimeException('NO_READY_MATCH', 409);
            }

            return $this->activateMatchOnCourt($locked, (int) $next['match_id'], $courtNo, $actor, isBtcCall: true);
        });
    }

    /**
     * Trọng tài bấm "Bắt đầu" trận đầu hàng của sân mình (SPEC Mục 7).
     */
    public function startMatchByReferee(DispatchSession $session, int $matchId, User $actor): array
    {
        $courtNo = $this->resolveUserCourtNo($session, $actor, allowBtcAnyCourt: true);

        return DB::transaction(function () use ($session, $matchId, $courtNo, $actor) {
            /** @var DispatchSession $locked */
            $locked = DispatchSession::lockForUpdate()->findOrFail($session->id);
            $this->assertCourtEmptyOrHeal($locked, $courtNo);

            return $this->activateMatchOnCourt($locked, $matchId, $courtNo, $actor, isBtcCall: false);
        });
    }

    /**
     * Phát loa (TTS trên máy BTC) — không đổi trạng thái trận, chỉ trả câu đọc chuẩn và ghi nhật ký (SPEC Mục 4 & 9).
     */
    public function announceCourt(DispatchSession $session, int $courtNo, User $actor): array
    {
        $this->assertBtc($session, $actor);

        $board = $this->boardService->getBoardSnapshot($session);
        $court = collect($board['courts'])->firstWhere('court_no', $courtNo);
        $next = $court['next_ready_match'] ?? null;
        if (!$next) {
            throw new RuntimeException('NO_READY_MATCH', 409);
        }

        $categoryPart = $session->isMultiCategory() ? ", {$next['category_name']}" : '';
        $speechText = "Mời {$next['team_a']} và {$next['team_b']}{$categoryPart}, vào sân số {$courtNo}.";

        $this->log($session, $actor, DispatchLog::EVENT_ANNOUNCED, "Phát loa: \"{$speechText}\"", (int) $next['match_id'], $courtNo);
        $this->broadcast($session, 'announced', ['court_no' => $courtNo, 'speech_text' => $speechText]);

        return [
            'court_no' => $courtNo,
            'match_id' => $next['match_id'],
            'speech_text' => $speechText,
            'repeat_count' => 2,
            'speech_rate' => 0.95,
        ];
    }

    /**
     * Đưa lên đánh trước: đổi chỗ với trận ngay trước nó trong hàng đợi sân (SPEC Mục 4).
     */
    public function moveMatchUp(DispatchSession $session, int $matchId, User $actor): array
    {
        $this->assertBtc($session, $actor);

        $result = DB::transaction(function () use ($session, $matchId, $actor) {
            /** @var DispatchSession $locked */
            $locked = DispatchSession::lockForUpdate()->findOrFail($session->id);
            $queues = $locked->court_queues ?? [];
            $foundCourt = null;

            foreach ($queues as $cNo => $list) {
                $idx = array_search($matchId, array_map('intval', $list), true);
                if ($idx !== false) {
                    if ($idx === 0) {
                        throw new RuntimeException('ALREADY_FIRST', 409);
                    }
                    $tmp = $list[$idx - 1];
                    $list[$idx - 1] = $list[$idx];
                    $list[$idx] = $tmp;
                    $queues[$cNo] = array_values($list);
                    $foundCourt = (int) $cNo;
                    break;
                }
            }

            if ($foundCourt === null) {
                throw new RuntimeException('MATCH_NOT_IN_QUEUE', 404);
            }

            $locked->update(['court_queues' => $queues]);
            $code = $this->resolveMatchCode($locked, $matchId);
            $this->log($locked, $actor, DispatchLog::EVENT_MOVED_UP, "Đưa {$code} lên trước ở Sân {$foundCourt}", $matchId, $foundCourt);

            return ['court_no' => $foundCourt, 'queue' => $queues[(string) $foundCourt]];
        });

        $this->notifySecondInQueueIfNeeded($session->fresh(), $result['court_no']);
        $this->broadcast($session->fresh(), 'queue_updated');

        return $result;
    }

    /**
     * Chuyển sân: gỡ khỏi hàng cũ, đặt lên đầu hàng sân mới (SPEC Mục 4).
     */
    public function transferMatchToCourt(DispatchSession $session, int $matchId, int $destCourtNo, User $actor): array
    {
        $this->assertBtc($session, $actor);

        if ($destCourtNo < 1 || $destCourtNo > $session->court_count) {
            throw ValidationException::withMessages(['dest_court_no' => ['Sân đích không hợp lệ.']]);
        }

        $result = DB::transaction(function () use ($session, $matchId, $destCourtNo, $actor) {
            /** @var DispatchSession $locked */
            $locked = DispatchSession::lockForUpdate()->findOrFail($session->id);
            $queues = $locked->court_queues ?? [];
            $oldCourt = null;

            foreach ($queues as $cNo => $list) {
                $idx = array_search($matchId, array_map('intval', $list), true);
                if ($idx !== false) {
                    $oldCourt = (int) $cNo;
                    array_splice($list, $idx, 1);
                    $queues[$cNo] = array_values($list);
                    break;
                }
            }

            $destList = $queues[(string) $destCourtNo] ?? [];
            array_unshift($destList, $matchId);
            $queues[(string) $destCourtNo] = array_values(array_unique(array_map('intval', $destList)));

            $locked->update(['court_queues' => $queues]);
            $code = $this->resolveMatchCode($locked, $matchId);
            $fromLabel = $oldCourt ? "từ Sân {$oldCourt} " : '';
            $this->log($locked, $actor, DispatchLog::EVENT_COURT_TRANSFERRED, "Chuyển {$code} {$fromLabel}sang đầu hàng Sân {$destCourtNo}", $matchId, $destCourtNo);

            return ['old_court_no' => $oldCourt, 'dest_court_no' => $destCourtNo];
        });

        $this->notifySecondInQueueIfNeeded($session->fresh(), $destCourtNo);
        $this->broadcast($session->fresh(), 'queue_updated');

        return $result;
    }

    /**
     * Trọng tài hoặc BTC cập nhật điểm trực tiếp (- / +1) (SPEC Mục 7).
     */
    public function updateLiveScore(DispatchSession $session, int $matchId, int $scoreA, int $scoreB, User $actor): array
    {
        $this->assertRefereeOrBtcForMatch($session, $matchId, $actor);

        /** @var Matches $match */
        $match = Matches::with(['tournamentType', 'homeTeam.members', 'awayTeam.members'])->findOrFail($matchId);
        if ($match->live_status === Matches::LIVE_STATUS_PAUSED) {
            throw new RuntimeException('MATCH_PAUSED', 409);
        }
        if ($match->status === Matches::STATUS_COMPLETED) {
            throw new RuntimeException('ALREADY_CONFIRMED', 409);
        }

        $this->writeSet1Score($match, $scoreA, $scoreB, confirmed: false);
        $match->update(['match_version' => DB::raw('match_version + 1')]);

        $rules = $match->tournamentType?->getMatchRuleConfig() ?? [];
        $check = $this->scoreValidator->validate(
            $scoreA,
            $scoreB,
            (int) ($rules['points_to_win_set'] ?? 11),
            (int) ($rules['winning_rule'] ?? 2),
            $this->boardService->formatTeamName($match->homeTeam, 'Đội A'),
            $this->boardService->formatTeamName($match->awayTeam, 'Đội B'),
        );

        $this->broadcast($session, 'score_updated', ['match_id' => $matchId, 'score_a' => $scoreA, 'score_b' => $scoreB]);

        return [
            'match_id' => $matchId,
            'score_a' => $scoreA,
            'score_b' => $scoreB,
            'validation' => $check,
        ];
    }

    /**
     * Tạm dừng trận (lưu điểm, khóa nút, ô sân BTC chuyển vàng — SPEC Mục 7 & 9).
     */
    public function pauseMatch(DispatchSession $session, int $matchId, User $actor): array
    {
        $courtNo = $this->assertRefereeOrBtcForMatch($session, $matchId, $actor);

        /** @var Matches $match */
        $match = Matches::with('results')->findOrFail($matchId);
        [$scoreA, $scoreB] = $this->boardService->extractScore($match);

        $match->update([
            'live_status' => Matches::LIVE_STATUS_PAUSED,
            'paused_at' => now(),
        ]);

        $code = $this->resolveMatchCode($session, $matchId);
        $this->log($session, $actor, DispatchLog::EVENT_MATCH_PAUSED, "TT {$actor->full_name} tạm dừng {$code} ở {$scoreA}–{$scoreB}, đã lưu điểm", $matchId, $courtNo);
        $this->broadcast($session, 'match_paused', ['match_id' => $matchId, 'court_no' => $courtNo]);

        return ['match_id' => $matchId, 'status' => 'paused', 'score_a' => $scoreA, 'score_b' => $scoreB];
    }

    /**
     * Đánh tiếp trận đang tạm dừng (giữ nguyên tỉ số đã lưu — SPEC Mục 4 & 7).
     */
    public function resumeMatch(DispatchSession $session, int $matchId, User $actor): array
    {
        $courtNo = $this->assertRefereeOrBtcForMatch($session, $matchId, $actor);

        /** @var Matches $match */
        $match = Matches::with('results')->findOrFail($matchId);
        [$scoreA, $scoreB] = $this->boardService->extractScore($match);

        $match->update([
            'live_status' => Matches::LIVE_STATUS_PLAYING,
            'paused_at' => null,
        ]);

        $code = $this->resolveMatchCode($session, $matchId);
        $this->log($session, $actor, DispatchLog::EVENT_MATCH_RESUMED, "Sân {$courtNo} đánh tiếp {$code} từ tỉ số đã lưu ({$scoreA}–{$scoreB})", $matchId, $courtNo);
        $this->broadcast($session, 'match_resumed', ['match_id' => $matchId, 'court_no' => $courtNo]);

        return ['match_id' => $matchId, 'status' => 'playing', 'score_a' => $scoreA, 'score_b' => $scoreB];
    }

    /**
     * Trọng tài gửi kết quả cho BTC -> Chờ chốt + giải phóng sân thành Trống ngay lập tức (SPEC Mục 2 & 7).
     */
    public function submitResultByReferee(
        DispatchSession $session,
        int $matchId,
        int $scoreA,
        int $scoreB,
        ?string $note,
        User $actor
    ): array {
        $courtNo = $this->assertRefereeOrBtcForMatch($session, $matchId, $actor);

        $result = DB::transaction(function () use ($session, $matchId, $scoreA, $scoreB, $note, $actor, $courtNo) {
            /** @var Matches $match */
            $match = Matches::with(['tournamentType', 'homeTeam.members', 'awayTeam.members'])->lockForUpdate()->findOrFail($matchId);
            if ($match->status === Matches::STATUS_COMPLETED) {
                throw new RuntimeException('ALREADY_CONFIRMED', 409);
            }

            $rules = $match->tournamentType?->getMatchRuleConfig() ?? [];
            $check = $this->scoreValidator->validate(
                $scoreA,
                $scoreB,
                (int) ($rules['points_to_win_set'] ?? 11),
                (int) ($rules['winning_rule'] ?? 2),
                $this->boardService->formatTeamName($match->homeTeam, 'Đội A'),
                $this->boardService->formatTeamName($match->awayTeam, 'Đội B'),
            );
            if (!$check['valid']) {
                throw ValidationException::withMessages(['score' => [$check['error']]]);
            }

            $this->writeSet1Score($match, $scoreA, $scoreB, confirmed: false);
            $winnerId = $check['winner'] === 'A' ? $match->home_team_id : $match->away_team_id;

            $match->update([
                'status' => Matches::STATUS_PENDING_CONFIRMATION,
                'live_status' => Matches::LIVE_STATUS_FINISHED,
                'winner_id' => $winnerId,
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
                'finished_at' => now(),
                'paused_at' => null,
                'dispatch_note' => $note,
            ]);

            // Giải phóng sân thành Trống ngay để BTC gọi trận kế tiếp (SPEC Mục 2 & 9)
            /** @var DispatchSession $lockedSession */
            $lockedSession = DispatchSession::lockForUpdate()->findOrFail($session->id);
            $activeMap = $lockedSession->court_active_matches ?? [];
            if ((int) ($activeMap[(string) $courtNo] ?? 0) === (int) $matchId) {
                $activeMap[(string) $courtNo] = null;
                $lockedSession->update(['court_active_matches' => $activeMap]);
            }

            $code = $this->resolveMatchCode($lockedSession, $matchId);
            $this->log($lockedSession, $actor, DispatchLog::EVENT_RESULT_SUBMITTED, "TT {$actor->full_name} gửi kết quả {$code}, Sân {$courtNo} trống", $matchId, $courtNo);

            return [
                'match_id' => $match->id,
                'status' => Matches::STATUS_PENDING_CONFIRMATION,
                'court_released' => true,
                'confirmation_text' => $check['confirmation_text'],
            ];
        });

        $this->broadcast($session->fresh(), 'result_submitted', ['match_id' => $matchId, 'court_no' => $courtNo]);

        return $result;
    }

    /**
     * Trọng tài bấm "Sửa lại (khi BTC chưa chốt)" (SPEC Mục 7 & 9).
     * Chặn nếu BTC đã chốt HOẶC sân đã có trận mới đang đánh.
     */
    public function reopenSubmittedMatch(DispatchSession $session, int $matchId, User $actor): array
    {
        $courtNo = $this->resolveUserCourtNo($session, $actor, allowBtcAnyCourt: true);

        return DB::transaction(function () use ($session, $matchId, $courtNo) {
            /** @var Matches $match */
            $match = Matches::lockForUpdate()->findOrFail($matchId);
            if ($match->status === Matches::STATUS_COMPLETED) {
                throw new RuntimeException('ALREADY_CONFIRMED', 409);
            }
            if ($match->status !== Matches::STATUS_PENDING_CONFIRMATION) {
                throw new RuntimeException('NOT_PENDING_CONFIRMATION', 409);
            }

            /** @var DispatchSession $lockedSession */
            $lockedSession = DispatchSession::lockForUpdate()->findOrFail($session->id);
            $activeMap = $lockedSession->court_active_matches ?? [];
            if (!empty($activeMap[(string) $courtNo])) {
                throw new RuntimeException('COURT_HAS_NEW_MATCH', 409);
            }

            $match->update([
                'status' => Matches::STATUS_PENDING,
                'live_status' => Matches::LIVE_STATUS_PLAYING,
            ]);

            $activeMap[(string) $courtNo] = $match->id;
            $lockedSession->update(['court_active_matches' => $activeMap]);

            $this->broadcast($lockedSession, 'match_reopened', ['match_id' => $matchId, 'court_no' => $courtNo]);

            return ['match_id' => $match->id, 'status' => 'playing', 'court_no' => $courtNo];
        });
    }

    /**
     * BTC chốt kết quả 1 trận (chốt từ Chờ chốt hoặc nhập & chốt thẳng từ Đang đánh — SPEC Mục 4 & 10).
     * Dùng lockForUpdate() đảm bảo 2 BTC chốt cùng lúc chỉ 1 người ghi được.
     */
    public function confirmMatchByBtc(
        DispatchSession $session,
        int $matchId,
        ?int $scoreA,
        ?int $scoreB,
        ?string $note,
        User $btc
    ): array {
        $this->assertBtc($session, $btc);

        $confirmed = DB::transaction(function () use ($session, $matchId, $scoreA, $scoreB, $note, $btc) {
            /** @var Matches $match */
            $match = Matches::with(['tournamentType', 'homeTeam.members', 'awayTeam.members', 'results'])
                ->lockForUpdate()
                ->findOrFail($matchId);

            if ($match->status === Matches::STATUS_COMPLETED) {
                $byName = $match->confirmedBy?->full_name ?? 'BTC khác';
                throw new RuntimeException("CONCURRENT_CONFIRMED:{$byName}", 409);
            }

            $wasFinalBefore = $match->isFinal();
            [$curA, $curB] = $this->boardService->extractScore($match);
            $finalA = $scoreA ?? $curA;
            $finalB = $scoreB ?? $curB;

            $rules = $match->tournamentType?->getMatchRuleConfig() ?? [];
            $check = $this->scoreValidator->validate(
                $finalA,
                $finalB,
                (int) ($rules['points_to_win_set'] ?? 11),
                (int) ($rules['winning_rule'] ?? 2),
                $this->boardService->formatTeamName($match->homeTeam, 'Đội A'),
                $this->boardService->formatTeamName($match->awayTeam, 'Đội B'),
            );
            if (!$check['valid']) {
                throw ValidationException::withMessages(['score' => [$check['error']]]);
            }

            $this->writeSet1Score($match, $finalA, $finalB, confirmed: true);
            $winnerId = $check['winner'] === 'A' ? $match->home_team_id : $match->away_team_id;
            $finalNote = $note !== null ? $note : $match->dispatch_note;

            $match->update([
                'status' => Matches::STATUS_COMPLETED,
                'live_status' => Matches::LIVE_STATUS_FINISHED,
                'winner_id' => $winnerId,
                'confirmed_by' => $btc->id,
                'confirmed_at' => now(),
                'finished_at' => $match->finished_at ?? now(),
                'paused_at' => null,
                'home_team_confirm' => 1,
                'away_team_confirm' => 1,
                'dispatch_note' => $finalNote,
            ]);

            // Giải phóng sân nếu BTC chốt thẳng khi trận đang trên sân
            /** @var DispatchSession $lockedSession */
            $lockedSession = DispatchSession::lockForUpdate()->findOrFail($session->id);
            $activeMap = $lockedSession->court_active_matches ?? [];
            $releasedCourt = null;
            foreach ($activeMap as $cNo => $mId) {
                if ((int) $mId === (int) $matchId) {
                    $activeMap[$cNo] = null;
                    $releasedCourt = (int) $cNo;
                }
            }
            if ($releasedCourt !== null) {
                $lockedSession->update(['court_active_matches' => $activeMap]);
            }

            $code = $this->resolveMatchCode($lockedSession, $matchId);
            $noteSuffix = $finalNote ? " · {$finalNote}" : '';
            $this->log($lockedSession, $btc, DispatchLog::EVENT_RESULT_CONFIRMED, "BTC chốt {$code}: {$check['confirmation_text']}{$noteSuffix}", $matchId, $releasedCourt);

            return [
                'match' => $match->fresh(['results', 'tournamentType']),
                'was_final' => $wasFinalBefore,
                'confirmation_text' => $check['confirmation_text'],
            ];
        });

        /** @var Matches $freshMatch */
        $freshMatch = $confirmed['match'];
        try {
            app(MatchesController::class)->handleCompletedMatchAdvancement($freshMatch);
        } catch (Throwable) {
            // Không chặn confirm nếu bracket chưa có nhánh kế tiếp
        }

        TournamentRealtimeService::matchConfirmed($freshMatch, $confirmed['was_final'] || $freshMatch->isFinal());
        $this->broadcast($session->fresh(), 'result_confirmed', ['match_id' => $matchId]);

        return [
            'match_id' => $freshMatch->id,
            'status' => Matches::STATUS_COMPLETED,
            'winner_id' => $freshMatch->winner_id,
            'confirmation_text' => $confirmed['confirmation_text'],
        ];
    }

    /**
     * BTC bấm "Chốt tất cả" các trận đang Chờ chốt (SPEC Mục 4 & 10).
     */
    public function confirmAllPending(DispatchSession $session, User $btc): array
    {
        $this->assertBtc($session, $btc);

        $ctx = $this->boardService->loadSessionContext($session);
        $activeMatchIds = array_values(array_filter(array_map('intval', array_values($session->court_active_matches ?? []))));
        $pendingIds = $ctx['matches']
            ->filter(fn (Matches $m) => $this->boardService->isPendingConfirmation($m, $activeMatchIds))
            ->pluck('id')
            ->all();

        $confirmed = [];
        $skipped = [];
        foreach ($pendingIds as $mId) {
            try {
                $confirmed[] = $this->confirmMatchByBtc($session, (int) $mId, null, null, null, $btc);
            } catch (Throwable $e) {
                $skipped[] = ['match_id' => $mId, 'error' => $e->getMessage()];
            }
        }

        return [
            'confirmed_count' => count($confirmed),
            'confirmed' => $confirmed,
            'skipped' => $skipped,
        ];
    }

    /**
     * Kiểm tra sân đang trống. Nếu trận cũ trong court_active_matches đã chốt/kết thúc
     * (ví dụ chốt trực tiếp từ màn Sơ đồ thi đấu), tự giải phóng slot sân thay vì báo COURT_BUSY.
     */
    protected function assertCourtEmptyOrHeal(DispatchSession $locked, int $courtNo): void
    {
        $activeMap = $locked->court_active_matches ?? [];
        $activeId = $activeMap[(string) $courtNo] ?? null;
        if (empty($activeId)) {
            return;
        }

        $activeMatch = Matches::find((int) $activeId);
        $isStillOnCourt = $activeMatch
            && !in_array($activeMatch->status, [
                Matches::STATUS_COMPLETED,
                Matches::STATUS_PENDING_CONFIRMATION,
            ], true)
            && $activeMatch->live_status !== Matches::LIVE_STATUS_CANCELLED;

        if ($isStillOnCourt) {
            throw new RuntimeException('COURT_BUSY', 409);
        }

        $activeMap[(string) $courtNo] = null;
        $locked->update(['court_active_matches' => $activeMap]);
    }

    protected function activateMatchOnCourt(DispatchSession $locked, int $matchId, int $courtNo, User $actor, bool $isBtcCall): array
    {
        /** @var Matches $match */
        $match = Matches::with(['homeTeam.members', 'awayTeam.members', 'tournamentType'])->lockForUpdate()->findOrFail($matchId);

        // Gỡ trận khỏi hàng đợi sân
        $queues = $locked->court_queues ?? [];
        foreach ($queues as $cKey => $list) {
            $filtered = array_values(array_filter(array_map('intval', $list), fn ($id) => $id !== $matchId));
            $queues[$cKey] = $filtered;
        }

        $activeMap = $locked->court_active_matches ?? [];
        $activeMap[(string) $courtNo] = $matchId;

        $courtCfg = collect($locked->court_configs ?? [])->firstWhere('court_no', $courtNo);
        $courtRefId = $courtCfg['referee_user_id'] ?? null;

        $match->update([
            'live_status' => Matches::LIVE_STATUS_PLAYING,
            'court' => $courtNo,
            'referee_id' => $courtRefId ?? $actor->id,
            'started_at' => now(),
            'paused_at' => null,
        ]);
        $this->writeSet1Score($match, 0, 0, confirmed: false);

        $code = $this->resolveMatchCode($locked, $matchId);
        $teamA = $this->boardService->formatTeamName($match->homeTeam, 'Đội A');
        $teamB = $this->boardService->formatTeamName($match->awayTeam, 'Đội B');

        $banner = [
            'court_no' => $courtNo,
            'match_id' => $matchId,
            'code' => $code,
            'team_a' => $teamA,
            'team_b' => $teamB,
            'called_at' => now()->toISOString(),
        ];

        $locked->update([
            'court_queues' => $queues,
            'court_active_matches' => $activeMap,
            'last_call_banner' => $banner,
        ]);

        $this->log($locked, $actor, DispatchLog::EVENT_MATCH_CALLED, "Gọi {$code} lên Sân {$courtNo}", $matchId, $courtNo);

        // Push notification cho VĐV 2 đội + trọng tài sân đó (SPEC Mục 9)
        if ($isBtcCall) {
            $this->notifier->notifyMatchCalledToCourt($match, $courtNo, $code, $courtRefId ? (int) $courtRefId : null);
        }

        // Push "Chuẩn bị" cho đội vừa lên vị trí thứ 2 trong hàng đợi (SPEC Mục 9)
        $this->notifySecondInQueueIfNeeded($locked->fresh(), $courtNo);
        $this->broadcast($locked->fresh(), 'match_called', ['banner' => $banner]);

        return [
            'match_id' => $matchId,
            'court_no' => $courtNo,
            'code' => $code,
            'banner' => $banner,
        ];
    }

    protected function notifySecondInQueueIfNeeded(DispatchSession $session, int $courtNo): void
    {
        $queue = $session->court_queues[(string) $courtNo] ?? [];
        if (count($queue) < 2) {
            return;
        }
        $secondMatchId = (int) $queue[1];
        $match = Matches::with(['homeTeam.members', 'awayTeam.members'])->find($secondMatchId);
        if (!$match || $match->status !== Matches::STATUS_PENDING) {
            return;
        }
        $estTime = now()->addMinutes($session->match_duration_minutes * 2)->format('H:i');
        $this->notifier->notifyMatchUpNextOnDeck($match, $courtNo, $estTime);
    }

    protected function writeSet1Score(Matches $match, int $scoreA, int $scoreB, bool $confirmed): void
    {
        MatchResult::updateOrCreate(
            ['match_id' => $match->id, 'team_id' => $match->home_team_id, 'set_number' => 1],
            [
                'score' => $scoreA,
                'team_score' => $scoreA,
                'opponent_score' => $scoreB,
                'won_match' => $confirmed && ($scoreA > $scoreB),
                'confirmed' => $confirmed,
            ]
        );
        MatchResult::updateOrCreate(
            ['match_id' => $match->id, 'team_id' => $match->away_team_id, 'set_number' => 1],
            [
                'score' => $scoreB,
                'team_score' => $scoreB,
                'opponent_score' => $scoreA,
                'won_match' => $confirmed && ($scoreB > $scoreA),
                'confirmed' => $confirmed,
            ]
        );
    }

    protected function log(DispatchSession $session, User $actor, string $eventType, string $message, ?int $matchId = null, ?int $courtNo = null): void
    {
        DispatchLog::create([
            'dispatch_session_id' => $session->id,
            'actor_user_id' => $actor->id,
            'actor_name' => $actor->full_name,
            'event_type' => $eventType,
            'match_id' => $matchId,
            'court_no' => $courtNo,
            'message' => $message,
            'created_at' => now(),
        ]);
    }

    protected function broadcast(DispatchSession $session, string $event, array $extra = []): void
    {
        broadcast(new DispatchSessionUpdated($session->id, $session->code, $event, $extra))->toOthers();
    }

    protected function assertBtc(DispatchSession $session, User $user): void
    {
        if (User::isAppAdmin($user->id)) {
            return;
        }

        $tournaments = Tournament::with('staff')->whereIn('id', $session->tournament_ids ?? [])->get();
        foreach ($tournaments as $t) {
            if ($t->hasOrganizerOrStaff($user->id)) {
                return;
            }
        }

        throw new RuntimeException('FORBIDDEN', 403);
    }

    protected function assertRefereeOrBtcForMatch(DispatchSession $session, int $matchId, User $user): int
    {
        $activeMap = $session->court_active_matches ?? [];
        $courtNo = null;
        foreach ($activeMap as $cNo => $mId) {
            if ((int) $mId === (int) $matchId) {
                $courtNo = (int) $cNo;
                break;
            }
        }

        if (User::isAppAdmin($user->id)) {
            return $courtNo ?? 1;
        }

        $tournaments = Tournament::with('staff')->whereIn('id', $session->tournament_ids ?? [])->get();
        foreach ($tournaments as $t) {
            if ($t->hasOrganizerOrStaff($user->id)) {
                return $courtNo ?? 1;
            }
        }

        if ($courtNo !== null) {
            $cfg = collect($session->court_configs ?? [])->firstWhere('court_no', $courtNo);
            if ((int) ($cfg['referee_user_id'] ?? 0) === (int) $user->id) {
                return $courtNo;
            }
        }

        throw new RuntimeException('FORBIDDEN', 403);
    }

    protected function resolveUserCourtNo(DispatchSession $session, User $user, bool $allowBtcAnyCourt = false): int
    {
        foreach ($session->court_configs ?? [] as $cfg) {
            if ((int) ($cfg['referee_user_id'] ?? 0) === (int) $user->id) {
                return (int) $cfg['court_no'];
            }
        }

        if ($allowBtcAnyCourt) {
            $this->assertBtc($session, $user);

            return 1;
        }

        throw new RuntimeException('FORBIDDEN', 403);
    }

    protected function resolveMatchCode(DispatchSession $session, int $matchId): string
    {
        $ctx = $this->boardService->loadSessionContext($session);
        $m = $ctx['matches']->firstWhere('id', $matchId);

        return (string) ($m?->getAttribute('_dispatch_full_code') ?? "#{$matchId}");
    }

    protected function inferDefaultDuration(?Tournament $tournament): int
    {
        $rules = $tournament?->tournamentTypes?->first()?->getMatchRuleConfig() ?? [];
        $points = (int) ($rules['points_to_win_set'] ?? 11);

        return $points >= 15 ? 20 : 15;
    }
}
