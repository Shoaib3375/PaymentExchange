<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Human review queue entry. Recording a decision here changes nothing else: no order, wallet,
 * ledger, provider or account is touched by any case status or decision.
 *
 * @property string $id
 * @property string $status
 */
class MonitoringCase extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_INVESTIGATING = 'investigating';

    public const STATUS_ESCALATED = 'escalated';

    public const STATUS_AWAITING_PROVIDER = 'awaiting_provider';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_DISMISSED = 'dismissed';

    public const OPEN_STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_INVESTIGATING,
        self::STATUS_ESCALATED,
        self::STATUS_AWAITING_PROVIDER,
    ];

    /** Statuses that record a human decision and therefore need a reason. */
    public const DECISION_STATUSES = [self::STATUS_RESOLVED, self::STATUS_DISMISSED];

    /**
     * Single source of truth for status transitions (from => allowed targets).
     * Every status has a self-edge: PATCH to the current status is an idempotent no-op
     * (HTTP 200 {unchanged:true}, no write, audit or outbox record). resolved and dismissed are terminal.
     */
    public const STATUS_TRANSITIONS = [
        self::STATUS_OPEN => [
            self::STATUS_OPEN, self::STATUS_INVESTIGATING, self::STATUS_ESCALATED,
            self::STATUS_AWAITING_PROVIDER, self::STATUS_RESOLVED, self::STATUS_DISMISSED,
        ],
        self::STATUS_INVESTIGATING => [
            self::STATUS_INVESTIGATING, self::STATUS_ESCALATED,
            self::STATUS_AWAITING_PROVIDER, self::STATUS_RESOLVED, self::STATUS_DISMISSED,
        ],
        self::STATUS_ESCALATED => [
            self::STATUS_ESCALATED, self::STATUS_INVESTIGATING,
            self::STATUS_AWAITING_PROVIDER, self::STATUS_RESOLVED, self::STATUS_DISMISSED,
        ],
        self::STATUS_AWAITING_PROVIDER => [
            self::STATUS_AWAITING_PROVIDER, self::STATUS_INVESTIGATING,
            self::STATUS_ESCALATED, self::STATUS_RESOLVED, self::STATUS_DISMISSED,
        ],
        self::STATUS_RESOLVED => [self::STATUS_RESOLVED],
        self::STATUS_DISMISSED => [self::STATUS_DISMISSED],
    ];

    protected $table = 'monitoring_cases';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_guest' => 'boolean',
            'rule_ids' => 'array',
            'evidence' => 'array',
            'opened_at' => 'datetime',
            'sla_due_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    /** @return list<string> */
    public static function allowedTransitionsFrom(string $status): array
    {
        return self::STATUS_TRANSITIONS[strtolower($status)] ?? [];
    }

    public function canTransitionTo(string $target): bool
    {
        return in_array(strtolower($target), self::allowedTransitionsFrom((string) $this->status), true);
    }
}
