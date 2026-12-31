<?php

namespace App\Services\Dispatch;

use App\Models\DispatchSession;
use App\Models\Matches;
use App\Models\Tournament;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Xây dựng dữ liệu đọc (Board Snapshot, Mô phỏng, Khối lượng, Tiến độ, Màn Trọng tài)
 * cho SPEC Màn điều phối giải (Mục 2, 3, 4, 5, 6, 7).
 */
class DispatchBoardService
{
    private const CATEGORY_COLORS = ['blue', 'orange', 'purple', 'teal', 'pink', 'amber'];

    public function __construct(
        private DispatchSimulatorService $simulator,
    ) {}

    /**
     * Tải toàn bộ tournaments & matches thuộc phiên điều phối.
     *
     * @return array{tournaments: Collection, matches: Collection, category_meta: array}
     */
    public function loadSessionContext(DispatchSession $session): array
    {
        $ids = array_values(array_unique(array_map('intval', $session->tournament_ids ?? [])));
        $tournaments = Tournament::with([
            'tournamentTypes.groups',
            'courts.referee:id,full_name',
            'staff',
        ])->whereIn('id', $ids)->get();

        // Giữ nguyên thứ tự tournament_ids
        $tournaments = collect($ids)
            ->map(fn ($id) => $tournaments->firstWhere('id', $id))
            ->filter()
            ->values();

        $multi = $tournaments->count() >= 2;
        $categoryMeta = [];
        $typeToTournament = [];

        foreach ($tournaments as $idx => $t) {
            $prefix = $this->resolveCategoryPrefix($t, $idx);
            $categoryMeta[$t->id] = [
                'tournament_id' => $t->id,
                'index' => $idx,
                'name' => $t->name,
                'prefix' => $multi ? $prefix : '',
                'color' => self::CATEGORY_COLORS[$idx % count(self::CATEGORY_COLORS)],
                'is_mix' => $this->isMixCategory($t),
            ];
            foreach ($t->tournamentTypes as $tt) {
                $typeToTournament[$tt->id] = $t->id;
            }
        }

        $matches = Matches::whereIn('tournament_type_id', array_keys($typeToTournament))
            ->where('is_bye', false)
            ->with([
                'group:id,name',
                'tournamentType:id,tournament_id,format,match_rules',
                'homeTeam.members:users.id,users.full_name',
                'homeTeam.guestMembers.participant:id,guest_name',
                'awayTeam.members:users.id,users.full_name',
                'awayTeam.guestMembers.participant:id,guest_name',
                'referee:id,full_name',
                'submittedBy:id,full_name',
                'confirmedBy:id,full_name',
                'results',
            ])
            ->orderBy('id')
            ->get();

        // Gắn metadata mã trận & phân loại vòng
        $groupOrderCounter = [];
        $groupIndexByTournament = [];
        foreach ($matches as $m) {
            $tId = $typeToTournament[$m->tournament_type_id] ?? 0;
            $meta = $categoryMeta[$tId] ?? ['prefix' => '', 'index' => 0, 'name' => '', 'color' => 'blue', 'is_mix' => false];

            if ($m->group_id) {
                if (!isset($groupIndexByTournament[$tId][$m->group_id])) {
                    $groupIndexByTournament[$tId][$m->group_id] = count($groupIndexByTournament[$tId] ?? []);
                }
                $groupIdx = $groupIndexByTournament[$tId][$m->group_id];
                $groupOrderCounter[$m->group_id] = ($groupOrderCounter[$m->group_id] ?? 0) + 1;
                $orderInGroup = $groupOrderCounter[$m->group_id];
                $stageRank = 0;
                $groupLetter = $this->extractGroupLetter($m->group?->name, $groupIdx);
                $shortCode = "{$groupLetter}{$orderInGroup}";
            } else {
                $groupIdx = 0;
                [$stageRank, $totalKoRounds] = $this->resolveKnockoutStageInfo($m, $matches);
                $counterKey = $m->is_third_place
                    ? "ko_{$tId}_{$stageRank}_third"
                    : "ko_{$tId}_{$stageRank}";
                $groupOrderCounter[$counterKey] = ($groupOrderCounter[$counterKey] ?? 0) + 1;
                $orderInGroup = $groupOrderCounter[$counterKey];
                $shortCode = $this->formatKnockoutShortCode($stageRank, $totalKoRounds, $orderInGroup, (bool) $m->is_third_place);
            }

            $fullCode = $meta['prefix'] !== '' ? "{$meta['prefix']}-{$shortCode}" : $shortCode;
            $m->setAttribute('_dispatch_t_id', $tId);
            $m->setAttribute('_dispatch_cat_idx', $meta['index']);
            $m->setAttribute('_dispatch_cat_name', $meta['name']);
            $m->setAttribute('_dispatch_cat_color', $meta['color']);
            $m->setAttribute('_dispatch_cat_is_mix', $meta['is_mix']);
            $m->setAttribute('_dispatch_stage_rank', $stageRank);
            $m->setAttribute('_dispatch_group_idx', $groupIdx);
            $m->setAttribute('_dispatch_order_in_group', $orderInGroup);
            $m->setAttribute('_dispatch_short_code', $shortCode);
            $m->setAttribute('_dispatch_full_code', $m->dispatch_code ?: $fullCode);
        }

        return [
            'tournaments' => $tournaments,
            'matches' => $matches,
            'category_meta' => $categoryMeta,
        ];
    }

