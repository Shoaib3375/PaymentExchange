<?php

declare(strict_types=1);

namespace App\Services\Reconciliation;

use App\Services\Reconciliation\Matchers\AmountTimeWindowMatcher;
use App\Services\Reconciliation\Matchers\BlockchainHashMatcher;
use App\Services\Reconciliation\Matchers\ExactMatcher;
use App\Services\Reconciliation\Matchers\ProviderReferenceMatcher;

/**
 * FE-M08 — ReconciliationMatcher
 *
 * Orchestrates four matching strategies in priority order:
 *
 *   1. ExactMatcher          — (source_ref + amount + asset_code)         → 1.0
 *   2. ProviderReferenceMatcher — by metadata.provider_reference          → 1.0 / 0.8
 *   3. BlockchainHashMatcher   — by metadata.tx_hash                      → 1.0 / 0.9
 *   4. AmountTimeWindowMatcher — fuzzy amount + timestamp within window   → 0.5–0.95
 *
 * Rules:
 *   - First strategy returning confidence=1.0 wins; records are removed from pool.
 *   - confidence < 1.0 → result MUST NOT be auto-posted; creates a case for review.
 *   - Records not matched by any strategy → MatchResult(matchType='unmatched', confidence=0.0).
 *
 * Also provides matchBatch() for one-to-many / many-to-one settlement matching.
 */
final class ReconciliationMatcher
{
    public function __construct(
        private readonly ExactMatcher             $exactMatcher,
        private readonly ProviderReferenceMatcher $providerReferenceMatcher,
        private readonly BlockchainHashMatcher    $blockchainHashMatcher,
        private readonly AmountTimeWindowMatcher  $amountTimeWindowMatcher,
    ) {}

    /**
     * Build with default strategy instances.
     */
    public static function make(): self
    {
        return new self(
            exactMatcher:             new ExactMatcher(),
            providerReferenceMatcher: new ProviderReferenceMatcher(),
            blockchainHashMatcher:    new BlockchainHashMatcher(),
            amountTimeWindowMatcher:  AmountTimeWindowMatcher::fromConfig(),
        );
    }

    /**
     * Match two arrays of records against each other.
     *
     * Strategies are tried in order. When a strategy returns confidence=1.0,
     * both records are removed from the unmatched pool. Lower-confidence
     * results are kept but do NOT remove records from the pool (another
     * strategy may still find a 1.0 match).
     *
     * @param  ReconciliationRecord[]  $internal  Left side (source of truth)
     * @param  ReconciliationRecord[]  $external  Right side (statement / provider)
     * @return MatchResult[]
     */
    public function match(array $internal, array $external): array
    {
        $results         = [];
        $unmatchedLeft   = $internal;
        $unmatchedRight  = $external;
        $matchedLeftRefs = [];
        $matchedRightRefs = [];

        // Strategy 1: Exact match
        [$results, $matchedLeftRefs, $matchedRightRefs] = $this->applyStrategy(
            fn ($l, $r) => $this->exactMatcher->match($l, $r),
            $unmatchedLeft,
            $unmatchedRight,
            $results,
            $matchedLeftRefs,
            $matchedRightRefs,
            requirePerfect: true,
        );
        $unmatchedLeft  = $this->filterUnmatched($unmatchedLeft, $matchedLeftRefs);
        $unmatchedRight = $this->filterUnmatched($unmatchedRight, $matchedRightRefs);

        // Strategy 2: Provider reference match
        [$results, $matchedLeftRefs, $matchedRightRefs] = $this->applyStrategy(
            fn ($l, $r) => $this->providerReferenceMatcher->match($l, $r),
            $unmatchedLeft,
            $unmatchedRight,
            $results,
            $matchedLeftRefs,
            $matchedRightRefs,
            requirePerfect: true,
        );
        $unmatchedLeft  = $this->filterUnmatched($unmatchedLeft, $matchedLeftRefs);
        $unmatchedRight = $this->filterUnmatched($unmatchedRight, $matchedRightRefs);

        // Strategy 3: Blockchain hash match
        [$results, $matchedLeftRefs, $matchedRightRefs] = $this->applyStrategy(
            fn ($l, $r) => $this->blockchainHashMatcher->match($l, $r),
            $unmatchedLeft,
            $unmatchedRight,
            $results,
            $matchedLeftRefs,
            $matchedRightRefs,
            requirePerfect: true,
        );
        $unmatchedLeft  = $this->filterUnmatched($unmatchedLeft, $matchedLeftRefs);
        $unmatchedRight = $this->filterUnmatched($unmatchedRight, $matchedRightRefs);

        // Strategy 4: Amount + time window (fuzzy — never removes from pool)
        // These create review cases; exact strategies already ran on what's left.
        foreach ($unmatchedLeft as $left) {
            $result = $this->amountTimeWindowMatcher->matchAgainst($left, $unmatchedRight);
            if ($result !== null) {
                // Fuzzy: include in results but do NOT mark as matched (requires review)
                $results[] = $result;
            }
        }

        // Remaining unmatched left-side records
        foreach ($unmatchedLeft as $left) {
            $alreadyFuzzyMatched = false;
            foreach ($results as $r) {
                if ($r->leftRef === $left->sourceRef && $r->matchType === 'amount_time_window') {
                    $alreadyFuzzyMatched = true;
                    break;
                }
            }

            if (! $alreadyFuzzyMatched) {
                $results[] = new MatchResult(
                    matchType:       'unmatched',
                    confidenceScore: 0.0,
                    evidence:        [$left->sourceRef],
                    leftRef:         $left->sourceRef,
                    rightRef:        null,
                    discrepancyNote: "No match found for {$left->source}:{$left->sourceRef} ({$left->assetCode} {$left->amount})",
                );
            }
        }

        // Remaining unmatched right-side records
        foreach ($unmatchedRight as $right) {
            $results[] = new MatchResult(
                matchType:       'unmatched',
                confidenceScore: 0.0,
                evidence:        [$right->sourceRef],
                leftRef:         null,
                rightRef:        $right->sourceRef,
                discrepancyNote: "No match found for {$right->source}:{$right->sourceRef} ({$right->assetCode} {$right->amount})",
            );
        }

        return $results;
    }

