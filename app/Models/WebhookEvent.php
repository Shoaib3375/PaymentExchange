<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A persisted, raw provider webhook payload.
 *
 * Rules (10_security.md):
 *   - Raw body is always stored verbatim before processing.
 *   - provider_event_id uniqueness is enforced by the database
 *     (provider_id + provider_event_id unique constraint).
 *   - Never make a financial decision solely from an unverified webhook.
 *
 * @property int         $id
 * @property string      $uuid
 * @property int         $provider_id
 * @property string      $provider_event_id
 * @property string      $event_type
 * @property array       $payload
 * @property string      $raw_body
 * @property string|null $signature
 * @property int|null    $order_id
 * @property string      $status
 * @property int         $attempt_count
 * @property string|null $last_error
 * @property \Carbon\Carbon|null $processed_at
 */
class WebhookEvent extends Model
{
    protected $fillable = [
        'uuid',
        'provider_id',
        'provider_event_id',
        'event_type',
        'payload',
        'raw_body',
        'signature',
        'order_id',
        'status',
        'attempt_count',
        'last_error',
        'processed_at',
        // FE-M06 Section B — hardening columns
        'processing_status',
        'processing_attempts',
        'ip_address',
        // FE-M06 design columns (from m06 alter migration)
        'source',
        'signature_algo',
        'received_ip',
        'headers_redacted',
    ];

    protected function casts(): array
    {
        return [
            'payload'             => 'array',
            'attempt_count'       => 'integer',
            'processed_at'        => 'datetime',
            'processing_attempts' => 'integer',
            'headers_redacted'    => 'array',
        ];
    }

    // ── Boot ─────────────────────────────────────────────────────────────────

    protected static function booted(): void
    {
        static::creating(function (WebhookEvent $event) {
            if (empty($event->uuid)) {
                $event->uuid = (string) Str::uuid();
            }
        });
    }

    // ── Relationships ─────────────────────────────────────────────────────────

    public function provider(): BelongsTo
    {
        return $this->belongsTo(LiquidityProvider::class, 'provider_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    // ── Status helpers ────────────────────────────────────────────────────────

    public function isProcessed(): bool
    {
        return in_array($this->status, ['processed', 'ignored'], true);
    }

    public function markProcessing(): void
    {
        $this->update([
            'status'        => 'processing',
            'attempt_count' => $this->attempt_count + 1,
        ]);
    }

    public function markProcessed(?int $orderId = null): void
    {
        $this->update([
            'status'       => 'processed',
            'order_id'     => $orderId ?? $this->order_id,
            'processed_at' => now(),
            'last_error'   => null,
        ]);
    }

    public function markIgnored(?string $reason = null): void
    {
        $this->update([
            'status'       => 'ignored',
            'processed_at' => now(),
            'last_error'   => $reason,
        ]);
    }

    public function markFailed(string $error): void
    {
        $this->update([
            'status'     => 'failed',
            'last_error' => $error,
        ]);
    }

    // ── Scopes ────────────────────────────────────────────────────────────────

    public function scopePending($query)
    {
        return $query->whereIn('status', ['received', 'failed']);
    }
}