    /**
     * Chạy mô phỏng các kịch bản từ dữ liệu thực của phiên điều phối.
     *
     * @return array<string, mixed>
     */
    public function simulateForSession(
        DispatchSession $session,
        int $courtCount,
        int $matchDurationMinutes,
        ?Carbon $startTime = null,
    ): array {
        $ctx = $this->loadSessionContext($session);
        $matches = $ctx['matches'];
        $fromScratch = !$session->is_started;

        // Nếu đổi giữa chừng: chỉ xếp các trận chưa đánh (status = pending & live_status = waiting)
        $toSchedule = $fromScratch
            ? $matches
            : $matches->filter(fn (Matches $m) => $this->resolveDispatchStatus($m) === 'waiting')->values();

        $simItems = $toSchedule->map(function (Matches $m) {
            return [
                'id' => $m->id,
                'category_index' => (int) $m->getAttribute('_dispatch_cat_idx'),
                'category_name' => (string) $m->getAttribute('_dispatch_cat_name'),
                'category_is_mix' => (bool) $m->getAttribute('_dispatch_cat_is_mix'),
                'stage_rank' => (int) $m->getAttribute('_dispatch_stage_rank'),
                'group_index' => (int) $m->getAttribute('_dispatch_group_idx'),
                'order_in_group' => (int) $m->getAttribute('_dispatch_order_in_group'),
                'team_a_key' => $m->home_team_id ? "t:{$m->home_team_id}" : null,
                'team_b_key' => $m->away_team_id ? "t:{$m->away_team_id}" : null,
            ];
        })->all();

        // Tính thời điểm sân rảnh nếu đổi giữa chừng
        $courtFreeAt = [];
        $activeMap = $session->court_active_matches ?? [];
        $activeMatchIds = array_values(array_filter(array_map('intval', array_values($activeMap))));
        $matchById = $matches->keyBy('id');
        for ($c = 1; $c <= $courtCount; $c++) {
            if ($fromScratch) {
                $courtFreeAt[$c] = 0;
            } else {
                $activeId = $activeMap[(string) $c] ?? null;
                $activeMatch = $activeId ? $matchById->get((int) $activeId) : null;
                if ($activeMatch && in_array($this->resolveDispatchStatus($activeMatch), ['playing', 'paused'], true)) {
                    $elapsed = $activeMatch->started_at ? now()->diffInMinutes($activeMatch->started_at) : 0;
                    $courtFreeAt[$c] = max(2, $matchDurationMinutes - $elapsed);
                } else {
                    $courtFreeAt[$c] = 0;
                }
            }
        }

        $effectiveDuration = $fromScratch
            ? $matchDurationMinutes
            : max($matchDurationMinutes, $this->computeAvgActualDuration($matches, $matchDurationMinutes));

        return $this->simulator->simulateAll(
            $simItems,
            $courtCount,
            $effectiveDuration,
            $startTime ?? ($fromScratch ? ($session->started_at ?? now()) : now()),
            $ctx['tournaments']->count(),
            $courtFreeAt
        );
    }

