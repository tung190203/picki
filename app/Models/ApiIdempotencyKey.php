<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApiIdempotencyKey extends Model
{
    protected $fillable = [
        'user_id',
        'idempotency_key',
        'method',
        'path',
        'status_code',
        'response_body',
        'expires_at',
    ];

    protected $casts = [
        'status_code' => 'integer',
        'expires_at' => 'datetime',
    ];
}
