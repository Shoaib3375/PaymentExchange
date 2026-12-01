<?php

declare(strict_types=1);

namespace App\Services\Reconciliation;

/**
 * FE-M08 — MatchResult DTO.
 *
 * Represents the outcome of comparing one left-side ReconciliationRecord
 * against one right-side ReconciliationRecord (or batch).
 *
 * Rule: confidenceScore < 1.0 → MUST NOT auto-post to ledger.
 *       The service creates a ReconciliationCase for human review.
 */
final class MatchResult
{
    /**
     * @param  string       $matchType        'exact'|'provider_reference'|'blockchain_hash'|'amount_time_window'|'batch_exact'|'unmatched'
     * @param  float        $confidenceScore  0.0–1.0 (PHP float for the score only — not money)
     * @param  array        $evidence         source_ref strings from both sides
     * @param  string|null  $leftRef          source_ref of the left-side record
     * @param  string|null  $rightRef         source_ref of the right-side record (null if unmatched)
     * @param  string|null  $discrepancyNote  Human-readable note when score < 1.0
     */
    public function __construct(
        public readonly string  $matchType,
        public readonly float   $confidenceScore,
        public readonly array   $evidence,
        public readonly ?string $leftRef,
        public readonly ?string $rightRef,
        public readonly ?string $discrepancyNote = null,
    ) {}

    public function isAutoPostable(): bool
    {
        return $this->confidenceScore >= 1.0;
    }

    public function isUnmatched(): bool
    {
        return $this->matchType === 'unmatched';
    }

    public function requiresReview(): bool
    {
        return $this->confidenceScore < 1.0;
    }
}