    /**
     * Snapshot tổng thể cho Màn Máy tính / Máy tính bảng / Điện thoại BTC (SPEC Mục 4, 5, 6).
     *
     * @return array<string, mixed>
     */
    public function getBoardSnapshot(DispatchSession $session, ?int $filterTournamentId = null): array
    {
        $session->loadMissing(['tvScreens', 'logs']);
        $ctx = $this->loadSessionContext($session);
        $matches = $ctx['matches'];
        $matchById = $matches->keyBy('id');

        $courtConfigs = $this->resolveCourtConfigs($session, $ctx['tournaments']);
        $courtQueues = $session->court_queues ?? [];
        $activeMap = $session->court_active_matches ?? [];
        $activeMatchIds = array_values(array_filter(array_map('intval', array_values($activeMap))));

        // Tìm tập các đội đang đánh (playing/paused) trên các sân để check sanSang(tran)
        $busyTeamCourt = $this->buildBusyTeamCourtMap($matches, $activeMap);

        // Tính 5 chỉ số đầu trang theo đúng công thức SPEC Mục 2
        $metrics = $this->computeProgressMetrics($session, $matches, $activeMap);
        $avgDuration = $metrics['effective_duration_minutes'];

        // Danh sách trọng tài (để lấy tên & đếm số trận đã bắt)
        $refUserIds = collect($courtConfigs)->pluck('referee_user_id')->filter()->unique()->all();
        $refUsers = !empty($refUserIds) ? User::whereIn('id', $refUserIds)->get(['id', 'full_name'])->keyBy('id') : collect();

        $courtsData = [];
        for ($c = 1; $c <= $session->court_count; $c++) {
            $cfg = $courtConfigs[$c] ?? ['court_no' => $c, 'name' => "Sân {$c}", 'referee_user_id' => null];
            $refId = $cfg['referee_user_id'] ?? null;
            $refUser = $refId ? $refUsers->get($refId) : null;

            $activeMatchId = $activeMap[(string) $c] ?? null;
            $activeMatch = $activeMatchId ? $matchById->get((int) $activeMatchId) : null;
            if ($activeMatch && !in_array($this->resolveDispatchStatus($activeMatch), ['playing', 'paused'], true)) {
                $activeMatch = null;
            }

            $courtStatus = $activeMatch
                ? ($this->resolveDispatchStatus($activeMatch) === 'paused' ? 'paused' : 'playing')
                : 'empty';

            // Hàng đợi của sân (chỉ giữ trận đang chờ)
            $queueIds = $courtQueues[(string) $c] ?? [];
            $queueItems = [];
            $nextReady = null;
            $cursorTime = $activeMatch
                ? ($activeMatch->started_at ? $activeMatch->started_at->copy()->addMinutes($avgDuration) : now()->addMinutes($avgDuration))
                : now();
            if ($cursorTime->lt(now())) {
                $cursorTime = now()->addMinutes(2);
            }

            $position = 0;
            foreach ($queueIds as $mId) {
                /** @var Matches|null $qm */
                $qm = $matchById->get((int) $mId);
                if (!$qm || $this->resolveDispatchStatus($qm) !== 'waiting' || $this->isPendingConfirmation($qm, $activeMatchIds)) {
                    continue;
                }
                if ($filterTournamentId && (int) $qm->getAttribute('_dispatch_t_id') !== $filterTournamentId) {
                    // Vẫn tính giờ nối tiếp cho sân, chỉ đánh dấu filtered_out nếu lọc hạng mục
                    $cursorTime = $cursorTime->copy()->addMinutes($avgDuration);

                    continue;
                }

                $position++;
                $readyInfo = $this->checkMatchReady($qm, $matches, $busyTeamCourt);
                $card = $this->formatMatchCard($qm, $c, $position, $cursorTime, $readyInfo);
                $queueItems[] = $card;

                if ($nextReady === null && $readyInfo['ready']) {
                    $nextReady = $card;
                }
                $cursorTime = $cursorTime->copy()->addMinutes($avgDuration);
            }

            // Nếu có filterTournamentId, vẫn cần tìm nextReady trên toàn sân (không lọc hạng mục)
            if ($filterTournamentId !== null) {
                $nextReady = $this->findNextReadyMatch($queueIds, $matchById, $matches, $busyTeamCourt, $c);
            }

            $refMatchesCount = $refId
                ? $matches->where('referee_id', $refId)->whereIn('status', [Matches::STATUS_PENDING_CONFIRMATION, Matches::STATUS_COMPLETED])->count()
                : 0;

            $courtsData[] = [
                'court_no' => $c,
                'name' => $cfg['name'] ?? "Sân {$c}",
                'status' => $courtStatus,
                'referee' => $refUser ? [
                    'id' => $refUser->id,
                    'name' => $refUser->full_name,
                    'matches_officiated' => $refMatchesCount,
                ] : null,
                'active_match' => $activeMatch ? $this->formatMatchCard($activeMatch, $c, 0, null, ['ready' => true, 'reason' => null]) : null,
                'elapsed_minutes' => ($activeMatch && $activeMatch->started_at) ? max(0, (int) now()->diffInMinutes($activeMatch->started_at)) : null,
                'paused_minutes' => ($activeMatch && $activeMatch->paused_at) ? max(0, (int) now()->diffInMinutes($activeMatch->paused_at)) : null,
                'next_ready_match' => $nextReady,
                'queue_count' => count($queueItems),
                'estimated_finish_time' => $cursorTime->format('H:i'),
                'queue' => $queueItems,
            ];
        }

        // Danh sách Chờ BTC chốt:
        //  - Trận trọng tài gửi từ màn Điều phối (status = pending_confirmation)
        //  - Hoặc trận đã nhập điểm / 1 bên xác nhận từ màn Lịch thi đấu thường nhưng chưa chốt
        //    (và không phải trận đang đánh trực tiếp trên sân điều phối)
        $pendingConfirm = $matches
            ->filter(fn (Matches $m) => $this->isPendingConfirmation($m, $activeMatchIds))
            ->sortBy(fn (Matches $m) => $m->submitted_at ?? $m->updated_at)
            ->values()
            ->map(function (Matches $m) {
                [$scoreA, $scoreB] = $this->extractScore($m);
                $submittedAt = $m->submitted_at ?? $m->updated_at;

                return [
                    'match_id' => $m->id,
                    'code' => $m->getAttribute('_dispatch_full_code'),
                    'category_name' => $m->getAttribute('_dispatch_cat_name'),
                    'category_color' => $m->getAttribute('_dispatch_cat_color'),
                    'team_a' => $this->formatTeamName($m->homeTeam, 'Đội A'),
                    'team_b' => $this->formatTeamName($m->awayTeam, 'Đội B'),
                    'score_a' => $scoreA,
                    'score_b' => $scoreB,
                    'note' => $m->dispatch_note,
                    'submitted_by' => $m->submittedBy?->only(['id', 'full_name'])
                        ?? $m->referee?->only(['id', 'full_name']),
                    'submitted_at' => $submittedAt?->toISOString(),
                    'waiting_minutes' => $submittedAt ? max(0, (int) now()->diffInMinutes($submittedAt)) : 0,
                ];
            });

        // Chip hạng mục kèm tiến độ x/tổng
        $categories = [];
        foreach ($ctx['category_meta'] as $tId => $meta) {
            $catMatches = $matches->filter(fn (Matches $m) => (int) $m->getAttribute('_dispatch_t_id') === (int) $tId);
            $categories[] = [
                'tournament_id' => $tId,
                'name' => $meta['name'],
                'prefix' => $meta['prefix'],
                'color' => $meta['color'],
                'confirmed_count' => $catMatches->where('status', Matches::STATUS_COMPLETED)->count(),
                'total_count' => $catMatches->count(),
            ];
        }

        return [
            'session' => [
                'id' => $session->id,
                'name' => $session->name,
                'code' => $session->code,
                'is_started' => (bool) $session->is_started,
                'is_multi_category' => $session->isMultiCategory(),
                'scenario' => $session->scenario,
                'scenario_label' => $session->scenario_label,
                'match_duration_minutes' => $session->match_duration_minutes,
                'court_count' => $session->court_count,
                'started_at' => $session->started_at?->toISOString(),
                'last_call_banner' => $session->last_call_banner,
            ],
            'metrics' => $metrics,
            'categories' => $categories,
            'courts' => $courtsData,
            'pending_confirmations' => $pendingConfirm,
            'workload' => $this->buildWorkloadStats($matches, $courtsData, $courtConfigs, $refUsers, $busyTeamCourt),
            'logs' => $session->logs()->limit(7)->get()->map(fn ($l) => [
                'id' => $l->id,
                'time' => $l->created_at?->format('H:i'),
                'actor_name' => $l->actor_name,
                'event_type' => $l->event_type,
                'message' => $l->message,
                'court_no' => $l->court_no,
                'match_id' => $l->match_id,
            ])->values(),
            'tv_screens' => $session->tvScreens->map(fn ($tv) => [
                'id' => $tv->id,
                'screen_no' => $tv->screen_no,
                'slug' => $tv->slug,
                'public_url' => $tv->public_url,
                'display_mode' => $tv->display_mode,
                'category_tournament_id' => $tv->category_tournament_id,
            ])->values(),
        ];
    }

