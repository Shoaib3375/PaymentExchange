<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Accounting period. Created open; closed once (never reopened, never deleted). Boundaries are
 * half-open: [starts_at, ends_at). Closing logic belongs to the period service (Part 2).
 *
 * @property string $code
 * @property \Carbon\Carbon $starts_at
 * @property \Carbon\Carbon $ends_at
 * @property string $status  open|closed
 * @property string|null $trial_balance_hash
 */
class AccountingPeriod extends Model
{
    protected $fillable = [
        'code', 'starts_at', 'ends_at', 'status', 'closed_at', 'closed_by_type', 'closed_by_id',
        'close_reason', 'trial_balance_hash',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at'   => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function () {
            throw new \LogicException('Accounting periods cannot be deleted.');
        });

        static::updating(function (AccountingPeriod $period) {
            if ($period->getOriginal('status') === 'closed') {
                throw new \LogicException('A closed accounting period is final.');
            }
        });
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }
}
