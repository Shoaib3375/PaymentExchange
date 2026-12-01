<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * IdempotencyRequest — FE-M05 idempotency framework.
 *
 * Records the lifecycle of a single idempotency-protected API operation.
 * Written exclusively by IdempotencyService. Direct writes outside that
 * service are forbidden.
 *
 * Status transitions:
 *   PROCESSING → COMPLETED  (happy path)
 *   PROCESSING → FAILED     (operation failed; error_type determines retry eligibility)
 *   PROCESSING → EXPIRED    (expiry sweep job)
 *   EXPIRED    → (deleted and re-inserted as PROCESSING on next identical request)
 *
 * @property int              $id
 * @property int              $actor_id
 * @property string           $actor_type
 * @property string           $operation_type
 * @property string           $idempotency_key
 * @property string           $request_fingerprint  SHA-256 hex (64 chars)
 * @property string           $status               PROCESSING|COMPLETED|FAILED|EXPIRED
 * @property string|null      $result_reference
 * @property array|null       $response_snapshot
 * @property string|null      $error_type           TRANSIENT|PERMANENT
 * @property \Carbon\Carbon|null $created_at
 * @property \Carbon\Carbon|null $completed_at
 * @property \Carbon\Carbon   $expires_at
 */
class IdempotencyRequest extends Model
{
    protected $table = 'idempotency_requests';

    /**
     * Disable Eloquent's automatic updated_at — this table uses created_at
     * and completed_at only.
     */
    public const UPDATED_AT = null;

    // ── Status constants ──────────────────────────────────────────────────────

    public const STATUS_PROCESSING = 'PROCESSING';
    public const STATUS_COMPLETED  = 'COMPLETED';
    public const STATUS_FAILED     = 'FAILED';
    public const STATUS_EXPIRED    = 'EXPIRED';

    // ── Error type constants ──────────────────────────────────────────────────

    public const ERROR_TRANSIENT = 'TRANSIENT';
    public const ERROR_PERMANENT = 'PERMANENT';

    // ── Fillable fields ───────────────────────────────────────────────────────

    protected $fillable = [
        'actor_id',
        'actor_type',
        'operation_type',
        'idempotency_key',
        'request_fingerprint',
        'status',
        'result_reference',
        'response_snapshot',
        'error_type',
        'created_at',
        'completed_at',
        'expires_at',
    ];

    // ── Casts ─────────────────────────────────────────────────────────────────

    protected function casts(): array
    {
        return [
            'status'            => 'string',
            'error_type'        => 'string',
            'response_snapshot' => 'array',
            'created_at'        => 'datetime',
            'completed_at'      => 'datetime',
            'expires_at'        => 'datetime',
        ];
    }

    // ── Query scopes ──────────────────────────────────────────────────────────

    /**
     * Records that have passed their expiry date and have not yet been marked EXPIRED.
     * Used by the expiry sweep job.
     *
     * @param  Builder  $query
     * @return Builder
     */
    public function scopeExpired(Builder $query): Builder
    {
        return $query->where('expires_at', '<', now())
                     ->where('status', '!=', self::STATUS_EXPIRED);
    }
}
