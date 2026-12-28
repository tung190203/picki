<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MiniTournamentAuditLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'mini_tournament_id',
        'actor_id',
        'action',
        'target_type',
        'target_id',
        'before_data',
        'after_data',
        'created_at',
    ];

    protected $casts = [
        'before_data' => 'array',
        'after_data' => 'array',
        'created_at' => 'datetime',
    ];

    public function miniTournament(): BelongsTo
    {
        return $this->belongsTo(MiniTournament::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
