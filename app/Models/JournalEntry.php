<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A balanced financial event — the header for a set of ledger postings.
 *
 * Rules (06_ledger.md):
 *   - sum(debit postings) must equal sum(credit postings) — enforced by LedgerService.
 *   - Never edit a posted entry; create a reversal instead.
 *   - Status 'reversed' is set when a compensating entry is created.
 *
 * @property int         $id
 * @property string      $uuid
 * @property string      $reference_type
 * @property int         $reference_id
 * @property string      $description
 * @property string      $status         pending|posted|reversed
 * @property int|null    $reversal_of
 * @property string      $actor_type
 * @property int|null    $actor_id
 */
class JournalEntry extends Model
{
    protected $fillable = [
        'uuid',
        'reference_type',
        'reference_id',
        'description',
        'status',
        'reversal_of',
        'actor_type',
        'actor_id',
    ];

    protected function casts(): array
    {
        return [
            'reference_id' => 'integer',
            'reversal_of'  => 'integer',
            'actor_id'     => 'integer',
        ];
    }

    // ── Boot ─────────────────────────────────────────────────────────────────

    protected static function booted(): void
    {
        static::creating(function (JournalEntry $entry) {
            if (empty($entry->uuid)) {
                $entry->uuid = (string) Str::uuid();
            }
        });

        // Enforce immutability on posted entries — allow ONLY status changes
        static::updating(function (JournalEntry $entry) {
            if ($entry->getOriginal('status') === 'posted'
                && $entry->isDirty(['reference_type', 'reference_id', 'description'])
            ) {
                throw new \LogicException('Posted journal entries are immutable. Create a reversal entry instead.');
            }
        });
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function postings(): HasMany
    {
        return $this->hasMany(LedgerPosting::class);
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_of');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    public function isPosted(): bool
    {
        return $this->status === 'posted';
    }

    public function isReversed(): bool
    {
        return $this->status === 'reversed';
    }

    /**
     * Verify the debit/credit invariant: sum(debits) == sum(credits).
     * Returns true when balanced.
     */
    public function isBalanced(): bool
    {
        $totals = $this->postings()
            ->selectRaw('SUM(debit) as total_debit, SUM(credit) as total_credit')
            ->first();

        $debit  = (string) ($totals->total_debit  ?? '0');
        $credit = (string) ($totals->total_credit ?? '0');

        return bccomp($debit, $credit, 8) === 0;
    }
}
