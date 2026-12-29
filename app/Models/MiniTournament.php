<?php

namespace App\Models;

use App\Enums\ClubMembershipStatus;
use App\Models\Club\Club;
use App\Models\Club\ClubFundCollection;
use App\Models\Club\ClubMember;
use Carbon\CarbonInterface;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MiniTournament extends Model
{
    use HasFactory, Notifiable, SoftDeletes;

    protected $fillable = [
        'poster',
        'created_by',
        'sport_id',
        'club_id',
        'name',
        'description',
        'play_mode',
        'format',
        'start_time',
        'end_time',
        'duration',
        'competition_location_id',
        'is_private',
        'has_fee',
        'auto_split_fee',
        'fee_amount',
        'final_fee_per_person',
        'auto_payment_created',
        'fee_description',
        'qr_code_url',
        'payment_account_id',
        'max_players',
        'min_rating',
        'max_rating',
        'set_number',
        'base_points',
        'points_difference',
        'max_points',
        'gender',
        'auto_approve',
        'allow_participant_add_friends',
        'allow_cancellation',
        'cancellation_duration',
        'apply_rule',
        'recurring_schedule',
        'recurrence_series_id',
        'recurrence_series_cancelled_at',
        'status',
        'use_club_fund',
        'creator_join',
        'club_fund_collection_id',
        'included_in_club_fund',
        'zalo_link',
        'main_phone',
        'sub_phone',
        'match_format',
        'session_status',
        'scheduled_court_count',
        'is_session_started',
        'is_invited_around',
        'lifecycle_status',
        'started_at_actual',
        'closed_at_actual',
        'close_reminder_sent_at',
        'invite_auto_join',
        'scoring_mode',
        'treasurer_user_id',
        'coordinator_user_id',
        'branding',
        'series_occurrence_index',
        'is_series_customized',
        'public_slug',
    ];

    protected $casts = [
        'start_time' => 'datetime',
        'end_time' => 'datetime',
        'started_at_actual' => 'datetime',
        'closed_at_actual' => 'datetime',
        'close_reminder_sent_at' => 'datetime',
        'auto_approve' => 'boolean',
        'invite_auto_join' => 'boolean',
        'is_series_customized' => 'boolean',
        'branding' => 'array',
        'use_club_fund' => 'bool',
        'creator_join' => 'bool',
        'included_in_club_fund' => 'bool',
        'fee_amount' => 'integer',
        'enable_dupr' => 'bool',
        'scheduled_court_count' => 'integer',
        'series_occurrence_index' => 'integer',
        'is_session_started' => 'boolean',
        'is_invited_around' => 'boolean',
    ];

    public const LIFECYCLE_DRAFT = 'draft';

    public const LIFECYCLE_PUBLISHED = 'published';

    public const LIFECYCLE_PLAYING = 'playing';

    public const LIFECYCLE_CLOSED = 'closed';

    public const LIFECYCLE_CANCELLED = 'cancelled';

    public const SCORING_MODE_OWNER_ONLY = 'owner_only';

    public const SCORING_MODE_SINGLE_USER = 'single_user';

    public const SCORING_MODE_CLUB_MEMBERS = 'club_members';

    public function refunds()
    {
        return $this->hasMany(MiniTournamentRefund::class);
    }

    public function auditLogs()
    {
        return $this->hasMany(MiniTournamentAuditLog::class)->orderByDesc('created_at');
    }

    public function duties()
    {
        return $this->hasMany(MiniTournamentDuty::class);
    }

    public function treasurer()
    {
        return $this->belongsTo(User::class, 'treasurer_user_id');
    }

    public function coordinator()
    {
        return $this->belongsTo(User::class, 'coordinator_user_id');
    }

    /**
     * Số lượng việc đang chờ xử lý cho badge tab & thẻ kèo ở Home:
     * xin vào, ảnh chuyển khoản chờ duyệt, khoản cần hoàn, trận chờ xác nhận.
     */
    public function getPendingCountsAttribute(): array
    {
        $joinRequests = $this->relationLoaded('participants')
            ? $this->participants->filter(
                fn ($p) => !$p->is_confirmed
                    && !$p->is_invited
                    && $p->declined_at === null
                    && ($p->slot_status === null || $p->slot_status === MiniParticipant::SLOT_PENDING)
            )->count()
            : $this->participants()
                ->where('is_confirmed', false)
                ->where('is_invited', false)
                ->whereNull('declined_at')
                ->where(function ($q) {
                    $q->whereNull('slot_status')
                        ->orWhere('slot_status', MiniParticipant::SLOT_PENDING);
                })
                ->count();

        $pendingTransfers = $this->payments()
            ->where('status', MiniParticipantPayment::STATUS_PAID)
            ->count();

        $pendingRefunds = $this->refunds()
            ->where('status', MiniTournamentRefund::STATUS_PENDING)
            ->count();

        $waitingConfirmMatches = $this->relationLoaded('matches')
            ? $this->matches->where('status', MiniMatch::STATUS_WAITING_CONFIRM)->count()
            : $this->matches()->where('status', MiniMatch::STATUS_WAITING_CONFIRM)->count();

        return [
            'join_requests' => $joinRequests,
            'pending_transfers' => $pendingTransfers,
            'pending_refunds' => $pendingRefunds,
            'waiting_confirm_matches' => $waitingConfirmMatches,
            'total' => $joinRequests + $pendingTransfers + $pendingRefunds + $waitingConfirmMatches,
        ];
    }

    const PER_PAGE = 15;

    // Play Mode: 1=casual, 2=competition, 3=practice
    const PLAY_MODE_CASUAL = 1;

    const PLAY_MODE_COMPETITION = 2;

    const PLAY_MODE_PRACTICE = 3;

    const PLAY_MODE = [
        self::PLAY_MODE_CASUAL,
        self::PLAY_MODE_COMPETITION,
        self::PLAY_MODE_PRACTICE,
    ];

    // Format: 1=single, 2=double, 3=mens_doubles, 4=womens_doubles, 5=mixed
    const FORMAT_SINGLE = 1;

    const FORMAT_DOUBLE = 2;

    const FORMAT_MENS_DOUBLES = 3;

    const FORMAT_WOMENS_DOUBLES = 4;

    const FORMAT_MIXED = 5;

    const FORMAT = [
        self::FORMAT_SINGLE,
        self::FORMAT_DOUBLE,
    ];

    const MALE = 1;

    const FEMALE = 2;

    const MIXED = 3;

    const GENDER = [
        self::MALE,
        self::FEMALE,
        self::MIXED,
    ];

    const STATUS_DRAFT = 1;

    const STATUS_OPEN = 2;

    const STATUS_CLOSED = 3;

    const STATUS_CANCELLED = 4;

    const STATUS = [
        self::STATUS_DRAFT,
        self::STATUS_OPEN,
        self::STATUS_CLOSED,
        self::STATUS_CANCELLED,
    ];

    // Age group constants
    const ALL_AGES = 1;

    const YOUTH = 2; // dưới 18

    const ADULT = 3; // 18-55

    const SENIOR = 4; // trên 55

    const AGE_GROUPS = [
        self::ALL_AGES,
        self::YOUTH,
        self::ADULT,
        self::SENIOR,
    ];

    // Fee settings constants
    const HAS_FEE_FALSE = false;

    const HAS_FEE_TRUE = true;

    const AUTO_SPLIT_FALSE = false;

    const AUTO_SPLIT_TRUE = true;

    // Match Format constants (Round Robin session)
    const MATCH_FORMAT_STANDARD = 'standard';

    const MATCH_FORMAT_PARTNER_ROTATION = 'partner_rotation';

    const MATCH_FORMAT_MIXED_GENDER = 'mixed_gender';

    const MATCH_FORMAT_RANK_PAIRING = 'rank_pairing';

    // Session Status constants
    const SESSION_STATUS_PENDING_GROUP = 'pending_group';

    const SESSION_STATUS_READY = 'ready';

    const SESSION_STATUS_ONGOING = 'ongoing';

    const SESSION_STATUS_FINISHED = 'finished';

    // Gender constants
    public function getGenderTextAttribute(): string
    {
        return match ($this->attributes['gender'] ?? $this->gender) {
            self::MALE => 'Nam',
            self::FEMALE => 'Nữ',
            self::MIXED => 'Nam nữ',
            default => 'Không xác định',
        };
    }

    public function getPlayModeAttribute($value)
    {
        $map = [
            self::PLAY_MODE_CASUAL => 'casual',
            self::PLAY_MODE_COMPETITION => 'competition',
            self::PLAY_MODE_PRACTICE => 'practice',
        ];

        return $map[$value] ?? $value;
    }

    public function getFormatAttribute($value)
    {
        $map = [
            self::FORMAT_SINGLE => 'single',
            self::FORMAT_DOUBLE => 'double',
            self::FORMAT_MENS_DOUBLES => 'mens_doubles',
            self::FORMAT_WOMENS_DOUBLES => 'womens_doubles',
            self::FORMAT_MIXED => 'mixed',
        ];

        return $map[$value] ?? $value;
    }

    public function isSingleFormat(): bool
    {
        return (int) $this->getRawOriginal('format') === self::FORMAT_SINGLE || $this->format === 'single';
    }

    public function getPlayModeTextAttribute(): string
    {
        return match ($this->play_mode) {
            self::PLAY_MODE_CASUAL => 'Vui vẻ',
            self::PLAY_MODE_COMPETITION => 'Thi đấu',
            self::PLAY_MODE_PRACTICE => 'Luyện tập',
            default => 'Chưa xác định',
        };
    }

    public function getFormatTextAttribute(): string
    {
        return match ($this->format) {
            self::FORMAT_SINGLE => 'Đánh đơn',
            self::FORMAT_DOUBLE => 'Đánh đôi',
            self::FORMAT_MENS_DOUBLES => 'Đánh đôi nam',
            self::FORMAT_WOMENS_DOUBLES => 'Đánh đôi nữ',
            self::FORMAT_MIXED => 'Đánh đôi nam nữ',
            default => 'Chưa xác định',
        };
    }

    public function getHasFeeTextAttribute(): string
    {
        return $this->has_fee ? 'Có phí' : 'Miễn phí';
    }

    public function getAutoSplitFeeTextAttribute(): string
    {
        return $this->auto_split_fee ? 'Chia tiền tự động' : 'Tiền cố định/người';
    }

    public function getIsDuprAttribute(): bool
    {
        return (bool) ($this->attributes['enable_dupr'] ?? false);
    }

    /**
     * Hạn chót được phép hủy kèo (theo cấu hình allow_cancellation + cancellation_duration).
     * - Nếu không cho hủy kèo: trả về null (dùng isCancellationClosed() để kiểm tra).
     * - Nếu có cho hủy và có start_time:
     *   - Nếu có cancellation_duration (phút): deadline = start_time - cancellation_duration.
     *   - Nếu không có cancellation_duration: cho phép hủy tới đúng thời điểm start_time.
     */
    public function getCancellationDeadlineAttribute(): ?Carbon
    {
        if (!$this->allow_cancellation || !$this->start_time) {
            return null;
        }

        $startTime = $this->start_time instanceof Carbon
            ? $this->start_time
            : Carbon::parse($this->start_time);

        if ($this->cancellation_duration === null) {
            return $startTime;
        }

        return $startTime->copy()->subMinutes($this->cancellation_duration);
    }

    /**
     * Kiểm tra hiện tại đã hết hạn hủy kèo chưa.
     * - Nếu không cho hủy kèo: luôn coi như đã hết hạn (để API chặn huỷ).
     * - Nếu có deadline: hết hạn khi now > deadline.
     */
    public function isCancellationClosed(?CarbonInterface $now = null): bool
    {
        $now = $now ?? Carbon::now();

        // Nếu cấu hình không cho hủy thì coi như luôn đóng
        if (!$this->allow_cancellation) {
            return true;
        }

        $deadline = $this->cancellation_deadline;

        // Nếu không có deadline cụ thể (thiếu start_time), coi như không đóng
        if ($deadline === null) {
            return false;
        }

        return $now->gt($deadline);
    }

    /**
     * Tính phí mỗi người dựa trên cài đặt
     * Nếu auto_split_fee = true: fee_amount / số người tham gia thực tế
     * Nếu auto_split_fee = false: fee_amount (tiền cố định mỗi người)
     * Nếu kèo đã kết thúc: dùng final_fee_per_person (đã lock)
     */
    public function getFeePerPersonAttribute()
    {
        if (!$this->has_fee) {
            return 0;
        }

        // Nếu kèo đã kết thúc và có final_fee_per_person, dùng giá trị đó
        if ($this->final_fee_per_person !== null) {
            return $this->final_fee_per_person;
        }

        if ($this->auto_split_fee) {
            $participantCount = $this->participants()->count();
            if ($participantCount > 0) {
                return round($this->fee_amount / $participantCount);
            }

            return null;
        }

        return $this->fee_amount;
    }

    /**
     * Tính tổng tiền thu được (dự kiến)
     */
    public function getTotalFeeExpectedAttribute()
    {
        if (!$this->has_fee) {
            return 0;
        }

        $participantCount = $this->participants()->count();
        if ($participantCount > 0) {
            return $this->fee_per_person * $participantCount;
        }

        return 0;
    }

    public function getStatusTextAttribute(): string
    {
        return match ($this->status) {
            self::STATUS_DRAFT => 'Nháp',
            self::STATUS_OPEN => 'Mở',
            self::STATUS_CLOSED => 'Đóng',
            self::STATUS_CANCELLED => 'Hủy',
            default => 'Chưa xác định',
        };
    }

    public function getIsCompletedAttribute(): bool
    {
        if ($this->status === self::STATUS_CLOSED) {
            return true;
        }

        $matches = $this->relationLoaded('matches') ? $this->matches : $this->matches()->get();
        if ($matches->isEmpty()) {
            return false;
        }

        $maxRound = $matches->max('round');

        if ($this->format === self::FORMAT_SINGLE) {
            $finalMatch = $matches
                ->where('round', $maxRound)
                ->where('participant_win_id', '!=', null)
                ->first();

            return $finalMatch !== null;
        }

        return $matches->every(fn ($m) => $m->status === 'completed');
    }

    public function participants()
    {
        return $this->hasMany(MiniParticipant::class);
    }

    public function isJoinedBy(?int $userId): bool
    {
        if (!$userId) {
            return false;
        }

        return $this->participants()->where('user_id', $userId)->where('is_confirmed', 1)->exists();
    }

    public function isRegisteredBy(?int $userId): bool
    {
        if (!$userId) {
            return false;
        }

        return $this->participants()->where('user_id', $userId)->exists();
    }

    public function isPrivateAccessible(?int $userId): bool
    {
        if (!$userId || !$this->is_private || !$this->club_id) {
            return false;
        }

        return ClubMember::where('club_id', $this->club_id)
            ->where('user_id', $userId)
            ->where('membership_status', 'joined')
            ->exists();
    }

    public function sport()
    {
        return $this->belongsTo(Sport::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function club()
    {
        return $this->belongsTo(Club::class);
    }

    public function competitionLocation()
    {
        return $this->belongsTo(CompetitionLocation::class);
    }

    public function miniTournamentStaffs()
    {
        return $this->hasMany(MiniTournamentStaff::class, 'mini_tournament_id');
    }

    public function staff()
    {
        return $this->belongsToMany(User::class, 'mini_tournament_staff')
            ->withPivot('id', 'role', 'mini_tournament_id')
            ->withTimestamps();
    }

    public function matches()
    {
        return $this->hasMany(MiniMatch::class);
    }

    /**
     * Kèo đã đá xong TẤT CẢ trận hay chưa.
     *
     * `status = CLOSED` chỉ là "đóng" — auto-close theo `end_time` có thể đóng
     * kèo còn trận chưa đá, lúc đó bảng xếp hạng chưa chính nên không được
     * ghi star.
     *
     * - Bỏ qua trận bye (`is_bye`).
     * - Trận chưa có `team_win_id`/`participant_win_id` => chưa hoàn tất.
     * - Phải có ÍT NHẤT 1 trận thật: kèo chưa đánh trận nào thì bảng xếp
     *   hạng chỉ là ngẫu nhiên → không được ghi star.
     */
    public function hasAllMatchesCompleted(): bool
    {
        $counts = $this->matchCompletionCounts();

        return $counts['real'] > 0 && $counts['pending'] === 0;
    }

    /**
     * Bản đếm 1 query cho `hasAllMatchesCompleted()` — dùng khi cần gọi cho
     * nhiều kèo trong 1 request (tránh N+1).
     *
     * @return array{real: int, pending: int}
     */
    public function matchCompletionCounts(): array
    {
        // selectSub từ scopeWithFullRelations → có sẵn 2 attribute này.
        if ($this->getAttribute('real_match_count') !== null) {
            return [
                'real' => (int) $this->getAttribute('real_match_count'),
                'pending' => (int) $this->getAttribute('pending_match_count'),
            ];
        }

        $counts = $this->matches()
            ->where('is_bye', false)
            ->selectRaw('count(*) as real_count')
            ->selectRaw('sum(case when team_win_id is null and participant_win_id is null then 1 else 0 end) as pending_count')
            ->first();

        return [
            'real' => (int) ($counts->real_count ?? 0),
            'pending' => (int) ($counts->pending_count ?? 0),
        ];
    }

    /**
     * Scope: chỉ lấy kèo đã đá xong tất cả trận.
     * Phải khớp với `hasAllMatchesCompleted()`: kèo 0 trận thật không tính.
     */
    public function scopeAllMatchesCompleted(Builder $query)
    {
        return $query->whereHas('matches', fn ($q) => $q->where('is_bye', false))
            ->whereDoesntHave(
                'matches',
                fn ($q) => $q->where('is_bye', false)
                    ->whereNull('team_win_id')
                    ->whereNull('participant_win_id')
            );
    }

    public function payments()
    {
        return $this->hasMany(MiniParticipantPayment::class);
    }

    /**
     * Get recurring schedule for this tournament
     */
    public function recurringSchedule()
    {
        return $this->hasOne(MiniRecurringSchedule::class);
    }

    public function getRecurringScheduleAttribute($value)
    {
        if (!$value) {
            return null;
        }

        $data = is_array($value) ? $value : json_decode($value, true);
        if (!$data || !isset($data['period'])) {
            return null;
        }

        $result = [
            'period' => $data['period'],
            'week_days' => null,
            'recurring_date' => null,
        ];

        if ($data['period'] === 'weekly') {
            $result['week_days'] = $data['week_days'] ?? null;
        } elseif (isset($data['recurring_date'])) {
            $result['recurring_date'] = is_string($data['recurring_date'])
                ? $data['recurring_date']
                : (string) $data['recurring_date'];
        }

        return $result;
    }

    public function setRecurringScheduleAttribute($value)
    {
        if (!$value) {
            $this->attributes['recurring_schedule'] = null;

            return;
        }

        $this->attributes['recurring_schedule'] = json_encode($value);
    }

    public function participantPayments()
    {
        return $this->hasMany(MiniParticipantPayment::class);
    }

    /**
     * Get player pairs for fixed pairing.
     */
    public function playerPairs()
    {
        return $this->hasMany(MiniTournamentPlayerPair::class);
    }

    public function pendingPayments()
    {
        return $this->hasMany(MiniParticipantPayment::class)->where('status', MiniParticipantPayment::STATUS_PENDING);
    }

    public function awaitingConfirmationPayments()
    {
        return $this->hasMany(MiniParticipantPayment::class)->where('status', MiniParticipantPayment::STATUS_PAID);
    }

    public function confirmedPayments()
    {
        return $this->hasMany(MiniParticipantPayment::class)->where('status', MiniParticipantPayment::STATUS_CONFIRMED);
    }

    public function fundCollection()
    {
        return $this->belongsTo(ClubFundCollection::class, 'club_fund_collection_id');
    }

    public function getIncludedInClubFundAttribute(): bool
    {
        return (bool) ($this->attributes['included_in_club_fund'] ?? false);
    }

    public function getPaymentSummaryAttribute(): array
    {
        $participantCount = $this->participants()->count();

        return [
            'total_expected' => $this->has_fee ? ($this->auto_split_fee ?
                ($this->fee_amount * $participantCount) :
                ($this->fee_amount * $participantCount)) : 0,
            'total_collected' => $this->confirmedPayments()->sum('amount'),
            'total_pending' => $this->pendingPayments()->count(),
            'total_awaiting_confirmation' => $this->awaitingConfirmationPayments()->count(),
            'participant_count' => $participantCount,
            'paid_participant_count' => $this->confirmedPayments()->count(),
        ];
    }

    public function scopeWithFullRelations($query)
    {
        return $query->with([
            'sport',
            'competitionLocation',
            // Không eager-load `club.members`: resource chi tiết không trả danh sách
            // thành viên CLB, chỉ cần số lượng → withCount rẻ hơn nhiều.
            'club' => fn ($q) => $q->withCount(['members', 'guestProfiles']),
            'recurringSchedule',
            'participants.user.sports.sport',
            'participants.user.sports.scores',
            'participants.guarantor',
            'participants.invitedBy',
            'miniTournamentStaffs.user',
            'staff',
            'creator',
            'matches',
        ])->withCount([
            // Số payment đã thu (paid/confirmed) — dùng cho EventEditGuardService.
            'participantPayments as paid_payments_count' => fn ($q) => $q
                ->whereIn('status', ['paid', 'confirmed'])
                ->where(function ($sub) {
                    $sub->whereNull('user_id')
                        ->orWhereNotExists(function ($staffSub) {
                            $staffSub->select(DB::raw(1))
                                ->from('mini_tournament_staff')
                                ->whereColumn('mini_tournament_staff.mini_tournament_id', 'mini_participant_payments.mini_tournament_id')
                                ->whereColumn('mini_tournament_staff.user_id', 'mini_participant_payments.user_id')
                                ->where('mini_tournament_staff.role', MiniTournamentStaff::ROLE_ORGANIZER);
                        });
                }),
        ])->selectSub(
            // Số trận đã nhập.
            MiniMatch::query()->selectRaw('count(*)')->whereColumn('mini_matches.mini_tournament_id', 'mini_tournaments.id'),
            'match_count'
        )->selectSub(
            // Số trận thật (không bye) — dùng cho hasAllMatchesCompleted().
            MiniMatch::query()->selectRaw('count(*)')
                ->whereColumn('mini_matches.mini_tournament_id', 'mini_tournaments.id')
                ->where('is_bye', false),
            'real_match_count'
        )->selectSub(
            // Số trận thật chưa có kết quả — dùng cho hasAllMatchesCompleted().
            MiniMatch::query()->selectRaw('count(*)')
                ->whereColumn('mini_matches.mini_tournament_id', 'mini_tournaments.id')
                ->where('is_bye', false)
                ->whereNull('team_win_id')
                ->whereNull('participant_win_id'),
            'pending_match_count'
        );
    }

    /**
     * Lean eager-load scope for search list results.
     * Only loads relations actually used by SearchMatchResource.
     */
    public function scopeSearchRelations($query)
    {
        return $query->with([
            'sport',
            'competitionLocation',
            'club.creator',
            'participants.user',
            'staff',
            'creator',
        ]);
    }

    public function loadFullRelations()
    {
        return $this->load([
            'sport',
            'competitionLocation',
            'club',
            'recurringSchedule',
            'participants.user.sports.sport',
            'participants.user.sports.scores',
            'participants.guarantor',
            'miniTournamentStaffs.user',
            'staff',
            'creator',
            'matches',
        ]);
    }

    public function getAllUsersAttribute(): Collection
    {
        return $this->participants->pluck('user')->filter();
    }

    public function hasOrganizer(int $userId): bool
    {
        // Backward-compat alias của hasAdmin() — ROLE_ORGANIZER == ROLE_ADMIN == 1
        return $this->staff->contains(
            fn ($staff) => (int) $staff->pivot->user_id === $userId
                && (int) $staff->pivot->role === MiniTournamentStaff::ROLE_ADMIN
        );
    }

    public function hasAdmin(int $userId): bool
    {
        return $this->hasOrganizer($userId);
    }

    public function hasBtc(int $userId): bool
    {
        return $this->staff->contains(
            fn ($staff) => (int) $staff->pivot->user_id === $userId
                && (int) $staff->pivot->role === MiniTournamentStaff::ROLE_STAFF
        );
    }

    public function hasReferee(int $userId): bool
    {
        return $this->staff->contains(
            fn ($staff) => (int) $staff->pivot->user_id === $userId
                && (int) $staff->pivot->role === MiniTournamentStaff::ROLE_REFEREE
        );
    }

    /**
     * Backward-compat: trước đây `hasOrganizerOrStaff` thực chất là
     * check organizer HOẶC referee (vì backend cũ chỉ có 2 role).
     *
     * Sau RBAC v2: Admin (organizer) + BTC (staff) + Trọng tài (referee) đều có quyền scoring.
     * Method này giữ cho các chỗ gọi cũ vẫn hoạt động đúng với logic scoring permission.
     */
    public function hasOrganizerOrStaff(int $userId): bool
    {
        return $this->hasAdmin($userId) || $this->hasBtc($userId);
    }

    public function hasScoringPermission(int $userId): bool
    {
        if (User::isAppAdmin($userId)) {
            return true;
        }

        // Organizer + BTC + Trọng tài đều được nhập điểm
        return $this->hasOrganizerOrStaff($userId) || $this->hasReferee($userId);
    }

    /**
     * Kèo draft hoặc private có cùng chế độ giới hạn quyền xem.
     */
    public function isRestrictedVisibility(): bool
    {
        return (int) $this->status === self::STATUS_DRAFT || (bool) $this->is_private;
    }

    /**
     * Kiểm tra user có phải Admin/Quản lý CLB chủ quản của kèo không (nếu kèo thuộc CLB).
     */
    public function isClubAdmin(?int $userId): bool
    {
        if (!$userId || !$this->club_id) {
            return false;
        }

        $club = $this->relationLoaded('club') ? $this->club : $this->club()->first();

        return $club ? $club->canManage($userId) : false;
    }

    /**
     * Phân quyền xem kèo (draft và private áp dụng chung):
     * - Kèo công khai (không draft, không private): ai cũng xem được.
     * - Kèo draft hoặc private: chỉ các đối tượng sau được xem (cả chi tiết kèo lẫn trận đấu):
     *   1. Người tạo kèo (`created_by`) + BTC / Staff / Trọng tài của kèo
     *   2. Người được add / mời vào kèo (`mini_participants`)
     *   3. Admin / Super Admin hệ thống (`User::isAppAdmin`)
     *   4. Admin CLB (`club.canManage`) nếu kèo thuộc CLB
     */
    public function canView(?int $userId): bool
    {
        if (!$this->isRestrictedVisibility()) {
            return true;
        }

        if (!$userId) {
            return false;
        }

        if (User::isAppAdmin($userId)) {
            return true;
        }

        if ((int) $this->created_by === $userId) {
            return true;
        }

        if ($this->hasOrganizerOrStaff($userId) || $this->hasReferee($userId)) {
            return true;
        }

        if ($this->isClubAdmin($userId)) {
            return true;
        }

        if ($this->relationLoaded('participants')) {
            return $this->participants->contains(fn ($p) => (int) $p->user_id === $userId);
        }

        return $this->participants()->where('user_id', $userId)->exists();
    }

    public function scopeFilter($query, $filter)
    {
        return $query
            ->when(
                !empty($filter['sport_id']),
                fn ($q) => $q->whereHas(
                    'sport',
                    fn ($sq) => $sq->where('id', $filter['sport_id'])
                )
            )
            ->when(
                !empty($filter['competition_location_id']),
                fn ($q) => $q->where('competition_location_id', $filter['competition_location_id'])
            )
            ->when(
                !empty($filter['location_id']),
                fn ($q) => $q->whereHas(
                    'competitionLocation',
                    fn ($lq) => $lq->where('location_id', $filter['location_id'])
                )
            )
            ->when(
                !empty($filter['keyword']),
                fn ($q) => $q->where(function ($kq) use ($filter) {
                    $kq->where('mini_tournaments.name', 'like', '%' . $filter['keyword'] . '%')
                        ->orWhereHas('competitionLocation', function ($locSub) use ($filter) {
                            $locSub->where('competition_locations.name', 'like', '%' . $filter['keyword'] . '%')
                                ->orWhere('competition_locations.address', 'like', '%' . $filter['keyword'] . '%');
                        });
                })
            )
            ->when(
                !empty($filter['date_from']),
                fn ($q) => $q->whereBetween('start_time', [
                    Carbon::parse($filter['date_from'])->startOfDay(),
                    Carbon::parse($filter['date_from'])->endOfDay(),
                ])
            )
            ->when(
                !empty($filter['type']) && is_array($filter['type']),
                function ($q) use ($filter) {
                    $q->where(function ($subQuery) use ($filter) {
                        foreach ($filter['type'] as $type) {
                            if ($type === 'single') {
                                $subQuery->orWhere('format', self::FORMAT_SINGLE);
                            } elseif ($type === 'double') {
                                $subQuery->orWhere('format', self::FORMAT_DOUBLE);
                            }
                        }
                    });
                }
            )
            ->when(!empty($filter['rating']), function ($q) use ($filter) {
                $q->where(function ($outer) use ($filter) {
                    foreach ($filter['rating'] as $rating) {
                        $outer->orWhere(function ($sub) use ($rating) {
                            $sub
                                ->where(function ($c) use ($rating) {
                                    $c->whereNull('min_rating')
                                        ->orWhereRaw('CAST(min_rating AS DECIMAL(10,2)) <= ?', [$rating]);
                                })
                                ->where(function ($c) use ($rating) {
                                    $c->whereNull('max_rating')
                                        ->orWhereRaw('CAST(max_rating AS DECIMAL(10,2)) >= ?', [$rating]);
                                });
                        });
                    }
                });
            })
            ->when(
                !empty($filter['fee']) && is_array($filter['fee']),
                function ($q) use ($filter) {
                    $q->where(function ($subQuery) use ($filter) {
                        foreach ($filter['fee'] as $fee) {
                            if ($fee === 'free') {
                                $subQuery->orWhere('has_fee', false);
                            } elseif ($fee === 'paid') {
                                $subQuery->orWhere('has_fee', true);
                            }
                        }
                    });
                }
            )
            ->when(
                !empty($filter['time_of_day']) && is_array($filter['time_of_day']),
                function ($q) use ($filter) {
                    $q->where(function ($subQuery) use ($filter) {
                        foreach ($filter['time_of_day'] as $timeOfDay) {
                            if ($timeOfDay === 'morning') {
                                $subQuery->orWhereTime('start_time', '<', '11:00:00');
                            } elseif ($timeOfDay === 'afternoon') {
                                $subQuery->orWhere(function ($timeQuery) {
                                    $timeQuery->whereTime('start_time', '>=', '11:00:00')
                                        ->whereTime('start_time', '<', '16:00:00');
                                });
                            } elseif ($timeOfDay === 'evening') {
                                $subQuery->orWhereTime('start_time', '>=', '16:00:00');
                            }
                        }
                    });
                }
            )
            ->when(
                !empty($filter['slot_status']) && is_array($filter['slot_status']),
                function ($q) use ($filter) {
                    $q->where(function ($subQuery) use ($filter) {
                        $slotStatuses = $filter['slot_status'];
                        $hasConTrong = in_array('con_trong', $slotStatuses);
                        $hasDaDay = in_array('da_day', $slotStatuses);

                        if ($hasConTrong || $hasDaDay) {
                            $q->whereRaw('COALESCE(max_players, 0) - (
                                SELECT COUNT(*)
                                FROM mini_participants
                                WHERE mini_participants.mini_tournament_id = mini_tournaments.id
                            ) ' . ($hasConTrong && $hasDaDay ? '>= 0' : ($hasConTrong ? '> 0' : '<= 0')));
                        }
                    });
                }
            )
            ->when(
                !empty($filter['club_type']) && is_array($filter['club_type']),
                function ($q) use ($filter) {
                    $q->where(function ($subQuery) use ($filter) {
                        foreach ($filter['club_type'] as $clubType) {
                            if ($clubType === 'thuong') {
                                $subQuery->orWhereNull('club_id');
                            } elseif ($clubType === 'clb') {
                                $subQuery->orWhereNotNull('club_id');
                            }
                        }
                    });
                }
            )
            ->when(
                !empty($filter['play_mode']) && is_array($filter['play_mode']),
                function ($q) use ($filter) {
                    $modes = collect($filter['play_mode'])->map(fn ($m) => match ($m) {
                        'casual' => 1, 'competition' => 2, 'practice' => 3,
                        default => null,
                    })->filter()->values()->all();
                    if (!empty($modes)) {
                        $q->whereIn('play_mode', $modes);
                    }
                }
            )
            ->when(
                !empty($filter['gender']) && is_array($filter['gender']),
                function ($q) use ($filter) {
                    $genders = collect($filter['gender'])->map(fn ($g) => match ($g) {
                        'male' => 1, 'female' => 2, 'mixed' => 3,
                        default => null,
                    })->filter()->values()->all();
                    if (!empty($genders)) {
                        $q->whereIn('gender', $genders);
                    }
                }
            )
            ->when(
                !empty($filter['min_level']),
                function ($q) use ($filter) {
                    $q->whereRaw('CAST(min_rating AS DECIMAL(10,2)) <= ?', [(float) $filter['min_level']]);
                }
            )
            ->when(
                !empty($filter['max_level']),
                function ($q) use ($filter) {
                    $q->whereRaw('CAST(max_rating AS DECIMAL(10,2)) >= ?', [(float) $filter['max_level']]);
                }
            )
            ->when(true, function ($q) {
                $userId = auth()->id();

                $q->where(function ($sub) use ($userId) {
                    // Public tournaments (not private, not draft/closed/cancelled)
                    $sub->where(function ($publicSub) {
                        $publicSub->where('is_private', '!=', 1)
                            ->whereNotIn('status', [MiniTournament::STATUS_DRAFT, MiniTournament::STATUS_CLOSED, MiniTournament::STATUS_CANCELLED]);
                    });

                    if ($userId) {
                        // Organizer: thấy tất cả kèo mình tổ chức (kể cả draft)
                        $sub->orWhere(function ($staffSub) use ($userId) {
                            $staffSub->whereHas('miniTournamentStaffs', function ($staffQuery) use ($userId) {
                                $staffQuery->where('user_id', $userId)
                                    ->where('role', MiniTournamentStaff::ROLE_ORGANIZER);
                            });
                        });

                        // Participant: thấy tất cả kèo mình tham gia (kể cả draft, trừ declined)
                        $sub->orWhere(function ($partSub) use ($userId) {
                            $partSub->whereHas('participants', function ($partQuery) use ($userId) {
                                $partQuery->where('user_id', $userId)
                                    ->whereNull('declined_at');
                            });
                        });

                        // Club member: thấy kèo private của club mình tham gia
                        $sub->orWhere(function ($clubSub) use ($userId) {
                            $clubSub->where('is_private', 1)
                                ->whereNotIn('status', [MiniTournament::STATUS_DRAFT, MiniTournament::STATUS_CLOSED, MiniTournament::STATUS_CANCELLED])
                                ->whereHas('club', function ($clubQuery) use ($userId) {
                                    $clubQuery->whereHas('members', function ($memberQuery) use ($userId) {
                                        $memberQuery->where('user_id', $userId)
                                            ->where('membership_status', ClubMembershipStatus::Joined);
                                    });
                                });
                        });
                    }
                });
            });
    }

    public function scopeApplyTimeline($query, ?string $timeFilter, ?int $userId = null)
    {
        if (!$timeFilter || $timeFilter === 'all') {
            return $query;
        }

        $userId = $userId ?? auth()->id();

        return match ($timeFilter) {
            'mine' => $query->where(function ($q) use ($userId) {
                $q->where('created_by', $userId)
                    ->orWhereHas('miniTournamentStaffs', fn ($s) => $s
                        ->where('user_id', $userId)
                        ->where('role', MiniTournamentStaff::ROLE_ORGANIZER))
                    ->orWhereHas('participants', fn ($p) => $p->where('user_id', $userId)->whereNull('declined_at'));
            }),
            'today' => $query->whereDate('start_time', now()->toDateString()),
            'this_week' => $query->whereBetween('start_time', [
                now()->startOfWeek()->toDateTimeString(),
                now()->endOfWeek()->toDateTimeString(),
            ]),
            'this_month' => $query->whereBetween('start_time', [
                now()->startOfMonth()->toDateTimeString(),
                now()->endOfMonth()->toDateTimeString(),
            ]),
            default => $query,
        };
    }

    public function scopeNearBy($query, $lat, $lng, float $radiusKm)
    {
        $haversine = '(6371 * acos(
            cos(radians(?))
            * cos(radians(competition_locations.latitude))
            * cos(radians(competition_locations.longitude) - radians(?))
            + sin(radians(?))
            * sin(radians(competition_locations.latitude))
        ))';

        return $query
            ->leftJoin('competition_locations', 'competition_locations.id', '=', 'mini_tournaments.competition_location_id')
            ->select('mini_tournaments.*')
            ->selectRaw("$haversine AS distance", [$lat, $lng, $lat])
            ->whereRaw("$haversine <= ?", [$lat, $lng, $lat, $radiusKm])
            ->orderByRaw('competition_locations.latitude IS NULL OR competition_locations.longitude IS NULL')
            ->orderBy('distance', 'asc');
    }

    public function scopeInBounds($query, $minLat, $maxLat, $minLng, $maxLng)
    {
        return $query->whereHas('competitionLocation', function ($q) use ($minLat, $maxLat, $minLng, $maxLng) {
            $q->whereBetween('latitude', [$minLat, $maxLat])
                ->whereBetween('longitude', [$minLng, $maxLng]);
        });
    }

    public function scopeOrderByDistanceFromLocation(
        Builder $query,
        float $lat,
        float $lng
    ) {
        return $query
            ->leftJoin('competition_locations', 'competition_locations.id', '=', 'mini_tournaments.competition_location_id')
            ->select('mini_tournaments.*')
            ->selectRaw('
                (
                    6371 * acos(
                        cos(radians(?))
                        * cos(radians(competition_locations.latitude))
                        * cos(radians(competition_locations.longitude) - radians(?))
                        + sin(radians(?))
                        * sin(radians(competition_locations.latitude))
                    )
                ) AS distance
            ', [$lat, $lng, $lat])
            ->orderByRaw('competition_locations.latitude IS NULL OR competition_locations.longitude IS NULL')
            ->orderBy('distance', 'asc');
    }

    public function isRecurring(): bool
    {
        return $this->recurring_schedule !== null && !empty($this->recurring_schedule);
    }

    public function isRecurrenceSeriesCancelled(): bool
    {
        return $this->recurrence_series_cancelled_at !== null;
    }

    public function getRecurringScheduleRaw(): ?array
    {
        $value = $this->attributes['recurring_schedule'] ?? null;
        if (!$value) {
            return null;
        }

        $data = json_decode($value, true);

        return $data && isset($data['period']) ? $data : null;
    }

    private function parseDate(string $dateString): ?array
    {
        $formats = ['d/m/Y', 'd-m-Y', 'Y-m-d', 'Y-m-d H:i:s', 'Y-m-d H:i', 'd/m/Y H:i:s', 'd-m-Y H:i:s'];

        foreach ($formats as $format) {
            try {
                $date = Carbon::createFromFormat($format, $dateString);
                if ($date) {
                    return [
                        'day' => $date->day,
                        'month' => $date->month,
                        'year' => $date->year,
                    ];
                }
            } catch (Exception $e) {
                continue;
            }
        }

        return null;
    }

    public function getRecurringDateParts(): ?array
    {
        $schedule = $this->getRecurringScheduleRaw();
        if (!$schedule || empty($schedule['recurring_date'])) {
            return null;
        }

        return $this->parseDate($schedule['recurring_date']);
    }

    public function calculateNextOccurrence(?Carbon $fromDate = null): ?Carbon
    {
        if (!$this->isRecurring()) {
            return null;
        }

        $schedule = $this->getRecurringScheduleRaw();
        if (!$schedule) {
            return null;
        }

        $fromDate = $fromDate ?? Carbon::now();
        $period = $schedule['period'];

        return match ($period) {
            'weekly' => $this->calculateNextWeeklyOccurrence($fromDate, $schedule['week_days'] ?? []),
            'monthly' => $this->calculateNextMonthlyOccurrence($fromDate, $schedule['recurring_date'] ?? null),
            'quarterly' => $this->calculateNextQuarterlyOccurrence($fromDate, $schedule['recurring_date'] ?? null),
            'yearly' => $this->calculateNextYearlyOccurrence($fromDate, $schedule['recurring_date'] ?? null),
            default => null
        };
    }

    private function calculateNextWeeklyOccurrence(Carbon $fromDate, array $weekDays): ?Carbon
    {
        if (empty($weekDays)) {
            return null;
        }

        sort($weekDays);
        $currentDayOfWeek = $fromDate->dayOfWeek;
        $timeString = $this->start_time ? (is_string($this->start_time) ? Carbon::parse($this->start_time)->format('H:i:s') : $this->start_time->format('H:i:s')) : $fromDate->format('H:i:s');

        foreach ($weekDays as $targetDay) {
            if ($targetDay > $currentDayOfWeek) {
                $daysToAdd = $targetDay - $currentDayOfWeek;

                return $fromDate->copy()->addDays($daysToAdd)->setTimeFromTimeString($timeString);
            }
        }

        $daysToAdd = 7 - $currentDayOfWeek + $weekDays[0];

        return $fromDate->copy()->addDays($daysToAdd)->setTimeFromTimeString($timeString);
    }

    private function calculateNextMonthlyOccurrence(Carbon $fromDate, ?string $dateString): ?Carbon
    {
        if (!$dateString) {
            return null;
        }

        $dateInfo = $this->parseDate($dateString);
        if (!$dateInfo) {
            return null;
        }

        $targetDay = $dateInfo['day'];
        $nextDate = $fromDate->copy()->day(min($targetDay, $fromDate->daysInMonth));
        if ($this->start_time) {
            $timeString = is_string($this->start_time) ? Carbon::parse($this->start_time)->format('H:i:s') : $this->start_time->format('H:i:s');
            $nextDate->setTimeFromTimeString($timeString);
        }

        if ($nextDate->lte($fromDate)) {
            $nextDate->addMonth();
            $nextDate->day(min($targetDay, $nextDate->daysInMonth));
        }

        return $nextDate;
    }

    private function calculateNextQuarterlyOccurrence(Carbon $fromDate, ?string $dateString): ?Carbon
    {
        if (!$dateString) {
            return null;
        }

        $dateInfo = $this->parseDate($dateString);
        if (!$dateInfo) {
            return null;
        }

        $targetDay = $dateInfo['day'];
        $selectedMonth = $dateInfo['month'];
        $monthPositionInQuarter = ((int) $selectedMonth - 1) % 3 + 1;
        $targetMonths = [$monthPositionInQuarter, $monthPositionInQuarter + 3, $monthPositionInQuarter + 6, $monthPositionInQuarter + 9];

        $timeString = $this->start_time ? (is_string($this->start_time) ? Carbon::parse($this->start_time)->format('H:i:s') : $this->start_time->format('H:i:s')) : null;
        $currentYear = $fromDate->year;

        foreach ([$currentYear, $currentYear + 1] as $year) {
            foreach ($targetMonths as $m) {
                $nextDate = Carbon::create($year, $m, 1);
                $effectiveDay = min($targetDay, $nextDate->daysInMonth);
                $nextDate->day($effectiveDay);
                if ($timeString) {
                    $nextDate->setTimeFromTimeString($timeString);
                }
                if ($nextDate->gt($fromDate)) {
                    return $nextDate;
                }
            }
        }

        return null;
    }

    private function calculateNextYearlyOccurrence(Carbon $fromDate, ?string $dateString): ?Carbon
    {
        if (!$dateString) {
            return null;
        }

        $dateInfo = $this->parseDate($dateString);
        if (!$dateInfo) {
            return null;
        }

        $targetDay = $dateInfo['day'];
        $targetMonth = $dateInfo['month'];

        $nextDate = $fromDate->copy()
            ->month($targetMonth)
            ->day(min($targetDay, Carbon::create($fromDate->year, $targetMonth)->daysInMonth));

        if ($this->start_time) {
            $timeString = is_string($this->start_time) ? Carbon::parse($this->start_time)->format('H:i:s') : $this->start_time->format('H:i:s');
            $nextDate->setTimeFromTimeString($timeString);
        }

        if ($nextDate->lte($fromDate)) {
            $nextDate->addYear();
        }

        return $nextDate;
    }

    public function scopeWhereMatchFormat($query, string $format)
    {
        return $query->where('match_format', $format);
    }

    public function scopeWhereSessionStatus($query, string $status)
    {
        return $query->where('session_status', $status);
    }

    public function scopeWhereSessionActive($query)
    {
        return $query->whereIn('session_status', [
            self::SESSION_STATUS_PENDING_GROUP,
            self::SESSION_STATUS_READY,
            self::SESSION_STATUS_ONGOING,
            self::SESSION_STATUS_FINISHED,
        ]);
    }

    public function scopeWhereNotStandard($query)
    {
        return $query->where('match_format', '!=', self::MATCH_FORMAT_STANDARD);
    }

    /**
     * Check if the match format of this tournament can be updated.
     *
     * Rules:
     * - Standard format: can update only when is_session_started is false (no matches created yet).
     * - RoundRobin formats (partner_rotation, mixed_gender, rank_pairing): can update only when
     *   no completed match has any set scores saved (no results recorded yet).
     * - Returns false if tournament is closed or cancelled.
     */
    public function canUpdateMatchFormat(): bool
    {
        if (in_array($this->status, [self::STATUS_CLOSED, self::STATUS_CANCELLED], true)) {
            return false;
        }

        // Kèo mới tạo, chưa chọn thể thức → cho phép chọn lần đầu
        if ($this->match_format === null) {
            return true;
        }

        // Check if any matches exist (regardless of current format)
        $hasMatches = $this->matches()->exists();

        // If no matches at all, allow changing format
        if (!$hasMatches) {
            return true;
        }

        // Has matches: apply format-specific rules
        if ($this->match_format === self::MATCH_FORMAT_STANDARD) {
            // Chỉ chặn nếu CÓ trận đấu có kết quả thực sự (team_win_id != null)
            // Không tính BYEE matches vì không có kết quả thực
            $hasRealResults = $this->matches()
                ->where('team_win_id', '!=', null)
                ->where('is_bye', false)
                ->exists();

            return !$hasRealResults;
        }

        if (in_array($this->match_format, [
            self::MATCH_FORMAT_PARTNER_ROTATION,
            self::MATCH_FORMAT_MIXED_GENDER,
            self::MATCH_FORMAT_RANK_PAIRING,
        ], true)) {
            // Only allow if no completed match has results
            return !$this->matches()
                ->where('status', MiniMatch::STATUS_COMPLETED)
                ->whereHas('results')
                ->exists();
        }

        // For unknown formats, allow if no matches exist (already checked above)
        return false;
    }
}