    /**
     * Màn điện thoại Trọng tài (SPEC Mục 7): chỉ thấy sân được phân công của mình.
     *
     * @return array<string, mixed>
     */
    public function getRefereeCourtView(DispatchSession $session, User $referee, ?int $courtNoOverride = null): array
    {
        $ctx = $this->loadSessionContext($session);
        $courtConfigs = $this->resolveCourtConfigs($session, $ctx['tournaments']);

        $assignedCourtNo = $courtNoOverride;
        if ($assignedCourtNo === null) {
            foreach ($courtConfigs as $cNo => $cfg) {
                if ((int) ($cfg['referee_user_id'] ?? 0) === (int) $referee->id) {
                    $assignedCourtNo = (int) $cNo;
                    break;
                }
            }
        }

        if ($assignedCourtNo === null) {
            return [
                'assigned' => false,
                'court_no' => null,
                'message' => 'Bạn chưa được phân công sân nào trong phiên điều phối này.',
            ];
        }

        $board = $this->getBoardSnapshot($session);
        $court = collect($board['courts'])->firstWhere('court_no', $assignedCourtNo);

        // Tìm trận gần nhất trọng tài này vừa gửi trên sân này (nếu chưa chốt) để hiện nút "Sửa lại"
        $lastSubmitted = $ctx['matches']
            ->filter(fn (Matches $m) => (int) $m->submitted_by === (int) $referee->id && (int) $m->court === $assignedCourtNo)
            ->sortByDesc('submitted_at')
            ->first();

        $canReopen = $lastSubmitted !== null
            && $lastSubmitted->status === Matches::STATUS_PENDING_CONFIRMATION
            && ($court['status'] ?? 'empty') === 'empty';

        return [
            'assigned' => true,
            'session_id' => $session->id,
            'session_name' => $session->name,
            'court_no' => $assignedCourtNo,
            'court_name' => $court['name'] ?? "Sân {$assignedCourtNo}",
            'referee_name' => $referee->full_name,
            'status' => $court['status'] ?? 'empty',
            'active_match' => $court['active_match'] ?? null,
            'next_match' => $court['next_ready_match'] ?? null,
            'remaining_in_queue' => $court['queue_count'] ?? 0,
            'last_submitted' => $lastSubmitted ? [
                'match_id' => $lastSubmitted->id,
                'code' => $lastSubmitted->getAttribute('_dispatch_full_code'),
                'status' => $lastSubmitted->status,
                'is_confirmed_by_btc' => $lastSubmitted->status === Matches::STATUS_COMPLETED,
                'can_reopen' => $canReopen,
                'note' => $lastSubmitted->dispatch_note,
                'score' => $this->extractScore($lastSubmitted),
            ] : null,
        ];
    }

