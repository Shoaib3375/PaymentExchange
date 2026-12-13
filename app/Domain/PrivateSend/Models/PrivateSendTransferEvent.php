<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Append-only record. The database also rejects UPDATE, DELETE and TRUNCATE (SQLSTATE P0001).
 */
class PrivateSendTransferEvent extends Model
{
    protected $table = 'private_send_transfer_events';

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'recorded_at' => 'datetime', 'evidence' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('PrivateSendTransferEvent records are immutable and cannot be updated.');
        });
        static::deleting(function (): void {
            throw new LogicException('PrivateSendTransferEvent records are immutable and cannot be deleted.');
        });
    }
}
