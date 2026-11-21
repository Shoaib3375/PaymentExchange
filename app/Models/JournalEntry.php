<?php

namespace App\Models;

use App\Domain\Ledger\LedgerWriteScope;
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
        // FE-M02 (engine = 'v2'); writes only through the posting service scope.
        'engine', 'idempotency_key', 'content_hash', 'posting_reference', 'entry_kind', 'booked_at',
        'value_date', 'accounting_period_id', 'posted_at', 'adjustment_of_id', 'reversed_by_id',
        'reversed_at', 'reversal_reason', 'reason', 'approver_type', 'approver_id', 'correlation_id',
        'workflow_id', 'source_event_id', 'rate_snapshot_id',
    ];

    /** FE-M02 columns are internal: hidden so existing API/JSON shapes stay unchanged. */
    protected $hidden = [
        'engine', 'idempotency_key', 'content_hash', 'posting_reference', 'entry_kind', 'booked_at',
        'value_date', 'accounting_period_id', 'posted_at', 'adjustment_of_id', 'reversed_by_id',
        'reversed_at', 'reversal_reason', 'reason', 'approver_type', 'approver_id', 'correlation_id',
        'workflow_id', 'source_event_id', 'rate_snapshot_id',
    ];

    /** Columns a v2 journal may change after insert (mirrors the database trigger allow-list). */
    public const V2_MUTABLE = ['status', 'posted_at', 'reversed_by_id', 'reversed_at', 'reversal_reason', 'updated_at'];

    protected function casts(): array
    {
        return [
            'reference_id' => 'integer',
            'reversal_of'  => 'integer',
            'actor_id'     => 'integer',
            'booked_at'    => 'datetime',
            'posted_at'    => 'datetime',
            'reversed_at'  => 'datetime',
            'value_date'   => 'date',
        ];
    }

    public function isV2(): bool
    {
        return ($this->getAttribute('engine') ?? 'legacy') === 'v2';
    }

    // ── Boot ─────────────────────────────────────────────────────────────────

    protected static function booted(): void
    {
        static::creating(function (JournalEntry $entry) {
            if (empty($entry->uuid)) {
                $entry->uuid = (string) Str::uuid();
            }

            if ($entry->isV2() && ! LedgerWriteScope::active()) {
                throw new \LogicException('v2 journals can only be written by the ledger posting service.');
            }
        });

        static::updating(function (JournalEntry $entry) {
            if (! $entry->isV2()) {
                return;
            }
            if (! LedgerWriteScope::active()) {
                throw new \LogicException('v2 journals can only be changed by the ledger posting service.');
            }
            $illegal = array_diff(array_keys($entry->getDirty()), self::V2_MUTABLE);
            if ($illegal !== []) {
                throw new \LogicException('v2 journal columns are immutable: ' . implode(', ', $illegal));
            }
        });

        static::deleting(function (JournalEntry $entry) {
            if ($entry->isV2()) {
                throw new \LogicException('v2 journals cannot be deleted. Post a reversal instead.');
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