    /**
     * Hàm sanSang(tran) theo đúng SPEC Mục 2.
     *
     * @return array{ready: bool, reason: ?string}
     */
    public function checkMatchReady(Matches $match, Collection $allMatches, array $busyTeamCourt): array
    {
        if (!$match->home_team_id || !$match->away_team_id) {
            return ['ready' => false, 'reason' => 'Chờ kết quả vòng trước'];
        }

        if (isset($busyTeamCourt[$match->home_team_id])) {
            $name = $this->formatTeamName($match->homeTeam, 'Đội A');
            $courtNo = $busyTeamCourt[$match->home_team_id];

            return ['ready' => false, 'reason' => "{$name} đang ở Sân {$courtNo}"];
        }

        if (isset($busyTeamCourt[$match->away_team_id])) {
            $name = $this->formatTeamName($match->awayTeam, 'Đội B');
            $courtNo = $busyTeamCourt[$match->away_team_id];

            return ['ready' => false, 'reason' => "{$name} đang ở Sân {$courtNo}"];
        }

        // Vòng loại trực tiếp: vòng trước cùng hạng mục phải đã chốt hết (STATUS_COMPLETED)
        $stageRank = (int) $match->getAttribute('_dispatch_stage_rank');
        if ($stageRank > 0) {
            $sameTypeUnfinishedPrev = $allMatches->contains(function (Matches $other) use ($match, $stageRank) {
                return (int) $other->tournament_type_id === (int) $match->tournament_type_id
                    && (int) $other->getAttribute('_dispatch_stage_rank') < $stageRank
                    && $other->status !== Matches::STATUS_COMPLETED;
            });

            if ($sameTypeUnfinishedPrev) {
                return ['ready' => false, 'reason' => 'Chờ vòng trước cùng hạng mục chốt hết'];
            }
        }

        return ['ready' => true, 'reason' => null];
    }

    public function resolveDispatchStatus(Matches $m): string
    {
        if ($m->status === Matches::STATUS_COMPLETED) {
            return 'completed';
        }
        if ($m->status === Matches::STATUS_PENDING_CONFIRMATION) {
            return 'pending_confirmation';
        }
        if ($m->live_status === Matches::LIVE_STATUS_PAUSED) {
            return 'paused';
        }
        if (in_array($m->live_status, [Matches::LIVE_STATUS_PLAYING, Matches::LIVE_STATUS_TIMEOUT, Matches::LIVE_STATUS_BETWEEN_SETS], true)) {
            return 'playing';
        }

        return 'waiting';
    }

