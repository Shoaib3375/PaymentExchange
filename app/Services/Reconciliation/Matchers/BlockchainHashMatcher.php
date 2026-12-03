<?php

declare(strict_types=1);

namespace App\Services\Reconciliation\Matchers;

use App\Services\Reconciliation\MatchResult;
use App\Services\Reconciliation\ReconciliationRecord;

/**
 * FE-M08 — BlockchainHashMatcher
 *
 * Matches two records by tx_hash in metadata (case-insensitive hex compare).
 *
 * Confidence rules:
 *   1.0  — tx_hash matches AND amounts agree exactly (bccomp === 0)
 *   0.9  — tx_hash matches but amounts differ (possible fee deduction)
 *   null — no match (hash not found, or no match)
 *
 * Primary use case: matching blockchain_deposits to blockchain_payouts
 * and external_statement_lines.
 */
final class BlockchainHashMatcher
{
    private const SCALE = 8;

    /**
     * Extract tx_hash from metadata (case-insensitive).
     */
    private function extractHash(ReconciliationRecord $record): ?string
    {
        $hash = $record->metadata['tx_hash'] ?? null;

        return $hash !== null ? strtolower((string) $hash) : null;
    }

    /**
     * Attempt to match $left against $right by tx_hash.
     */
    public function match(ReconciliationRecord $left, ReconciliationRecord $right): ?MatchResult
    {
        $leftHash  = $this->extractHash($left);
        $rightHash = $this->extractHash($right);

        if ($leftHash === null || $rightHash === null) {
            return null;
        }

        if ($leftHash !== $rightHash) {
            return null;
        }

        $amountsMatch = bccomp($left->amount, $right->amount, self::SCALE) === 0;

        if ($amountsMatch) {
            return new MatchResult(
                matchType:       'blockchain_hash',
                confidenceScore: 1.0,
                evidence:        [$left->sourceRef, $right->sourceRef, 'tx_hash:' . $leftHash],
                leftRef:         $left->sourceRef,
                rightRef:        $right->sourceRef,
                discrepancyNote: null,
            );
        }

        // Hash matches but amounts differ (e.g. fee was deducted on-chain)
        $diff = bcsub($left->amount, $right->amount, self::SCALE);
        $absDiff = str_starts_with($diff, '-') ? substr($diff, 1) : $diff;

        return new MatchResult(
            matchType:       'blockchain_hash',
            confidenceScore: 0.9,
            evidence:        [$left->sourceRef, $right->sourceRef, 'tx_hash:' . $leftHash],
            leftRef:         $left->sourceRef,
            rightRef:        $right->sourceRef,
            discrepancyNote: "tx_hash {$leftHash} matched but amounts differ: {$left->amount} vs {$right->amount} (diff={$absDiff}, possible fee deduction)",
        );
    }

    /**
     * Match a left record against an array of right-side candidates.
     * Returns first confidence=1.0 match; otherwise best available.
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
                return $result;
            }

            if ($bestResult === null || $result->confidenceScore > $bestResult->confidenceScore) {
                $bestResult = $result;
            }
        }

        return $bestResult;
    }
}
