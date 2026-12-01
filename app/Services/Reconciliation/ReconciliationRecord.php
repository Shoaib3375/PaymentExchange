<?php

namespace App\Services\Reconciliation;

use Carbon\Carbon;

/**
 * FE-M08 — ReconciliationRecord DTO.
 *
 * A normalized, source-agnostic representation of a single financial record
 * fetched from any reconciliation source. All amounts are decimal strings
 * for BCMath — no floats anywhere.
 *
 * PII constraint: metadata must NOT contain email, name, phone, address,
 * password, two_factor_secret, or raw webhook body. Only opaque IDs are
 * allowed (wallet_id, user_id as integer, etc.).
 */
final class ReconciliationRecord
{
    /**
     * @param  string  $source      Source name, e.g. 'ledger', 'blockchain_deposit'
     * @param  string  $sourceRef   Opaque primary key / unique reference in the source table
     * @param  string  $amount      BCMath decimal string (e.g. '1234.56000000'). Never float.
     * @param  string  $assetCode   Currency code from currencies.code
     * @param  string  $direction   'DR' (debit) or 'CR' (credit)
     * @param  string  $status      Source-specific status string
     * @param  Carbon  $timestamp   Event time (created_at, booked_at, confirmed_at, etc.)
     * @param  array   $metadata    Evidence array — no PII
     */
    public function __construct(
        public readonly string $source,
        public readonly string $sourceRef,
        public readonly string $amount,
        public readonly string $assetCode,
        public readonly string $direction,
        public readonly string $status,
        public readonly Carbon $timestamp,
        public readonly array  $metadata = [],
    ) {
        // Validate direction
        if (! in_array($this->direction, ['DR', 'CR'], true)) {
            throw new \InvalidArgumentException(
                "ReconciliationRecord direction must be 'DR' or 'CR', got: '{$this->direction}'"
            );
        }

        // Validate amount is a valid decimal string — no floats
        if (! is_numeric($this->amount) || str_contains((string) $this->amount, 'E') || str_contains((string) $this->amount, 'e')) {
            throw new \InvalidArgumentException(
                "ReconciliationRecord amount must be a decimal string (no scientific notation), got: '{$this->amount}'"
            );
        }
    }

    // ── Named constructors ────────────────────────────────────────────────────

    /**
     * Create from a raw array (e.g. DB query result row).
     *
     * Required keys: source, source_ref, amount, asset_code, direction, status, timestamp
     * Optional: metadata
     */
    public static function fromArray(array $data): self
    {
        $timestamp = $data['timestamp'] instanceof Carbon
            ? $data['timestamp']
            : Carbon::parse($data['timestamp']);

        return new self(
            source:    $data['source'],
            sourceRef: $data['source_ref'],
            amount:    (string) $data['amount'],
            assetCode: $data['asset_code'],
            direction: $data['direction'],
            status:    $data['status'],
            timestamp: $timestamp,
            metadata:  $data['metadata'] ?? [],
        );
    }

    // ── Serialization ─────────────────────────────────────────────────────────

    public function toArray(): array
    {
        return [
            'source'     => $this->source,
            'source_ref' => $this->sourceRef,
            'amount'     => $this->amount,
            'asset_code' => $this->assetCode,
            'direction'  => $this->direction,
            'status'     => $this->status,
            'timestamp'  => $this->timestamp->toIso8601String(),
            'metadata'   => $this->metadata,
        ];
    }

    // ── Amount helpers (BCMath — no floats) ───────────────────────────────────

    /**
     * Compare this record's amount to another decimal string.
     * Returns -1, 0, or 1.
     */
    public function compareAmount(string $other, int $scale = 8): int
    {
        return bccomp($this->amount, $other, $scale);
    }

    /**
     * Return true if this amount equals another decimal string exactly.
     */
    public function amountEquals(string $other, int $scale = 8): bool
    {
        return bccomp($this->amount, $other, $scale) === 0;
    }

    /**
     * Calculate the absolute difference between this amount and another.
     * Returns a decimal string.
     */
    public function amountDifference(string $other, int $scale = 8): string
    {
        $diff = bcsub($this->amount, $other, $scale);
        // Absolute value via string manipulation (avoid floats)
        return str_starts_with($diff, '-') ? substr($diff, 1) : $diff;
    }
}
