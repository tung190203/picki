<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MatchMlpGameEvent extends Model
{
    protected $table = 'match_mlp_game_events';

    protected $fillable = [
        'match_mlp_game_id',
        'seq',
        'event_type',
        'payload',
        'client_ts',
    ];

    protected $casts = [
        'seq' => 'integer',
        'payload' => 'array',
        'client_ts' => 'integer',
    ];

    public function game(): BelongsTo
    {
        return $this->belongsTo(MatchMlpGame::class, 'match_mlp_game_id');
    }
}