    /**
     * Trận có đang chờ BTC chốt hay không (gom cả 2 nguồn):
     *  1. Trọng tài gửi kết quả từ màn Điều phối (`status = pending_confirmation`).
     *  2. Trọng tài / VĐV nhập điểm ở màn Lịch thi đấu hoặc màn Trọng tài thường
     *     nhưng chưa được chốt (`status != completed`, có `results` hoặc 1 bên đã confirm,
     *     và không phải trận đang đánh trực tiếp trên sân của phiên điều phối).
     *
     * @param  int[]  $activeMatchIds
     */
    public function isPendingConfirmation(Matches $m, array $activeMatchIds = []): bool
    {
        if ($m->status === Matches::STATUS_COMPLETED || $m->live_status === Matches::LIVE_STATUS_CANCELLED) {
            return false;
        }
        if ($m->status === Matches::STATUS_PENDING_CONFIRMATION) {
            return true;
        }
        if (in_array((int) $m->id, $activeMatchIds, true)) {
            return false;
        }

        return $m->results->isNotEmpty()
            || (bool) $m->home_team_confirm
            || (bool) $m->away_team_confirm;
    }

    /**
     * Tính 5 chỉ số tiến độ theo công thức chuẩn SPEC Mục 2.
     */
    public function computeProgressMetrics(DispatchSession $session, Collection $matches, array $activeMap): array
    {
        $total = $matches->count();
        $confirmed = $matches->where('status', Matches::STATUS_COMPLETED)->count();
        $remaining = max(0, $total - $confirmed);
        $courtCount = max(1, (int) $session->court_count);
        $plannedDuration = max(5, (int) $session->match_duration_minutes);

        $avgActual = $this->computeAvgActualDuration($matches, $plannedDuration);
        $effectiveDuration = max($plannedDuration, $avgActual);

        // duKienXong = bâyGiờ + ceil((conLai - soSan) / soSan) * tbThucTe + 6
        $extraWaves = $remaining > $courtCount ? (int) ceil(($remaining - $courtCount) / $courtCount) : 0;
        $estFinish = $remaining > 0
            ? now()->copy()->addMinutes($extraWaves * $avgActual + 6)
            : now();

        $startTime = $session->started_at ?? now();
        $plannedWaves = $total > 0 ? (int) ceil($total / $courtCount) : 0;
        $plannedFinish = $startTime->copy()->addMinutes($plannedWaves * $plannedDuration);

        $delayMinutes = max(0, (int) $plannedFinish->diffInMinutes($estFinish, false));

        // sanHoatDong = số sân có trận đang đánh và không tạm dừng
        $matchById = $matches->keyBy('id');
        $activeCourts = 0;
        for ($c = 1; $c <= $courtCount; $c++) {
            $mId = $activeMap[(string) $c] ?? null;
            $m = $mId ? $matchById->get((int) $mId) : null;
            if ($m && $this->resolveDispatchStatus($m) === 'playing') {
                $activeCourts++;
            }
        }

        return [
            'elapsed_minutes' => $session->started_at ? max(0, (int) now()->diffInMinutes($session->started_at)) : 0,
            'confirmed_count' => $confirmed,
            'total_count' => $total,
            'avg_actual_duration' => $avgActual,
            'planned_duration' => $plannedDuration,
            'effective_duration_minutes' => $effectiveDuration,
            'estimated_finish_at' => $estFinish->format('H:i'),
            'planned_finish_at' => $plannedFinish->format('H:i'),
            'delay_minutes' => $delayMinutes,
            'active_courts' => $activeCourts,
            'total_courts' => $courtCount,
        ];
    }

    public function resolveCourtConfigs(DispatchSession $session, Collection $tournaments): array
    {
        $configs = [];
        $saved = $session->court_configs ?? [];
        foreach ($saved as $item) {
            if (isset($item['court_no'])) {
                $configs[(int) $item['court_no']] = $item;
            }
        }

        // Fallback đọc phân công trọng tài từ thiết lập giải gốc nếu chưa override
        $defaultCourts = $tournaments->flatMap(fn ($t) => $t->courts)->sortBy('sort_order')->values();
        for ($c = 1; $c <= $session->court_count; $c++) {
            if (!isset($configs[$c])) {
                $orig = $defaultCourts->get($c - 1);
                $configs[$c] = [
                    'court_no' => $c,
                    'name' => $orig?->name ?? "Sân {$c}",
                    'referee_user_id' => $orig?->referee_user_id,
                ];
            }
        }

        return $configs;
    }

    public function formatTeamName($team, string $fallback): string
    {
        if (!$team) {
            return $fallback;
        }
        $names = collect();
        foreach ($team->members as $m) {
            $names->push($m->full_name);
        }
        foreach ($team->guestMembers as $g) {
            $names->push($g->name ?? $g->participant?->guest_name);
        }
        $filtered = $names->filter()->values();

        return $filtered->isNotEmpty() ? $filtered->implode(' & ') : ($team->name ?: $fallback);
    }

