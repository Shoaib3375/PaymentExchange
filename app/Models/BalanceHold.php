<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A hold reserves a portion of a ledger account balance without
 * destroying the posting history.
 *
 * Use cases: pending settlement, compliance review, provider execution.
 *
 * @property int         $id
 * @property int         $ledger_account_id
 * @property string      $amount
 * @property string      $reason
 * @property string|null $reference_type
 * @property int|null    $reference_id
 * @property string      $status   active|released|consumed
 * @property \Carbon\Carbon|null $released_at
 */
class BalanceHold extends Model
{
    protected $fillable = [
        'ledger_account_id',
        'amount',
        'reason',
        'reference_type',
        'reference_id',
        'status',
        'released_at',
    ];

    protected function casts(): array
    {
        return [
            'amount'      => 'decimal:8',
            'released_at' => 'datetime',
        ];
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function ledgerAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class);
    }

    // ── Status helpers ────────────────────────────────────────────────────────

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function release(): void
    {
        $this->update(['status' => 'released', 'released_at' => now()]);
    }

    public function consume(): void
    {
        $this->update(['status' => 'consumed', 'released_at' => now()]);
    }
}
