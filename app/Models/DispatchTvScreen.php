<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DispatchTvScreen extends Model
{
    use HasFactory;

    public const MODE_COURTS_ALL = 'courts_all';

    public const MODE_COURTS_FIRST_HALF = 'courts_first_half';

    public const MODE_COURTS_SECOND_HALF = 'courts_second_half';

    public const MODE_STANDINGS_ALL = 'standings_all';

    public const MODE_STANDINGS_SINGLE = 'standings_single';

    public const MODE_BRACKET = 'bracket';

    public const MODE_UPCOMING_SCHEDULE = 'upcoming_schedule';

    public const ALLOWED_MODES = [
        self::MODE_COURTS_ALL,
        self::MODE_COURTS_FIRST_HALF,
        self::MODE_COURTS_SECOND_HALF,
        self::MODE_STANDINGS_ALL,
        self::MODE_STANDINGS_SINGLE,
        self::MODE_BRACKET,
        self::MODE_UPCOMING_SCHEDULE,
    ];

    public const MAX_SCREENS = 3;

    protected $fillable = [
        'dispatch_session_id',
        'screen_no',
        'slug',
        'display_mode',
        'category_tournament_id',
    ];

    protected $casts = [
        'dispatch_session_id' => 'integer',
        'screen_no' => 'integer',
        'category_tournament_id' => 'integer',
    ];

    public function session(): BelongsTo
    {
        return $this->belongsTo(DispatchSession::class, 'dispatch_session_id');
    }

    public function getPublicUrlAttribute(): string
    {
        $base = rtrim((string) config('app.frontend_url', 'https://picki.vn'), '/');

        return "{$base}/tv/{$this->slug}";
    }
}
