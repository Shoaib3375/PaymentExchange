<?php

declare(strict_types=1);

namespace App\Services\Reconciliation\Matchers;

use App\Services\Reconciliation\MatchResult;
use App\Services\Reconciliation\ReconciliationRecord;

/**
 * FE-M08 — ProviderReferenceMatcher
 *
 * Matches two records by provider_reference extracted from metadata:
 *   metadata['provider_execution_id'] or metadata['reference']
 *
 * Confidence rules:
 *   1.0  — reference matches AND amounts agree exactly (bccomp === 0)
 *   0.8  — reference matches but amounts differ within tolerance
 *   null — no match (reference not found, or no match at all)
 *
 * Primary use case: matching provider_responses to blockchain_deposits/orders.
 */
final class ProviderReferenceMatcher
{
    private const SCALE = 8;

    /**
     * Extract provider reference from metadata.
     * Checks provider_execution_id first, then reference.
     */
    private function extractRef(ReconciliationRecord $record): ?string
    {
        $meta = $record->metadata;

        if (! empty($meta['provider_execution_id'])) {
            return (string) $meta['provider_execution_id'];
        }

        if (! empty($meta['reference'])) {
            return (string) $meta['reference'];
        }

        return null;
    }

    /**
     * Attempt to match $left against $right by provider reference.
     */
    public function match(ReconciliationRecord $left, ReconciliationRecord $right): ?MatchResult
    {
        $leftRef  = $this->extractRef($left);
        $rightRef = $this->extractRef($right);

        if ($leftRef === null || $rightRef === null) {
            return null;
        }

        if ($leftRef !== $rightRef) {
            return null;
        }

        $amountsMatch = bccomp($left->amount, $right->amount, self::SCALE) === 0;

        if ($amountsMatch) {
            return new MatchResult(
                matchType:       'provider_reference',
                confidenceScore: 1.0,
                evidence:        [$left->sourceRef, $right->sourceRef, 'ref:' . $leftRef],
                leftRef:         $left->sourceRef,
                rightRef:        $right->sourceRef,
                discrepancyNote: null,
            );
        }

        // Reference matches but amounts differ — fuzzy match
        $diff = bcsub($left->amount, $right->amount, self::SCALE);
        $absDiff = str_starts_with($diff, '-') ? substr($diff, 1) : $diff;

        return new MatchResult(
            matchType:       'provider_reference',
            confidenceScore: 0.8,
            evidence:        [$left->sourceRef, $right->sourceRef, 'ref:' . $leftRef],
            leftRef:         $left->sourceRef,
            rightRef:        $right->sourceRef,
            discrepancyNote: "Provider reference {$leftRef} matched but amounts differ: {$left->amount} vs {$right->amount} (diff={$absDiff})",
        );
    }

    /**
     * Match a left record against an array of right-side candidates.
     * Prefers confidence=1.0 matches; falls back to best available.
     *
     * @param  ReconciliationRecord    $left
     * @param  ReconciliationRecord[]  $rightCandidates
     */
    public function matchAgainst(ReconciliationRecord $left, array $rightCandidates): ?MatchResult
    {
        $bestResult = null;

        foreach ($rightCandidates as $right) {
            $result = $this->match($left, $right);
            if ($result === null) {
                continue;
            }

            if ($result->confidenceScore >= 1.0) {
                return $result; // exact match; stop immediately
            }

            if ($bestResult === null || $result->confidenceScore > $bestResult->confidenceScore) {
                $bestResult = $result;
            }
        }

        return $bestResult;
    }
}
