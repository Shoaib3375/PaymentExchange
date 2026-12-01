<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * ProviderApiLog — Eloquent model for the provider_responses table.
 *
 * This table is append-only. A PostgreSQL trigger enforces this at the
 * database level; application code must never call update() or save()
 * on existing rows.
 *
 * FE-M06: Section 2 — Provider API Logs
 *
 * @property int              $id
 * @property string           $uuid
 * @property int              $provider_id
 * @property int|null         $provider_execution_id
 * @property int|null         $order_id
 * @property string           $direction           outbound|inbound
 * @property string|null      $http_method
 * @property string|null      $endpoint_url        redacted (no API keys)
 * @property int|null         $http_status
 * @property int|null         $latency_ms
 * @property array|null       $request_headers_redacted
 * @property array|null       $request_body_redacted
 * @property array|null       $response_headers_redacted
 * @property array|null       $response_body_redacted
 * @property string|null      $operation
 * @property bool             $is_error
 * @property string|null      $error_class
 * @property string|null      $error_message_redacted
 * @property \Carbon\Carbon   $recorded_at
 */
class ProviderApiLog extends Model
{
    protected $table = 'provider_responses';

    // No updated_at — this table is append-only.
    const UPDATED_AT = null;
    public $timestamps = false;

    protected $fillable = [
        'uuid',
        'provider_id',
        'provider_execution_id',
        'order_id',
        'direction',
        'http_method',
        'endpoint_url',
        'http_status',
        'latency_ms',
        'request_headers_redacted',
        'request_body_redacted',
        'response_headers_redacted',
        'response_body_redacted',
        'operation',
        'is_error',
        'error_class',
        'error_message_redacted',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'request_headers_redacted'  => 'array',
            'request_body_redacted'     => 'array',
            'response_headers_redacted' => 'array',
            'response_body_redacted'    => 'array',
            'is_error'                  => 'boolean',
            'recorded_at'               => 'datetime',
        ];
    }

    // ── Boot ─────────────────────────────────────────────────────────────────

    protected static function booted(): void
    {
        static::creating(function (ProviderApiLog $log) {
            if (empty($log->uuid)) {
                $log->uuid = (string) Str::uuid();
            }
            if (empty($log->recorded_at)) {
                $log->recorded_at = now();
            }
        });

        // Guard: never allow updates (belt-and-suspenders beyond the DB trigger)
        static::updating(function () {
            throw new \RuntimeException(
                'provider_responses rows are append-only. Updates are not permitted.'
            );
        });
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function provider(): BelongsTo
    {
        return $this->belongsTo(LiquidityProvider::class, 'provider_id');
    }

    public function providerExecution(): BelongsTo
    {
        return $this->belongsTo(ProviderExecution::class, 'provider_execution_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    // ── Scopes ────────────────────────────────────────────────────────────────

    public function scopeErrors($query)
    {
        return $query->where('is_error', true);
    }

    public function scopeOutbound($query)
    {
        return $query->where('direction', 'outbound');
    }

    public function scopeInbound($query)
    {
        return $query->where('direction', 'inbound');
    }

    public function scopeForProvider($query, int $providerId)
    {
        return $query->where('provider_id', $providerId);
    }

    public function scopeForOrder($query, int $orderId)
    {
        return $query->where('order_id', $orderId);
    }
}
