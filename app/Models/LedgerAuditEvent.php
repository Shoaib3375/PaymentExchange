<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Append-only ledger evidence row written inside the posting transaction. `meta` must not hold
 * PII or secrets (the writer validates keys in Part 2). Full audit trail is FE-M03.
 */
class LedgerAuditEvent extends Model
{
    public const EVENTS = ['journal_posted', 'journal_reversed', 'journal_adjusted', 'period_closed', 'period_opened'];

    public $timestamps = false;

    protected $fillable = [
        'event', 'journal_entry_id', 'accounting_period_id', 'actor_type', 'actor_id', 'approver_type',
        'approver_id', 'reason', 'content_hash', 'correlation_id', 'request_id', 'meta', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'meta'       => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (LedgerAuditEvent $event) {
            if (! in_array($event->event, self::EVENTS, true)) {
                throw new \LogicException("Unknown ledger audit event: {$event->event}");
            }
            $event->created_at ??= now();
        });

        static::updating(function () {
            throw new \LogicException('Ledger audit events are immutable.');
        });

        static::deleting(function () {
            throw new \LogicException('Ledger audit events are immutable.');
        });
    }
}