    public function extractScore(Matches $m): array
    {
        if ($m->mlp_home_games_won !== null || $m->mlp_away_games_won !== null) {
            return [(int) ($m->mlp_home_games_won ?? 0), (int) ($m->mlp_away_games_won ?? 0)];
        }
        if ($m->results->isEmpty()) {
            return [0, 0];
        }
        $setNo = $m->current_set ?: $m->results->max('set_number');
        $setRes = $m->results->where('set_number', $setNo);
        $home = $setRes->firstWhere('team_id', $m->home_team_id);
        $away = $setRes->firstWhere('team_id', $m->away_team_id);

        return [(int) ($home?->score ?? 0), (int) ($away?->score ?? 0)];
    }

    protected function buildBusyTeamCourtMap(Collection $matches, array $activeMap): array
    {
        $map = [];
        $byId = $matches->keyBy('id');
        foreach ($activeMap as $courtNo => $matchId) {
            $m = $matchId ? $byId->get((int) $matchId) : null;
            if (!$m || !in_array($this->resolveDispatchStatus($m), ['playing', 'paused'], true)) {
                continue;
            }
            if ($m->home_team_id) {
                $map[(int) $m->home_team_id] = (int) $courtNo;
            }
            if ($m->away_team_id) {
                $map[(int) $m->away_team_id] = (int) $courtNo;
            }
        }

        return $map;
    }

    protected function findNextReadyMatch(array $queueIds, Collection $matchById, Collection $allMatches, array $busyTeamCourt, int $courtNo): ?array
    {
        $pos = 0;
        foreach ($queueIds as $mId) {
            $qm = $matchById->get((int) $mId);
            if (!$qm || $this->resolveDispatchStatus($qm) !== 'waiting') {
                continue;
            }
            $pos++;
            $readyInfo = $this->checkMatchReady($qm, $allMatches, $busyTeamCourt);
            if ($readyInfo['ready']) {
                return $this->formatMatchCard($qm, $courtNo, $pos, null, $readyInfo);
            }
        }

        return null;
    }

    protected function formatMatchCard(Matches $m, int $courtNo, int $position, ?Carbon $estStart, array $readyInfo): array
    {
        [$scoreA, $scoreB] = $this->extractScore($m);
        $rules = $m->tournamentType?->getMatchRuleConfig() ?? [];

        return [
            'match_id' => $m->id,
            'code' => $m->getAttribute('_dispatch_full_code'),
            'short_code' => $m->getAttribute('_dispatch_short_code'),
            'tournament_id' => (int) $m->getAttribute('_dispatch_t_id'),
            'category_name' => $m->getAttribute('_dispatch_cat_name'),
            'category_color' => $m->getAttribute('_dispatch_cat_color'),
            'court_no' => $courtNo,
            'queue_position' => $position,
            'status' => $this->resolveDispatchStatus($m),
            'team_a_id' => $m->home_team_id,
            'team_b_id' => $m->away_team_id,
            'team_a' => $this->formatTeamName($m->homeTeam, 'Chờ vòng trước'),
            'team_b' => $this->formatTeamName($m->awayTeam, 'Chờ vòng trước'),
            'score_a' => $scoreA,
            'score_b' => $scoreB,
            'points_to_win' => (int) ($rules['points_to_win_set'] ?? 11),
            'win_by' => (int) ($rules['winning_rule'] ?? 2),
            'note' => $m->dispatch_note,
            'estimated_start_time' => $estStart?->format('H:i'),
            'ready' => $readyInfo['ready'],
            'not_ready_reason' => $readyInfo['reason'],
        ];
    }

