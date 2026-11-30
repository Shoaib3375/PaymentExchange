<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OutboxEvent extends Model
{
    protected $fillable = [
        'event_id',
        'event_type',
        'aggregate_type',
        'aggregate_id',
        'schema_version',
        'correlation_id',
        'causation_id',
        'payload',
        'status',
        'retry_count',
        'max_retries',
        'last_error',
        'scheduled_at',
        'published_at',
        'replay_of',
        // Legacy column kept for backward-compat with pre-M07 relay queries.
        'attempts',
    ];

    protected $casts = [
        'payload'      => 'array',
        'published_at' => 'datetime',
        'scheduled_at' => 'datetime',
        'processed_at' => 'datetime',
    ];
}
