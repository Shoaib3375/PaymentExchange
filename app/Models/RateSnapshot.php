<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Immutable rate snapshot (FE-M01, AT-M01-04). Insert-only: the model refuses
 * update and delete, and a PostgreSQL trigger enforces the same in the database.
 * Decimal columns are returned as strings (no casts, no floats).
 */
class RateSnapshot extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected $casts = [
        'payload' => 'array',
    ];

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('rate_snapshots rows are immutable.');
        });
        static::deleting(static function (): never {
            throw new LogicException('rate_snapshots rows are immutable.');
        });
    }
}
