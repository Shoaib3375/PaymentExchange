<?php

namespace App\Models;

use App\Domain\Ledger\LedgerWriteScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A single debit or credit line within a JournalEntry.
 *
 * Rules (06_ledger.md):
 *   - Append-only: never updated or deleted.
 *   - Exactly one of debit/credit must be > 0 per row.
 *   - All amounts are decimal strings, never float.
 *
 * @property int    $id
 * @property int    $journal_entry_id
 * @property int    $ledger_account_id
 * @property string $debit
 * @property string $credit
 * @property int    $currency_id
 * @property string|null $description
 * @property \Carbon\Carbon $created_at
 */
class LedgerPosting extends Model
{
    public $timestamps = false;  // only created_at, set at insert time

    protected $fillable = [
        'journal_entry_id',
        'ledger_account_id',
        'debit',
        'credit',
        'currency_id',
        'description',
        'created_at',
        // FE-M02 v2 columns
        'line_no', 'dim_user_id', 'dim_wallet_id', 'dim_provider_id', 'dim_treasury_id', 'dim_exchange_id',
    ];

    /** FE-M02 columns are internal: hidden so existing JSON shapes stay unchanged. */
    protected $hidden = [
        'line_no', 'dim_user_id', 'dim_wallet_id', 'dim_provider_id', 'dim_treasury_id', 'dim_exchange_id',
    ];

    protected function casts(): array
    {
        return [
            'debit'      => 'decimal:8',
            'credit'     => 'decimal:8',
            'created_at' => 'datetime',
        ];
    }

    // ── Boot — enforce append-only ────────────────────────────────────────────

    protected static function booted(): void
    {
        static::updating(function () {
            throw new \LogicException('LedgerPosting records are immutable and cannot be updated.');
        });

        static::deleting(function () {
            throw new \LogicException('LedgerPosting records are immutable and cannot be deleted.');
        });

        static::creating(function (LedgerPosting $posting) {
            // v2-only attributes (line number, dimensions) may only be written by the posting
            // service. No query here: legacy postings never set them, so legacy cost is nil.
            $v2Attributes = ['line_no', 'dim_user_id', 'dim_wallet_id', 'dim_provider_id', 'dim_treasury_id', 'dim_exchange_id'];
            foreach ($v2Attributes as $attribute) {
                if ($posting->getAttribute($attribute) !== null && ! LedgerWriteScope::active()) {
                    throw new \LogicException('v2 postings can only be written by the ledger posting service.');
                }
            }

            if (empty($posting->created_at)) {
                $posting->created_at = now();
            }
        });
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function ledgerAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class);
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }
}
