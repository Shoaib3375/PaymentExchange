<?php

namespace App\Models\Fintech;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * FE-M08 — ReconciliationRun (Fintech namespace model).
 *
 * Represents a single execution of the financial reconciliation engine over a
 * time period. This extends the existing App\Models\ReconciliationRun with
 * M08-specific columns (type, period_from/to, records_*, etc.).
 *
 * Uses the same underlying table as App\Models\ReconciliationRun.
 * This model is the M08 canonical reference; the legacy model in app/Models
 * is kept for backward compatibility with M12 reconciliation code.
 *
 * Run types:
 *   WALLET_BALANCE        — wallet balance vs ledger positions
 *   BLOCKCHAIN_DEPOSIT    — confirmed deposits vs internal records
 *   BLOCKCHAIN_PAYOUT     — completed payouts vs internal records
 *   PROVIDER_SETTLEMENT   — provider statement vs internal settled amounts
 *   FEE_RECONCILIATION    — fee amounts vs provider charges
 *   LEDGER_INTEGRITY      — double-entry invariants (trial balance, duplicates)
 *
 * Status values (from base table):
 *   running | completed | failed
 *
 * @property int              $id
 * @property string           $type              M08 run type
 * @property string           $status
 * @property \Carbon\Carbon|null $period_from
 * @property \Carbon\Carbon|null $period_to
 * @property array|null       $source_snapshot_path
 * @property int              $records_fetched
 * @property int              $records_matched
 * @property int              $records_unmatched
 * @property int              $records_disputed
 * @property string|null      $initiated_by
 * @property bool             $is_dry_run
 * @property string|null      $error_message
 * @property string|null      $notes
 * @property \Carbon\Carbon|null $started_at
 * @property \Carbon\Carbon|null $completed_at
 */
class ReconciliationRun extends Model
{
    protected $table = 'reconciliation_runs';

    // ── Run types ─────────────────────────────────────────────────────────────

    public const TYPE_WALLET_BALANCE       = 'WALLET_BALANCE';
    public const TYPE_BLOCKCHAIN_DEPOSIT   = 'BLOCKCHAIN_DEPOSIT';
    public const TYPE_BLOCKCHAIN_PAYOUT    = 'BLOCKCHAIN_PAYOUT';
    public const TYPE_PROVIDER_SETTLEMENT  = 'PROVIDER_SETTLEMENT';
    public const TYPE_FEE_RECONCILIATION   = 'FEE_RECONCILIATION';
    public const TYPE_LEDGER_INTEGRITY     = 'LEDGER_INTEGRITY';

    public const ALL_TYPES = [
        self::TYPE_WALLET_BALANCE,
        self::TYPE_BLOCKCHAIN_DEPOSIT,
        self::TYPE_BLOCKCHAIN_PAYOUT,
        self::TYPE_PROVIDER_SETTLEMENT,
        self::TYPE_FEE_RECONCILIATION,
        self::TYPE_LEDGER_INTEGRITY,
    ];

    // ── Status values ─────────────────────────────────────────────────────────

    public const STATUS_PENDING   = 'PENDING';
    public const STATUS_RUNNING   = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED    = 'failed';
    public const STATUS_PARTIAL   = 'PARTIAL';

    protected $fillable = [
        'uuid',
        // Legacy columns
        'period_date', 'scope', 'status',
        'total_checked', 'total_matched', 'total_breaks', 'total_warnings',
        'notes', 'started_at', 'completed_at',
        // M08 columns
        'type', 'period_from', 'period_to',
        'source_snapshot_path',
        'records_fetched', 'records_matched', 'records_unmatched', 'records_disputed',
        'initiated_by', 'is_dry_run', 'error_message',
    ];

    protected function casts(): array
    {
        return [
            'period_date'           => 'date',
            'started_at'            => 'datetime',
            'completed_at'          => 'datetime',
            'period_from'           => 'datetime',
            'period_to'             => 'datetime',
            'source_snapshot_path'  => 'array',
            'records_fetched'       => 'integer',
            'records_matched'       => 'integer',
            'records_unmatched'     => 'integer',
            'records_disputed'      => 'integer',
            'is_dry_run'            => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (ReconciliationRun $run) {
            if (empty($run->uuid)) {
                $run->uuid = (string) Str::uuid();
            }
        });
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function cases(): HasMany
    {
        return $this->hasMany(ReconciliationCase::class, 'reconciliation_run_id');
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(ReconciliationSnapshot::class, 'run_id');
    }

    // ── Status helpers ────────────────────────────────────────────────────────

    public function isPending(): bool    { return $this->status === self::STATUS_PENDING; }
    public function isRunning(): bool    { return $this->status === self::STATUS_RUNNING; }
    public function isCompleted(): bool  { return $this->status === self::STATUS_COMPLETED; }
    public function isFailed(): bool     { return $this->status === self::STATUS_FAILED; }
    public function isPartial(): bool    { return $this->status === self::STATUS_PARTIAL; }

    public function hasDiscrepancies(): bool
    {
        return ($this->records_unmatched + $this->records_disputed) > 0;
    }

    // ── Mutations ─────────────────────────────────────────────────────────────

    public function markCompleted(int $fetched, int $matched, int $unmatched, int $disputed): void
    {
        $this->update([
            'status'             => self::STATUS_COMPLETED,
            'records_fetched'    => $fetched,
            'records_matched'    => $matched,
            'records_unmatched'  => $unmatched,
            'records_disputed'   => $disputed,
            'completed_at'       => now(),
        ]);
    }

    public function markFailed(string $error): void
    {
        $this->update([
            'status'        => self::STATUS_FAILED,
            'error_message' => $error,
            'completed_at'  => now(),
        ]);
    }

    public function markPartial(int $fetched, int $matched, int $unmatched, int $disputed, string $note): void
    {
        $this->update([
            'status'             => self::STATUS_PARTIAL,
            'records_fetched'    => $fetched,
            'records_matched'    => $matched,
            'records_unmatched'  => $unmatched,
            'records_disputed'   => $disputed,
            'notes'              => $note,
            'completed_at'       => now(),
        ]);
    }
}
