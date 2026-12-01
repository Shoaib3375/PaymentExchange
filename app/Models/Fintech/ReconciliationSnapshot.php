<?php

namespace App\Models\Fintech;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * FE-M08 — ReconciliationSnapshot.
 *
 * Stores a point-in-time immutable snapshot of one or more records from a
 * single source, captured during a reconciliation run. Append-only after
 * insert — no update() calls should be made on this model.
 *
 * PII constraint: snapshot_data must NOT contain email, name, phone, address,
 * password, two_factor_secret, or raw webhook body. Enforced by policy in the
 * source classes; not enforced at the DB level.
 *
 * @property int              $id
 * @property string           $uuid
 * @property int              $run_id
 * @property string           $source_name   e.g. 'ledger', 'wallet', 'blockchain_deposit'
 * @property array            $snapshot_data  Serialized record(s); no PII
 * @property \Carbon\Carbon   $fetched_at
 * @property int              $record_count
 * @property string|null      $source_ref
 * @property string|null      $asset_code
 * @property string|null      $direction     'DR' or 'CR'
 * @property string|null      $amount        BCMath decimal string (stored as numeric)
 * @property string|null      $balance_before
 * @property string|null      $balance_after
 * @property string           $status        'raw'|'matched'|'unmatched'|'disputed'
 * @property \Carbon\Carbon   $created_at
 */
class ReconciliationSnapshot extends Model
{
    protected $table = 'reconciliation_snapshots';

    // No updated_at — append-only
    public const UPDATED_AT = null;

    public const STATUS_RAW       = 'raw';
    public const STATUS_MATCHED   = 'matched';
    public const STATUS_UNMATCHED = 'unmatched';
    public const STATUS_DISPUTED  = 'disputed';

    public const DIRECTION_DR = 'DR';
    public const DIRECTION_CR = 'CR';

    protected $fillable = [
        'uuid',
        'run_id',
        'source_name',
        'snapshot_data',
        'fetched_at',
        'record_count',
        'source_ref',
        'asset_code',
        'direction',
        'amount',
        'balance_before',
        'balance_after',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'snapshot_data' => 'array',
            'fetched_at'    => 'datetime',
            'record_count'  => 'integer',
            // amount, balance_before, balance_after stored as strings to preserve
            // precision for BCMath operations — do NOT cast to float
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (ReconciliationSnapshot $snapshot) {
            if (empty($snapshot->uuid)) {
                $snapshot->uuid = (string) Str::uuid();
            }
        });
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function run(): BelongsTo
    {
        return $this->belongsTo(ReconciliationRun::class, 'run_id');
    }

    // ── Status helpers ────────────────────────────────────────────────────────

    public function isRaw(): bool       { return $this->status === self::STATUS_RAW; }
    public function isMatched(): bool   { return $this->status === self::STATUS_MATCHED; }
    public function isUnmatched(): bool { return $this->status === self::STATUS_UNMATCHED; }
    public function isDisputed(): bool  { return $this->status === self::STATUS_DISPUTED; }
}
