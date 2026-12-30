<?php

namespace App\Services;

use App\Enums\ClubFundContributionStatus;
use App\Enums\ClubMemberRole;
use App\Enums\ClubNotificationPriority;
use App\Enums\ClubNotificationStatus;
use App\Enums\ClubNotificationType;
use App\Enums\PaymentStatusEnum;
use App\Exceptions\BusinessException;
use App\Models\Club\Club;
use App\Models\Club\ClubFundCollection;
use App\Models\Club\ClubFundContribution;
use App\Models\MiniMatch;
use App\Models\MiniParticipant;
use App\Models\MiniParticipantPayment;
use App\Models\MiniTeam;
use App\Models\MiniTeamMember;
use App\Models\MiniTournament;
use App\Models\MiniTournamentStaff;
use App\Services\Club\ClubFundContributionService;
use App\Services\Club\ClubNotificationService;
use App\Support\MiniTeamNameBuilder;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class MiniTournamentService
{
    public function __construct(
        protected ClubFundContributionService $fundContributionService,
    ) {}

    public function createTournament(array $data, int $userId): MiniTournament
    {
        $recurringSchedule = $data['recurring_schedule'] ?? null;
        $seriesId = $recurringSchedule ? Str::uuid()->toString() : null;

        // use_club_fund = true: kèo miễn phí cho member, CLB chi tiền.
        // has_fee và fee_amount vẫn giữ nguyên (số tiền CLB chi cho kèo đấu).

        $isClubFund = filter_var($data['use_club_fund'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $isIncludedInClubFund = filter_var($data['included_in_club_fund'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $hasFee = filter_var($data['has_fee'] ?? false, FILTER_VALIDATE_BOOLEAN);

        // fee_amount must be non-null: 0 when free, otherwise the sent amount
        $feeAmount = $hasFee ? (int) ($data['fee_amount'] ?? 0) : 0;

        // Exclude fee fields from spread — we'll set them explicitly
        $dataForCreate = collect($data)->except([
            'use_club_fund', 'included_in_club_fund', 'club_fund_collection_id', 'fee_amount',
        ])->toArray();

        $matchFormat = $data['match_format'] ?? null;
        // #27: Kèo mới tạo chưa bắt đầu buổi chơi -> KHÔNG đặt session_status = ONGOING ngay lúc tạo
        $sessionStatus = null;
        if (in_array($matchFormat, [
            MiniTournament::MATCH_FORMAT_MIXED_GENDER,
            MiniTournament::MATCH_FORMAT_RANK_PAIRING,
        ], true)) {
            $sessionStatus = MiniTournament::SESSION_STATUS_PENDING_GROUP;
        }

        $isSessionStarted = false;

        $miniTournament = MiniTournament::create([
            ...$dataForCreate,
            'created_by' => $userId,
            'recurrence_series_id' => $seriesId,
            'use_club_fund' => $isClubFund,
            'included_in_club_fund' => $isIncludedInClubFund,
            'club_fund_collection_id' => $data['club_fund_collection_id'] ?? null,
            'fee_amount' => $feeAmount,
            'club_id' => $data['club_id'] ?? null,
            'session_status' => $sessionStatus,
            'is_session_started' => $isSessionStarted,
        ]);

        // Thêm creator làm organizer để tính hasAdvancedMiniTournament
        MiniTournamentStaff::firstOrCreate([
            'mini_tournament_id' => $miniTournament->id,
            'user_id' => $userId,
        ], [
            'role' => MiniTournamentStaff::ROLE_ORGANIZER,
        ]);

        // Chỉ tạo participant + payment cho creator khi creator_join = true
        if ($miniTournament->creator_join) {
            $participant = MiniParticipant::create([
                'mini_tournament_id' => $miniTournament->id,
                'user_id' => $userId,
                'is_confirmed' => true,
                'is_invited' => false,
                'payment_status' => PaymentStatusEnum::CONFIRMED,
            ]);

            $this->attachUserToMiniTournamentClubFund($miniTournament, $userId);

            if ($miniTournament->has_fee && !$miniTournament->auto_split_fee && !$miniTournament->use_club_fund) {
                // Chủ kèo không nộp tiền thực nên ghi nhận amount = 0 (miễn phí), không cộng ảo vào Đã thu
                MiniParticipantPayment::create([
                    'mini_tournament_id' => $miniTournament->id,
                    'participant_id' => $participant->id,
                    'user_id' => $userId,
                    'amount' => 0,
                    'status' => MiniParticipantPayment::STATUS_CONFIRMED,
                    'paid_at' => now(),
                    'confirmed_at' => now(),
                    'confirmed_by' => $userId,
                    'admin_note' => 'Chủ kèo (miễn phí)',
                ]);
            }
        }

        // Tạo batch occurrences nếu là recurring
        if ($miniTournament->isRecurring() && $seriesId) {
            $this->createBatchOccurrencesForNewSeries($miniTournament, $userId);
        }

        if ($miniTournament->club_id) {
            $club = Club::find($miniTournament->club_id);
            if ($club) {
                app(ClubNotificationService::class)->createNotification(
                    $club,
                    [
                        'club_notification_type_id' => ClubNotificationType::Event->value,
                        'title' => "Kèo mới: {$miniTournament->name}",
                        'content' => "CLB {$club->name} tổ chức kèo mới \"{$miniTournament->name}\". "
                            . 'Thời gian: ' . ($miniTournament->start_time ? $miniTournament->start_time->format('H:i d/m/Y') : 'N/A') . '. '
                            . ($miniTournament->address ? "Địa điểm: {$miniTournament->address}" : ''),
                        'priority' => ClubNotificationPriority::Normal,
                        'status' => ClubNotificationStatus::Sent,
                        'metadata' => [
                            'entity_type' => 'mini_tournament',
                            'entity_id' => $miniTournament->id,
                        ],
                    ],
                    $userId
                );
            }
        }

        return $miniTournament;
    }

    /**
     * Khởi tạo recurrence_series_id và sinh các kèo con nếu kèo ban đầu không lặp lại
     * nhưng sau đó được cập nhật (edit) sang có lịch lặp lại.
     */
    public function ensureRecurrenceSeriesInitialized(MiniTournament $miniTournament, int $userId): void
    {
        if (!$miniTournament->isRecurring() || !empty($miniTournament->recurrence_series_id)) {
            return;
        }

        $seriesId = Str::uuid()->toString();
        $miniTournament->update([
            'recurrence_series_id' => $seriesId,
            'recurrence_series_cancelled_at' => null,
        ]);

        $this->createBatchOccurrencesForNewSeries($miniTournament->fresh(), $userId);
    }

    public function generateOccurrenceStartTimesForPeriod(MiniTournament $tournament): array
    {
        $schedule = $tournament->getRecurringScheduleRaw();
        if (!$schedule || empty($schedule['period'])) {
            return [];
        }

        $start = $tournament->start_time ? Carbon::parse($tournament->start_time) : Carbon::now();
        $timeString = $start->format('H:i:s');
        $period = $schedule['period'];
        $list = [];

        if ($period === 'weekly') {
            $weekDays = $schedule['week_days'] ?? [];
            if (empty($weekDays)) {
                return [];
            }
            $lookAheadDate = Carbon::now()->addDays(30);
            $end = $lookAheadDate->copy()->startOfDay();
            for ($d = $start->copy()->startOfDay(); $d->lte($end); $d->addDay()) {
                if (in_array((int) $d->dayOfWeek, array_map('intval', $weekDays), true)) {
                    $dWithTime = $d->copy()->setTimeFromTimeString($timeString);
                    if ($dWithTime->gte($start) && $dWithTime->gt(Carbon::now())) {
                        $list[] = $dWithTime;
                    }
                }
            }

            return $list;
        }

        $parts = $tournament->getRecurringDateParts();
        if (!$parts) {
            return [];
        }

        $day = (int) $parts['day'];
        $month = (int) $parts['month'];

        if ($period === 'monthly') {
            $lookAheadLimit = Carbon::now()->addDays(30);
            for ($i = 0; $i < 12; $i++) {
                $base = $start->copy()->addMonths($i)->startOfMonth();
                $effectiveDay = min($day, $base->daysInMonth);
                $occurrence = $base->copy()->day($effectiveDay)->setTimeFromTimeString($timeString);
                if ($occurrence->gte($start)) {
                    if ($occurrence->gt($lookAheadLimit)) {
                        break;
                    }
                    $list[] = $occurrence;
                }
            }

            return $list;
        }

        if ($period === 'quarterly') {
            $monthPositionInQuarter = (($month - 1) % 3) + 1;
            $currentQuarter = (int) $start->quarter;
            $startYear = $start->year;
            $startMonth = ($currentQuarter - 1) * 3 + $monthPositionInQuarter;
            if ($startMonth < $start->month) {
                $startYear++;
            } elseif ($startMonth === $start->month && $day < $start->day) {
                $startYear++;
            }

            $lookAheadLimit = Carbon::now()->addDays(30);
            $count = 0;
            $y = $startYear;
            $m = $startMonth;
            while ($count < 4) {
                if ($m > 12) {
                    $m -= 12;
                    $y++;
                }
                $base = Carbon::create($y, $m, 1);
                $effectiveDay = min($day, $base->daysInMonth);
                $occurrence = $base->copy()->day($effectiveDay)->setTimeFromTimeString($timeString);
                if ($occurrence->gte($start)) {
                    if ($occurrence->gt($lookAheadLimit)) {
                        break;
                    }
                    $list[] = $occurrence;
                    $count++;
                }
                $m += 3;
            }

            return $list;
        }

        if ($period === 'yearly') {
            $lookAheadLimit = Carbon::now()->addDays(30);
            $year = $start->year;
            for ($y = 0; $y < 5; $y++) {
                $targetYear = $year + $y;
                $base = Carbon::create($targetYear, $month, 1);
                $effectiveDay = min($day, $base->daysInMonth);
                $occurrence = $base->copy()->day($effectiveDay)->setTimeFromTimeString($timeString);
                if ($occurrence->gte($start)) {
                    if ($occurrence->gt($lookAheadLimit)) {
                        break;
                    }
                    $list[] = $occurrence;
                }
            }

            return $list;
        }

        return [];
    }

    private function createBatchOccurrencesForNewSeries(MiniTournament $firstTournament, int $userId): void
    {
        $seriesId = $firstTournament->recurrence_series_id;
        if (!$seriesId) {
            return;
        }

        $startTimes = $this->generateOccurrenceStartTimesForPeriod($firstTournament);
        $firstStart = $firstTournament->start_time ? Carbon::parse($firstTournament->start_time)->copy()->startOfMinute() : null;

        foreach ($startTimes as $nextStartTime) {
            $nextStart = $nextStartTime->copy()->startOfMinute();
            if ($firstStart && $nextStart->eq($firstStart)) {
                continue;
            }
            // Safety net: never create occurrences in the past
            if ($nextStart->lt(Carbon::now())) {
                continue;
            }
            $this->createNextOccurrenceIfMissing($firstTournament, $nextStartTime, $userId, $seriesId);
        }
    }

    public function createNextOccurrenceIfMissing(
        MiniTournament $tournament,
        Carbon $nextStartTime,
        int $userId,
        ?string $recurrenceSeriesId = null
    ): ?MiniTournament {
        $seriesId = $recurrenceSeriesId ?? $tournament->recurrence_series_id;
        if (!$seriesId) {
            return null;
        }

        $nextStart = $nextStartTime->copy()->startOfMinute();
        $exists = MiniTournament::where('recurrence_series_id', $seriesId)
            ->whereBetween('start_time', [$nextStart->copy(), $nextStart->copy()->endOfMinute()])
            ->exists();

        if ($exists) {
            return null;
        }

        return $this->createNextOccurrence($tournament, $nextStartTime, $userId, $seriesId);
    }

    private function createNextOccurrence(MiniTournament $tournament, Carbon $nextStartTime, int $userId, ?string $recurrenceSeriesId = null): MiniTournament
    {
        $duration = $tournament->duration ?? ($tournament->end_time ? $tournament->start_time->diffInMinutes($tournament->end_time) : null);
        $nextEndTime = $duration ? $nextStartTime->copy()->addMinutes($duration) : null;

        $seriesId = $recurrenceSeriesId ?? $tournament->recurrence_series_id;

        // Replicate tournament but exclude session fields so each occurrence starts fresh
        $newTournament = $tournament->replicate([
            'status',
            'recurrence_series_cancelled_at',
            'session_status',
            'session_started_at',
            'is_session_started',
        ]);

        // #27: Kèo lặp lại mới tạo chưa tới giờ -> KHÔNG đặt session_status = ONGOING
        $matchFormat = $tournament->match_format;
        if (in_array($matchFormat, [
            MiniTournament::MATCH_FORMAT_MIXED_GENDER,
            MiniTournament::MATCH_FORMAT_RANK_PAIRING,
        ], true)) {
            $newTournament->session_status = MiniTournament::SESSION_STATUS_PENDING_GROUP;
        } else {
            $newTournament->session_status = null;
        }
        $newTournament->is_session_started = false;

        $newTournament->start_time = $nextStartTime;
        $newTournament->end_time = $nextEndTime;
        $newTournament->recurrence_series_id = $seriesId;
        $newTournament->recurrence_series_cancelled_at = null;
        $newTournament->save();

        $this->syncStaffAndCreatorForOccurrence($tournament, $newTournament, $userId);

        return $newTournament;
    }

    private function syncStaffAndCreatorForOccurrence(MiniTournament $source, MiniTournament $target, int $userId): void
    {
        $source->loadMissing(['miniTournamentStaffs', 'participants']);

        // Copy staff roles from source occurrence.
        foreach ($source->miniTournamentStaffs as $staff) {
            MiniTournamentStaff::firstOrCreate([
                'mini_tournament_id' => $target->id,
                'user_id' => $staff->user_id,
                'role' => $staff->role,
            ]);
        }

        // If source has no organizer staff, fallback attach creator as organizer.
        $hasOrganizer = $target->miniTournamentStaffs()
            ->where('role', MiniTournamentStaff::ROLE_ORGANIZER)
            ->exists();

        if (!$hasOrganizer && $userId > 0) {
            try {
                MiniTournamentStaff::firstOrCreate([
                    'mini_tournament_id' => $target->id,
                    'user_id' => $userId,
                    'role' => MiniTournamentStaff::ROLE_ORGANIZER,
                ]);
            } catch (QueryException $e) {
                if (!str_contains($e->getMessage(), 'Duplicate entry')) {
                    throw $e;
                }
            }
        }

        // Chỉ tạo participant + payment cho creator khi creator_join = true
        if ($target->creator_join) {
            $creatorParticipant = MiniParticipant::firstOrCreate(
                [
                    'mini_tournament_id' => $target->id,
                    'user_id' => $userId,
                ],
                [
                    'is_confirmed' => true,
                    'is_invited' => false,
                    'payment_status' => PaymentStatusEnum::CONFIRMED,
                ]
            );

            $this->attachUserToMiniTournamentClubFund($target, $userId);

            if ($target->has_fee && !$target->auto_split_fee && !$target->use_club_fund) {
                MiniParticipantPayment::firstOrCreate(
                    [
                        'mini_tournament_id' => $target->id,
                        'participant_id' => $creatorParticipant->id,
                    ],
                    [
                        'user_id' => $userId,
                        'amount' => $target->fee_amount ?? 0,
                        'status' => MiniParticipantPayment::STATUS_CONFIRMED,
                        'paid_at' => now(),
                        'confirmed_at' => now(),
                        'confirmed_by' => $userId,
                    ]
                );
            }
        }
    }

    public function cancelRecurrenceSeries(string $seriesIdOrTournamentId, int $userId): int
    {
        $result = $this->cancelRecurrenceSeriesWithDetails($seriesIdOrTournamentId, $userId);

        return $result['deleted_count'];
    }

    /**
     * #25: Huỷ toàn bộ chuỗi lặp lại, trả về cả danh sách buổi không huỷ được và lý do.
     *
     * @return array{deleted_count: int, deleted_ids: array<int>, skipped: array<int, array<string, mixed>>}
     */
    public function cancelRecurrenceSeriesWithDetails(string $seriesIdOrTournamentId, int $userId): array
    {
        $seriesId = Str::isUuid($seriesIdOrTournamentId)
            ? $seriesIdOrTournamentId
            : MiniTournament::where('id', $seriesIdOrTournamentId)->value('recurrence_series_id');

        if (!$seriesId) {
            throw new BusinessException('Chuỗi kèo đấu không tồn tại');
        }

        $tournamentIds = MiniTournament::where('recurrence_series_id', $seriesId)
            ->pluck('id')
            ->toArray();

        $hasPermission = MiniTournamentStaff::where('user_id', $userId)
            ->where('role', MiniTournamentStaff::ROLE_ORGANIZER)
            ->whereIn('mini_tournament_id', $tournamentIds)
            ->exists();

        if (!$hasPermission) {
            throw new BusinessException('Chỉ ban tổ chức mới có quyền hủy chuỗi kèo đấu');
        }

        $now = Carbon::now();

        $allInSeries = MiniTournament::with('staff')
            ->where('recurrence_series_id', $seriesId)
            ->orderBy('start_time', 'asc')
            ->get();

        $deleteIds = [];
        $skipped = [];
        foreach ($allInSeries as $tournament) {
            if ((int) $tournament->status === MiniTournament::STATUS_CLOSED) {
                $skipped[] = [
                    'id' => $tournament->id,
                    'name' => $tournament->name,
                    'start_time' => $tournament->start_time?->toIso8601String(),
                    'reason' => 'Buổi chơi đã kết thúc',
                ];

                continue;
            }
            $hasCompletedMatch = MiniMatch::where('mini_tournament_id', $tournament->id)
                ->where('status', MiniMatch::STATUS_COMPLETED)
                ->exists();
            if ($hasCompletedMatch) {
                $skipped[] = [
                    'id' => $tournament->id,
                    'name' => $tournament->name,
                    'start_time' => $tournament->start_time?->toIso8601String(),
                    'reason' => 'Buổi chơi đã có trận đấu hoàn thành',
                ];

                continue;
            }
            $hasAnyMatch = MiniMatch::where('mini_tournament_id', $tournament->id)->exists();
            if ($tournament->start_time && $tournament->start_time->lte($now) && $hasAnyMatch) {
                $skipped[] = [
                    'id' => $tournament->id,
                    'name' => $tournament->name,
                    'start_time' => $tournament->start_time?->toIso8601String(),
                    'reason' => 'Buổi chơi đã bắt đầu và đã có trận đấu',
                ];

                continue;
            }
            $deleteIds[] = $tournament->id;
        }

        DB::transaction(function () use ($deleteIds, $seriesId, $now) {
            if (!empty($deleteIds)) {
                MiniTournament::whereIn('id', $deleteIds)->delete();
            }

            // Đánh dấu chuỗi đã bị hủy (ngăn không cho tạo kèo mới)
            MiniTournament::where('recurrence_series_id', $seriesId)
                ->update(['recurrence_series_cancelled_at' => $now]);
        });

        // Invalidate club content cache
        if (!empty($deleteIds)) {
            $clubId = MiniTournament::whereIn('id', $deleteIds)->whereNotNull('club_id')->value('club_id');
            if ($clubId) {
                Cache::increment('club_content_version:' . $clubId);
            }
        }

        return [
            'deleted_count' => count($deleteIds),
            'deleted_ids' => $deleteIds,
            'skipped' => $skipped,
        ];
    }

    /**
     * Cập nhật cả chuỗi: cập nhật thông tin cho TẤT CẢ kèo trong chuỗi,
     * giữ nguyên participants, payments, matches đã có.
     */
    public function updateTournamentAsNewSeries(MiniTournament $tournament, array $data, int $userId): MiniTournament
    {
        $seriesId = $tournament->recurrence_series_id;
        if (!$seriesId) {
            throw new BusinessException('Kèo đấu này không thuộc chuỗi lặp lại');
        }

        // #29 L19: Sửa cả chuỗi chỉ áp dụng từ buổi hiện tại trở đi (không làm đổi các buổi đã diễn ra trước đó)
        $pivotTime = $tournament->start_time;
        $allTournaments = MiniTournament::where('recurrence_series_id', $seriesId)
            ->where(function ($q) use ($tournament, $pivotTime) {
                $q->where('id', $tournament->id);
                if ($pivotTime) {
                    $q->orWhere('start_time', '>=', $pivotTime);
                } else {
                    $q->orWhere('start_time', '>=', Carbon::now());
                }
            })
            ->where('status', '!=', MiniTournament::STATUS_CLOSED)
            ->get();

        if ($allTournaments->isEmpty()) {
            throw new BusinessException('Chuỗi kèo đấu không tồn tại');
        }

        // Lấy recurring_schedule mới (nếu có thay đổi)
        $newRecurringSchedule = $data['recurring_schedule'] ?? null;

        return DB::transaction(function () use ($allTournaments, $data, $newRecurringSchedule) {
            $updatedCount = 0;

            // Cập nhật thông tin cho TẤT CẢ kèo trong chuỗi
            foreach ($allTournaments as $t) {
                $updateData = [];

                // Chỉ cập nhật các trường được thay đổi trong data
                $fieldsToUpdate = [
                    'sport_id', 'name', 'description', 'play_mode', 'format',
                    'competition_location_id', 'is_private', 'has_fee', 'auto_split_fee',
                    'fee_amount', 'fee_description', 'payment_account_id', 'max_players',
                    'min_rating', 'max_rating', 'set_number', 'base_points',
                    'points_difference', 'max_points', 'gender', 'auto_approve',
                    'allow_participant_add_friends', 'allow_cancellation',
                    'cancellation_duration', 'apply_rule', 'poster',
                    'use_club_fund', 'match_format',
                ];

                foreach ($fieldsToUpdate as $field) {
                    if (array_key_exists($field, $data)) {
                        $updateData[$field] = $data[$field];
                    }
                }

                // Cập nhật start_time cho cả chuỗi: giữ nguyên ngày của từng occurrence,
                // chỉ thay đổi giờ/phút từ start_time mới (giống logic generateOccurrenceStartTimesForPeriod).
                // Áp dụng cho TẤT CẢ kèo trong chuỗi, kể cả đã diễn ra.
                if (array_key_exists('start_time', $data) && !empty($data['start_time'])) {
                    $newStart = $data['start_time'] instanceof Carbon
                        ? $data['start_time']->copy()
                        : Carbon::parse($data['start_time']);
                    $newTimeString = $newStart->format('H:i:s');

                    if ($t->start_time) {
                        $oldStart = $t->start_time instanceof Carbon
                            ? $t->start_time->copy()
                            : Carbon::parse($t->start_time);
                        // Giữ ngày của occurrence hiện tại, chỉ đổi giờ/phút/giây
                        $shifted = $oldStart->copy()->startOfDay()->setTimeFromTimeString($newTimeString);
                        $updateData['start_time'] = $shifted;

                        // end_time: dịch theo cùng delta để giữ nguyên duration
                        if ($t->end_time) {
                            $oldEnd = $t->end_time instanceof Carbon
                                ? $t->end_time->copy()
                                : Carbon::parse($t->end_time);
                            $deltaInSeconds = $shifted->getTimestamp() - $oldStart->getTimestamp();
                            $updateData['end_time'] = $oldEnd->copy()->addSeconds($deltaInSeconds);
                        }
                    } else {
                        // Không có start_time cũ thì set thẳng
                        $updateData['start_time'] = $newStart;
                    }
                }

                // Sync session fields when match_format changes
                if (array_key_exists('match_format', $data)) {
                    $matchFormat = $data['match_format'];
                    if ($matchFormat === MiniTournament::MATCH_FORMAT_STANDARD || $matchFormat === null) {
                        $updateData['session_status'] = MiniTournament::SESSION_STATUS_ONGOING;
                        $updateData['is_session_started'] = true;
                    } elseif ($matchFormat === MiniTournament::MATCH_FORMAT_PARTNER_ROTATION) {
                        $updateData['session_status'] = MiniTournament::SESSION_STATUS_ONGOING;
                        $updateData['is_session_started'] = true;
                    } elseif (in_array($matchFormat, [
                        MiniTournament::MATCH_FORMAT_MIXED_GENDER,
                        MiniTournament::MATCH_FORMAT_RANK_PAIRING,
                    ], true)) {
                        $updateData['session_status'] = MiniTournament::SESSION_STATUS_PENDING_GROUP;
                        $updateData['is_session_started'] = false;
                    }
                }

                // Cập nhật duration nếu có thay đổi
                if (isset($data['duration'])) {
                    $updateData['duration'] = $data['duration'];
                    // Ưu tiên start_time vừa tính ở bước trên (nếu có),
                    // nếu không thì dùng start_time hiện tại của occurrence
                    $startTime = $updateData['start_time'] ?? $t->start_time;
                    if ($startTime) {
                        $startCarbon = $startTime instanceof Carbon ? $startTime : Carbon::parse($startTime);
                        $updateData['end_time'] = $startCarbon->copy()->addMinutes($data['duration']);
                    }
                }

                // Cập nhật recurring_schedule nếu có thay đổi
                if ($newRecurringSchedule !== null) {
                    $updateData['recurring_schedule'] = $newRecurringSchedule;
                }

                if (!empty($updateData)) {
                    $oldHasFee = (bool) $t->has_fee;
                    $t->update($updateData);

                    // free→paid / paid→free trên từng kèo trong chuỗi → sync payment
                    $newHasFee = array_key_exists('has_fee', $updateData) ? (bool) $updateData['has_fee'] : $oldHasFee;
                    if ($oldHasFee !== $newHasFee) {
                        $t->refresh();
                        $this->syncParticipantsPaymentStatus($t, $newHasFee);
                    }
                    $updatedCount++;
                }
            }

            return $allTournaments->first()->fresh();
        });
    }

    /**
     * Đồng bộ payment_status + payment record khi has_fee/fee thay đổi.
     * Dùng chung cho update thường, update phía CLB và update cả chuỗi.
     */
    public function syncParticipantsPaymentStatus(MiniTournament $miniTournament, bool $isNowPaid): void
    {
        $organizerIds = $miniTournament->staff()->pluck('user_id')->toArray();

        $sponsoredByOrganizerGuestIds = [];
        if (!empty($organizerIds)) {
            $sponsoredByOrganizerGuestIds = MiniParticipant::where('mini_tournament_id', $miniTournament->id)
                ->where('is_guest', true)
                ->whereIn('guarantor_user_id', $organizerIds)
                ->pluck('user_id')
                ->toArray();
        }

        $confirmedParticipants = $miniTournament->participants()
            ->where('is_confirmed', true)
            ->get();

        if ($confirmedParticipants->isEmpty()) {
            return;
        }

        $feePerPerson = 0;
        if ($isNowPaid) {
            $participantCount = $confirmedParticipants->count();
            if ($miniTournament->auto_split_fee) {
                $feePerPerson = $miniTournament->final_fee_per_person !== null
                    ? $miniTournament->final_fee_per_person
                    : round($miniTournament->fee_amount / $participantCount);
            } else {
                $feePerPerson = $miniTournament->fee_amount;
            }
        }

        foreach ($confirmedParticipants as $participant) {
            $isOrganizer = in_array($participant->user_id, $organizerIds);
            $isSponsoredByOrganizer = in_array($participant->user_id, $sponsoredByOrganizerGuestIds);

            if (!$isNowPaid) {
                if ($participant->payment_status !== PaymentStatusEnum::CANCELLED) {
                    $participant->update(['payment_status' => PaymentStatusEnum::CANCELLED]);
                }
                MiniParticipantPayment::where('mini_tournament_id', $miniTournament->id)
                    ->where('participant_id', $participant->id)
                    ->update(['status' => MiniParticipantPayment::STATUS_REJECTED]);
            } elseif ($isOrganizer || $isSponsoredByOrganizer) {
                if ($participant->payment_status !== PaymentStatusEnum::CONFIRMED) {
                    $participant->update(['payment_status' => PaymentStatusEnum::CONFIRMED]);
                }
                $this->upsertParticipantPaymentRecord($miniTournament, $participant, 0, MiniParticipantPayment::STATUS_CONFIRMED);
            } else {
                // Giữ nguyên khoản đã nộp / đã xác nhận khi sửa phí kèo (#18), không reset về PENDING làm mất Đã thu
                $existingPayment = MiniParticipantPayment::where('mini_tournament_id', $miniTournament->id)
                    ->where('participant_id', $participant->id)
                    ->first();

                if ($existingPayment && in_array($existingPayment->status, [
                    MiniParticipantPayment::STATUS_CONFIRMED,
                    MiniParticipantPayment::STATUS_PAID,
                ], true)) {
                    // Giữ nguyên số tiền đã đóng (amount) và trạng thái; phần chênh lệch (thiếu/thừa)
                    // được tính động dựa trên fee_per_person mới so với amount đã nộp.
                    if ($existingPayment->status === MiniParticipantPayment::STATUS_CONFIRMED
                        && $participant->payment_status !== PaymentStatusEnum::CONFIRMED) {
                        $participant->update(['payment_status' => PaymentStatusEnum::CONFIRMED]);
                    }

                    continue;
                }

                if ($participant->payment_status !== PaymentStatusEnum::PENDING) {
                    $participant->update(['payment_status' => PaymentStatusEnum::PENDING]);
                }
                $this->upsertParticipantPaymentRecord($miniTournament, $participant, $feePerPerson, MiniParticipantPayment::STATUS_PENDING);
            }
        }
    }

    private function upsertParticipantPaymentRecord(
        MiniTournament $tournament,
        MiniParticipant $participant,
        float $amount,
        string $status
    ): void {
        $existing = MiniParticipantPayment::where('mini_tournament_id', $tournament->id)
            ->where('participant_id', $participant->id)
            ->first();

        if ($existing) {
            $existing->update(['amount' => $amount, 'status' => $status]);
        } else {
            MiniParticipantPayment::create([
                'mini_tournament_id' => $tournament->id,
                'participant_id' => $participant->id,
                'user_id' => $participant->user_id,
                'amount' => $amount,
                'status' => $status,
            ]);
        }
    }

    /**
     * Gắn user vào ClubFundCollection của mini-tournament nếu tournament thuộc quỹ chung CLB.
     * Chỉ thêm vào pivot assignedMembers (danh sách ai phải đóng).
     * KHÔNG tạo ClubFundContribution ở đây.
     * User nộp biên lai → tạo ClubFundContribution PENDING → Organizer confirm → wallet tx IN.
     */
    public function attachUserToMiniTournamentClubFund(MiniTournament $tournament, int $userId): void
    {
        if (!$tournament->club_fund_collection_id) {
            return;
        }

        $collection = $tournament->fundCollection;
        if (!$collection || !$collection->isActive()) {
            return;
        }

        $feeAmount = $tournament->fee_amount ?? 0;

        // Chỉ thêm vào pivot assignedMembers (danh sách ai phải đóng)
        // KHÔNG tạo ClubFundContribution ở đây
        // User nộp biên lai → tạo ClubFundContribution PENDING → Organizer confirm → wallet tx IN
        $collection->assignedMembers()->syncWithoutDetaching([
            $userId => ['amount_due' => $feeAmount],
        ]);
    }

    /**
     * Nếu kèo thuộc CLB và user là Admin / Manager / Secretary đang active trong CLB đó,
     * tự động thêm user vào mini_tournament_staff với vai trò BTC (ROLE_STAFF) nếu chưa có role.
     */
    public function syncClubStaffRoleForParticipant(MiniTournament $tournament, int $userId): void
    {
        if (!$tournament->club_id || $userId <= 0) {
            return;
        }

        $club = Club::find($tournament->club_id);
        if (!$club) {
            return;
        }

        $isClubManager = $club->activeMembers()
            ->where('user_id', $userId)
            ->whereIn('role', [
                ClubMemberRole::Admin,
                ClubMemberRole::Manager,
                ClubMemberRole::Secretary,
            ])
            ->exists();

        if (!$isClubManager) {
            return;
        }

        MiniTournamentStaff::firstOrCreate(
            [
                'mini_tournament_id' => $tournament->id,
                'user_id' => $userId,
            ],
            [
                'role' => MiniTournamentStaff::ROLE_STAFF,
            ]
        );
    }

    /**
     * Sync guest vào ClubFundContribution khi guest được thêm vào kèo CLB sau khi kèo đã tạo.
     *
     * Logic:
     * - Guest được organizer bảo lãnh → exempt (Confirmed + wallet tx)
     * - Guest được member bảo lãnh → PENDING (chờ nộp biên lai)
     * - Guest không ai bảo lãnh → PENDING
     */
    public function syncGuestToClubFund(
        MiniParticipant $participant,
        int $creatorId
    ): void {
        $tournament = $participant->miniTournament;

        if (!$participant->is_guest || !$tournament->club_fund_collection_id) {
            return;
        }

        $collection = $tournament->fundCollection;
        if (!$collection || !$collection->isActive()) {
            return;
        }

        // Kiểm tra đã có contribution chưa
        $existing = ClubFundContribution::where('club_fund_collection_id', $collection->id)
            ->where('user_id', $participant->user_id)
            ->first();
        if ($existing) {
            return;
        }

        $feeAmount = (float) ($tournament->fee_amount ?? 0);
        $isOrganizerGuarantor = $tournament->hasOrganizer($participant->guarantor_user_id);

        // Thêm vào assignedMembers trước
        $collection->assignedMembers()->syncWithoutDetaching([
            $participant->user_id => ['amount_due' => $isOrganizerGuarantor ? 0 : $feeAmount],
        ]);

        // Guest được organizer bảo lãnh → exempt (Confirmed + wallet tx)
        if ($isOrganizerGuarantor) {
            $this->fundContributionService->markOrganizerExempt(
                $collection,
                $participant->user_id,
                $creatorId,
                $feeAmount
            );

            return;
        }

        // Guest được member bảo lãnh hoặc không ai bảo lãnh → PENDING (chờ nộp biên lai)
        ClubFundContribution::create([
            'club_fund_collection_id' => $collection->id,
            'user_id' => $participant->user_id,
            'amount' => $feeAmount,
            'receipt_url' => null,
            'note' => 'Guest ' . ($participant->guest_name ?? '') . ' - chờ nộp biên lai',
            'status' => ClubFundContributionStatus::Pending,
        ]);
    }

    /**
     * Hủy toàn bộ chuỗi lặp lại của kèo thuộc CLB.
     * Chỉ admin/manager/secretary mới có quyền.
     */
    public function cancelRecurrenceSeriesForClub(Club $club, string $tournamentId, int $userId): int
    {
        $member = $club->activeMembers()->where('user_id', $userId)->first();
        if (!$member || !in_array($member->role, [ClubMemberRole::Admin, ClubMemberRole::Manager, ClubMemberRole::Secretary], true)) {
            throw new BusinessException('Chỉ admin/manager/secretary mới có quyền hủy chuỗi kèo đấu');
        }

        $tournament = MiniTournament::find($tournamentId);
        if (!$tournament) {
            throw new BusinessException('Kèo đấu không tồn tại');
        }

        $isTransfer = $tournament->club_id && (int) $tournament->club_id !== $club->id;
        if ($isTransfer) {
            $currentClub = Club::find($tournament->club_id);
            if ($currentClub) {
                $currentMember = $currentClub->activeMembers()->where('user_id', $userId)->first();
                if (!$currentMember || !in_array($currentMember->role, [ClubMemberRole::Admin, ClubMemberRole::Manager, ClubMemberRole::Secretary], true)) {
                    throw new BusinessException('Bạn cần có quyền admin ở cả CLB hiện tại và CLB mới để hủy chuỗi kèo đấu');
                }
            }
        }

        $seriesId = $tournament->recurrence_series_id;
        if (!$seriesId) {
            throw new BusinessException('Kèo đấu không thuộc chuỗi lặp lại');
        }

        $now = Carbon::now();

        $candidates = MiniTournament::with('staff')
            ->where('recurrence_series_id', $seriesId)
            ->where('status', '!=', MiniTournament::STATUS_CLOSED)
            ->where('start_time', '>', $now)
            ->get();

        $deleteIds = [];
        foreach ($candidates as $t) {
            // Admin/organizer được huỷ kèo bất cứ lúc nào (không bị giới hạn bởi allow_cancellation).
            // allow_cancellation chỉ áp dụng cho member tự huỷ tham gia.
            $hasCompletedMatch = MiniMatch::where('mini_tournament_id', $t->id)
                ->where('status', MiniMatch::STATUS_COMPLETED)
                ->exists();
            if ($hasCompletedMatch) {
                continue;
            }
            $deleteIds[] = $t->id;
        }

        DB::transaction(function () use ($deleteIds, $seriesId, $now) {
            if (!empty($deleteIds)) {
                MiniTournament::whereIn('id', $deleteIds)->delete();
            }

            MiniTournament::where('recurrence_series_id', $seriesId)
                ->update(['recurrence_series_cancelled_at' => $now]);
        });

        // Invalidate club content cache
        if (!empty($deleteIds)) {
            Cache::increment('club_content_version:' . $club->id);
        }

        return count($deleteIds);
    }

    /**
     * Load played_matches for a collection of participants.
     * Counts completed matches based on team membership.
     */
    public function loadPlayedMatchesForParticipants(
        Collection $participants,
        int $miniTournamentId
    ): void {
        if ($participants->isEmpty()) {
            return;
        }

        // Get all user IDs from participants
        $userIds = $participants->pluck('user_id')->filter()->unique()->values();
        if ($userIds->isEmpty()) {
            return;
        }

        // Get all team IDs that belong to these users in this tournament
        $teamMembers = DB::table('mini_team_members as mtm')
            ->join('mini_teams as mt', 'mt.id', '=', 'mtm.mini_team_id')
            ->where('mt.mini_tournament_id', $miniTournamentId)
            ->whereIn('mtm.user_id', $userIds)
            ->get(['mtm.user_id', 'mtm.mini_team_id']);

        // Build lookup: user_id => [team_ids]
        $userTeams = [];
        $teamUsers = [];
        foreach ($teamMembers as $tm) {
            $userTeams[$tm->user_id][] = $tm->mini_team_id;
            $teamUsers[$tm->mini_team_id][] = $tm->user_id;
        }

        if (empty($teamUsers)) {
            return;
        }

        $teamIds = array_keys($teamUsers);

        // Get all completed matches for these teams in this tournament
        $matches = DB::table('mini_matches')
            ->where('mini_tournament_id', $miniTournamentId)
            ->where('status', MiniMatch::STATUS_COMPLETED)
            ->where(function ($query) use ($teamIds) {
                $query->whereIn('team1_id', $teamIds)
                    ->orWhereIn('team2_id', $teamIds);
            })
            ->get(['id', 'team1_id', 'team2_id']);

        // Count matches per user
        $playedMatchesByUserId = [];
        foreach ($teamMembers as $tm) {
            $playedMatchesByUserId[$tm->user_id] = 0;
        }

        foreach ($matches as $match) {
            // Both team1 and team2 count as played matches
            if (isset($teamUsers[$match->team1_id])) {
                foreach ($teamUsers[$match->team1_id] as $userId) {
                    $playedMatchesByUserId[$userId]++;
                }
            }
            if (isset($teamUsers[$match->team2_id])) {
                foreach ($teamUsers[$match->team2_id] as $userId) {
                    $playedMatchesByUserId[$userId]++;
                }
            }
        }

        // Assign played_matches to each participant
        foreach ($participants as $participant) {
            $userId = $participant->user_id;
            $participant->played_matches = (int) ($playedMatchesByUserId[$userId] ?? 0);
        }
    }

    /**
     * Generate partner_rotation matches for a MiniTournament if eligible (4-8 confirmed players, double format).
     * Always keeps is_session_started = true and session_status = ongoing regardless of participant count.
     */
    public function generatePartnerRotationMatches(MiniTournament $miniTournament): void
    {
        if ($miniTournament->matches()->exists()) {
            return;
        }

        $confirmedParticipants = $miniTournament->participants()
            ->with('user:id,full_name,avatar_url')
            ->where('is_confirmed', true)
            ->where('is_absent', false)
            ->get();

        $participantIds = $confirmedParticipants->pluck('id')->toArray();
        $count = count($participantIds);

        if ($confirmedParticipants->isEmpty() || $count < 4 || $count > 8) {
            $miniTournament->update([
                'session_status' => MiniTournament::SESSION_STATUS_ONGOING,
                'is_session_started' => true,
            ]);

            return;
        }

        $isDouble = $miniTournament->format === 'double';
        $matchType = $isDouble
            ? RoundRobinSchedulerService::MATCH_TYPE_DOUBLE
            : RoundRobinSchedulerService::MATCH_TYPE_SINGLE;

        $scheduler = new RoundRobinSchedulerService;
        try {
            $schedule = $scheduler->generatePartnerRotationSchedule($participantIds, $matchType);
        } catch (InvalidArgumentException $e) {
            $miniTournament->update([
                'session_status' => MiniTournament::SESSION_STATUS_ONGOING,
                'is_session_started' => true,
            ]);

            return;
        }

        $participantUserMap = [];
        foreach ($confirmedParticipants as $p) {
            $participantUserMap[$p->id] = $p->user_id;
        }

        $miniTeamCache = [];
        $getOrCreateTeam = function (string $key, array $playerIds) use ($miniTournament, $participantUserMap, &$miniTeamCache): int {
            if (!isset($miniTeamCache[$key])) {
                $userIds = array_map(fn ($pid) => $participantUserMap[$pid] ?? $pid, $playerIds);
                $team = MiniTeam::create([
                    'name' => MiniTeamNameBuilder::buildFromUserIds($userIds, $miniTournament->id),
                    'mini_tournament_id' => $miniTournament->id,
                ]);
                foreach ($playerIds as $pid) {
                    MiniTeamMember::create([
                        'mini_team_id' => $team->id,
                        'user_id' => $participantUserMap[$pid] ?? $pid,
                        'is_guest' => false,
                    ]);
                }
                $miniTeamCache[$key] = $team->id;
            }

            return $miniTeamCache[$key];
        };

        $matchesToInsert = [];
        foreach ($schedule['rounds'] as $round) {
            foreach ($round['matches'] as $match) {
                $isBye = !empty($match['is_bye']);
                $row = [
                    'mini_tournament_id' => $miniTournament->id,
                    'round_number' => $round['round_number'],
                    'is_bye' => $isBye,
                    'status' => ($round['round_number'] === 1 && !$isBye)
                        ? MiniMatch::STATUS_GOING_ON
                        : MiniMatch::STATUS_PENDING,
                    'team1_id' => null,
                    'team2_id' => null,
                    'participant1_id' => null,
                    'participant2_id' => null,
                    'participant_win_id' => null,
                    'team_win_id' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                if ($isDouble && !empty($match['team1_players'])) {
                    $team1Key = implode('-', $match['team1_players']);
                    $row['team1_id'] = $getOrCreateTeam($team1Key, $match['team1_players']);

                    if ($isBye) {
                        $row['status'] = MiniMatch::STATUS_COMPLETED;
                    } elseif (!empty($match['team2_players'])) {
                        $team2Key = implode('-', $match['team2_players']);
                        $row['team2_id'] = $getOrCreateTeam($team2Key, $match['team2_players']);
                    }
                }

                $matchesToInsert[] = $row;
            }
        }

        DB::transaction(function () use ($miniTournament, $matchesToInsert) {
            MiniMatch::insert($matchesToInsert);
            $miniTournament->update([
                'session_status' => MiniTournament::SESSION_STATUS_ONGOING,
                'session_started_at' => $miniTournament->session_started_at ?? now(),
                'is_session_started' => true,
            ]);
        });

        // Increment total_matches for bye matches (insert bypasses observer).
        $byeMatches = collect($matchesToInsert)->where('status', MiniMatch::STATUS_COMPLETED);
        if ($byeMatches->isNotEmpty()) {
            $sportId = $miniTournament->sport_id;
            $matchCounter = app(UserSportMatchCounter::class);
            $insertedMatches = MiniMatch::where('mini_tournament_id', $miniTournament->id)
                ->where('status', MiniMatch::STATUS_COMPLETED)
                ->whereIn('round_number', $byeMatches->pluck('round_number')->unique()->values())
                ->whereIn('team1_id', $byeMatches->pluck('team1_id')->filter()->unique()->values())
                ->get();
            foreach ($insertedMatches as $byeMatch) {
                if ($byeMatch->team1_id) {
                    $matchCounter->incrementForMiniTeam($byeMatch->team1_id, $sportId);
                }
                if ($byeMatch->team2_id) {
                    $matchCounter->incrementForMiniTeam($byeMatch->team2_id, $sportId);
                }
            }
        }
    }
}
