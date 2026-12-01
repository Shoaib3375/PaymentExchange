<?php

declare(strict_types=1);

namespace App\Services\Reconciliation\Matchers;

use App\Services\Reconciliation\MatchResult;
use App\Services\Reconciliation\ReconciliationRecord;

/**
 * FE-M08 — ExactMatcher
 *
 * Matches two records when ALL THREE criteria are identical:
 *   - source_ref (string equality)
 *   - amount     (bccomp === 0 at scale 8)
 *   - asset_code (string equality)
 *
 * Confidence: 1.0 — exact match only, never partial.
 *
 * Primary use case: internal-vs-internal ledger cross-check (debit == credit per asset).
 */
final class ExactMatcher
{
    private const SCALE = 8;

    /**
     * Attempt to match $left against $right.
     * Returns MatchResult with confidence=1.0 on success, or null if no match.
     */
    public function match(ReconciliationRecord $left, ReconciliationRecord $right): ?MatchResult
    {
        // source_ref must match exactly
        if ($left->sourceRef !== $right->sourceRef) {
            return null;
        }

        // asset_code must match exactly
        if ($left->assetCode !== $right->assetCode) {
            return null;
        }

        // amount must be identical at scale 8 (BCMath — no floats)
        if (bccomp($left->amount, $right->amount, self::SCALE) !== 0) {
            return null;
        }

        return new MatchResult(
            matchType:       'exact',
            confidenceScore: 1.0,
            evidence:        [$left->sourceRef, $right->sourceRef],
            leftRef:         $left->sourceRef,
            rightRef:        $right->sourceRef,
            discrepancyNote: null,
        );
    }

    /**
     * Match a left record against an array of right-side candidates.
     * Returns the first exact match, or null if none found.
     *
     * @param  ReconciliationRecord    $left
     * @param  ReconciliationRecord[]  $rightCandidates
     */
    public function matchAgainst(ReconciliationRecord $left, array $rightCandidates): ?MatchResult
    {
        foreach ($rightCandidates as $right) {
            $result = $this->match($left, $right);
            if ($result !== null) {
                return $result;
            }
        }

        return null;
    }
}