    /**
     * Many-to-one / one-to-many batch matching.
     *
     * Groups records by asset_code, sums amounts within each group,
     * then attempts an exact amount comparison between the totals.
     *
     * Confidence: 1.0 only when totals match exactly (BCMath).
     *
     * Used for: bank batch settlement where one bank credit covers multiple user deposits.
     *
     * @param  ReconciliationRecord[]  $internal
     * @param  ReconciliationRecord[]  $external
     * @return MatchResult[]  One result per asset_code group
     */
    public function matchBatch(array $internal, array $external): array
    {
        $results = [];

        // Group by asset_code
        $internalByAsset = $this->groupByAsset($internal);
        $externalByAsset = $this->groupByAsset($external);

        $allAssets = array_unique(array_merge(
            array_keys($internalByAsset),
            array_keys($externalByAsset),
        ));

        foreach ($allAssets as $assetCode) {
            $internalRecords = $internalByAsset[$assetCode] ?? [];
            $externalRecords = $externalByAsset[$assetCode] ?? [];

            $internalTotal = $this->sumAmounts($internalRecords);
            $externalTotal = $this->sumAmounts($externalRecords);

            $internalRefs = array_map(fn ($r) => $r->sourceRef, $internalRecords);
            $externalRefs = array_map(fn ($r) => $r->sourceRef, $externalRecords);

            if (bccomp($internalTotal, $externalTotal, 8) === 0) {
                $results[] = new MatchResult(
                    matchType:       'batch_exact',
                    confidenceScore: 1.0,
                    evidence:        array_merge($internalRefs, $externalRefs),
                    leftRef:         implode(',', $internalRefs),
                    rightRef:        implode(',', $externalRefs),
                    discrepancyNote: null,
                );
            } else {
                $diff = bcsub($internalTotal, $externalTotal, 8);
                $results[] = new MatchResult(
                    matchType:       'unmatched',
                    confidenceScore: 0.0,
                    evidence:        array_merge($internalRefs, $externalRefs),
                    leftRef:         implode(',', $internalRefs),
                    rightRef:        implode(',', $externalRefs),
                    discrepancyNote: "Batch {$assetCode}: internal_total={$internalTotal} external_total={$externalTotal} diff={$diff}",
                );
            }
        }

        return $results;
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Apply a matching function across all left×right pairs.
     * When requirePerfect=true, only confidence=1.0 results cause removal from pool.
     *
     * @return array{0: MatchResult[], 1: string[], 2: string[]}
     */
    private function applyStrategy(
        callable $matchFn,
        array $leftRecords,
        array $rightRecords,
        array $existingResults,
        array $matchedLeftRefs,
        array $matchedRightRefs,
        bool $requirePerfect = true,
    ): array {
        foreach ($leftRecords as $left) {
            if (in_array($left->sourceRef, $matchedLeftRefs, true)) {
                continue;
            }

            foreach ($rightRecords as $right) {
                if (in_array($right->sourceRef, $matchedRightRefs, true)) {
                    continue;
                }

                $result = $matchFn($left, $right);
                if ($result === null) {
                    continue;
                }

                $existingResults[] = $result;

                if (! $requirePerfect || $result->confidenceScore >= 1.0) {
                    $matchedLeftRefs[]  = $left->sourceRef;
                    $matchedRightRefs[] = $right->sourceRef;
                    break; // found a match for this left record
                }
            }
        }

        return [$existingResults, $matchedLeftRefs, $matchedRightRefs];
    }

    /**
     * Filter out records whose source_ref is in the matched set.
     *
     * @param  ReconciliationRecord[]  $records
     * @param  string[]                $matchedRefs
     * @return ReconciliationRecord[]
     */
    private function filterUnmatched(array $records, array $matchedRefs): array
    {
        return array_values(array_filter(
            $records,
            fn (ReconciliationRecord $r) => ! in_array($r->sourceRef, $matchedRefs, true),
        ));
    }

    /**
     * Group records by asset_code.
     *
     * @param  ReconciliationRecord[]  $records
     * @return array<string, ReconciliationRecord[]>
     */
    private function groupByAsset(array $records): array
    {
        $grouped = [];
        foreach ($records as $record) {
            $grouped[$record->assetCode][] = $record;
        }
        return $grouped;
    }

    /**
     * Sum amounts of a set of records using BCMath.
     *
     * @param  ReconciliationRecord[]  $records
     */
    private function sumAmounts(array $records): string
    {
        $total = '0';
        foreach ($records as $record) {
            $total = bcadd($total, $record->amount, 8);
        }
        return $total;
    }
}