    protected function buildWorkloadStats(Collection $matches, array $courtsData, array $courtConfigs, Collection $refUsers, array $busyTeamCourt): array
    {
        // Đội: tính thời gian nghỉ tới trận tiếp theo
        $teamNextEst = [];
        foreach ($courtsData as $court) {
            foreach ($court['queue'] as $item) {
                $est = $item['estimated_start_time'] ? Carbon::createFromFormat('H:i', $item['estimated_start_time']) : now();
                $mins = max(0, (int) now()->diffInMinutes($est, false));
                foreach (['team_a_id' => 'team_a', 'team_b_id' => 'team_b'] as $idKey => $nameKey) {
                    $tid = $item[$idKey];
                    if (!$tid) {
                        continue;
                    }
                    if (!isset($teamNextEst[$tid]) || $mins < $teamNextEst[$tid]['rest_minutes']) {
                        $teamNextEst[$tid] = [
                            'team_id' => $tid,
                            'team_name' => $item[$nameKey],
                            'category_name' => $item['category_name'],
                            'category_color' => $item['category_color'],
                            'on_court' => $busyTeamCourt[$tid] ?? null,
                            'rest_minutes' => $mins,
                            'warning' => ($mins < 5 || $mins > 30),
                        ];
                    }
                }
            }
        }
        $teams = array_values($teamNextEst);
        usort($teams, fn ($a, $b) => $a['rest_minutes'] <=> $b['rest_minutes']);
        $teams = array_slice($teams, 0, 7);

        // Trọng tài: số trận đã bắt, thời gian làm liên tục (cảnh báo vàng >= 90')
        $referees = [];
        foreach ($courtConfigs as $cNo => $cfg) {
            $refId = $cfg['referee_user_id'] ?? null;
            if (!$refId) {
                continue;
            }
            $u = $refUsers->get($refId);
            $officiated = $matches->where('referee_id', $refId);
            $doneCount = $officiated->whereIn('status', [Matches::STATUS_PENDING_CONFIRMATION, Matches::STATUS_COMPLETED])->count();
            $firstStart = $officiated->whereNotNull('started_at')->min('started_at');
            $continuousMins = $firstStart ? max(0, (int) now()->diffInMinutes(Carbon::parse($firstStart))) : 0;

            $referees[] = [
                'user_id' => $refId,
                'name' => $u?->full_name ?? "TT #{$refId}",
                'court_no' => $cNo,
                'matches_officiated' => $doneCount,
                'continuous_minutes' => $continuousMins,
                'warning' => $continuousMins >= 90,
            ];
        }

        return [
            'teams' => $teams,
            'referees' => $referees,
        ];
    }

    protected function computeAvgActualDuration(Collection $matches, int $fallback): int
    {
        $durations = $matches
            ->filter(fn (Matches $m) => $m->status === Matches::STATUS_COMPLETED && $m->started_at && $m->finished_at)
            ->map(fn (Matches $m) => max(1, (int) $m->started_at->diffInMinutes($m->finished_at)))
            ->values();

        if ($durations->isEmpty()) {
            return $fallback;
        }

        return (int) round($durations->avg());
    }

    protected function resolveCategoryPrefix(Tournament $t, int $idx): string
    {
        $name = mb_strtolower($t->name);
        if (str_contains($name, 'nam nữ') || str_contains($name, 'mix')) {
            return 'MIX';
        }
        if (str_contains($name, 'nữ')) {
            return 'NỮ';
        }
        if (str_contains($name, 'nam')) {
            return 'NAM';
        }

        return 'HM' . ($idx + 1);
    }

    protected function isMixCategory(Tournament $t): bool
    {
        $name = mb_strtolower($t->name);

        return str_contains($name, 'nam nữ') || str_contains($name, 'mix');
    }

    protected function extractGroupLetter(?string $groupName, int $idx): string
    {
        if ($groupName && preg_match('/([A-Z])$/i', trim($groupName), $m)) {
            return strtoupper($m[1]);
        }

        return chr(ord('A') + ($idx % 26));
    }

    /**
     * @return array{0: int, 1: int} [stageRank (1-based), totalKoRounds]
     */
    protected function resolveKnockoutStageInfo(Matches $m, Collection $allMatches): array
    {
        $koRounds = $allMatches
            ->where('tournament_type_id', $m->tournament_type_id)
            ->whereNull('group_id')
            ->where('is_third_place', false)
            ->pluck('round')
            ->unique()
            ->sort()
            ->values();

        if ($koRounds->isEmpty()) {
            $koRounds = $allMatches
                ->where('tournament_type_id', $m->tournament_type_id)
                ->whereNull('group_id')
                ->pluck('round')
                ->unique()
                ->sort()
                ->values();
        }

        $total = max(1, $koRounds->count());
        $pos = $koRounds->search($m->round);
        $stageRank = $pos === false ? $total : ((int) $pos + 1);

        return [$stageRank, $total];
    }

    protected function formatKnockoutShortCode(int $stageRank, int $totalKoRounds, int $order, bool $isThirdPlace): string
    {
        if ($isThirdPlace) {
            return 'Tranh hạng 3';
        }

        $roundsFromFinal = max(0, $totalKoRounds - $stageRank);

        return match ($roundsFromFinal) {
            0 => $order === 1 ? 'Chung kết' : "Chung kết {$order}",
            1 => "Bán kết {$order}",
            2 => "Tứ kết {$order}",
            default => 'Vòng 1/' . (2 ** $roundsFromFinal) . " - {$order}",
        };
    }
}
