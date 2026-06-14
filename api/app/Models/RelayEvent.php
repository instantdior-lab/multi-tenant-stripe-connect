<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RelayEvent extends Model
{
    protected $fillable = [
        'tenant_id',
        'event_type',
        'target_url',
        'payload',
        'status',
        'attempts',
        'next_retry_at',
        'last_error',
    ];

    protected $casts = [
        'payload' => 'array',
        'next_retry_at' => 'datetime',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
