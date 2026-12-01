<?php

declare(strict_types=1);

namespace App\Services\Reconciliation\Matchers;

use App\Services\Reconciliation\MatchResult;
use App\Services\Reconciliation\ReconciliationRecord;

/**
 * FE-M08 — AmountTimeWindowMatcher
 *
 * Fuzzy matcher that uses:
 *   - Amount within X% of each other (configurable tolerance)
 *   - Timestamp within Y minutes (configurable window)
 *
 * Config keys (defaults fall back to config/fintech.php values):
 *   fintech.reconciliation.amount_tolerance_pct   (default '0.0000')
 *   fintech.reconciliation.time_window_minutes    (default 0 = disabled)
 *
 * Confidence formula (per design):
 *   base = 1.0 - (amount_diff_pct / tolerance_pct) * 0.3
 *   capped at max 0.95 (never 1.0 — always requires human review)
 *   minimum 0.5 when within tolerance
 *
 * NEVER returns confidence=1.0 — that belongs to exact matchers.
 * All fuzzy matches require human review.
 *
 * BCMath is used for ALL amount comparisons — no floats for money.
 * The confidence SCORE itself is a PHP float (not money).
 */
final class AmountTimeWindowMatcher
{
    private const SCALE       = 8;
    private const MAX_CONF    = 0.95;
    private const MIN_CONF    = 0.50;

    public function __construct(
        private readonly string $tolerancePct    = '0.0000',
        private readonly int    $windowMinutes   = 0,
    ) {}

    /**
     * Build an instance from application config.
     */
    public static function fromConfig(): self
    {
        return new self(
            tolerancePct:  (string) config('fintech.reconciliation.amount_tolerance_pct', '0.0000'),
            windowMinutes: (int)    config('fintech.reconciliation.time_window_minutes', 0),
        );
    }

    /**
     * Attempt to match $left against $right using fuzzy amount + time window.
     * Returns null when outside tolerance or time window.
     */
    public function match(ReconciliationRecord $left, ReconciliationRecord $right): ?MatchResult
    {
        // asset_code must agree — fuzzy matching across assets makes no sense
        if ($left->assetCode !== $right->assetCode) {
            return null;
        }

        // If tolerance is exactly 0 and time window is 0, this matcher does nothing useful
        if (bccomp($this->tolerancePct, '0', self::SCALE) === 0 && $this->windowMinutes === 0) {
            return null;
        }

        // ── Amount check (BCMath) ─────────────────────────────────────────────
        // Calculate percentage difference: abs(left - right) / max(left, right) * 100
        $diff = bcsub($left->amount, $right->amount, self::SCALE);
        $absDiff = str_starts_with($diff, '-') ? substr($diff, 1) : $diff;

        // Use the larger amount as denominator to get a conservative pct
        $denominator = bccomp($left->amount, $right->amount, self::SCALE) >= 0
            ? $left->amount
            : $right->amount;

        // Guard against division by zero
        if (bccomp($denominator, '0', self::SCALE) === 0) {
            // Both amounts are zero — exact match
            $diffPct = '0';
        } else {
            // pct = (absDiff / denominator) * 100  — use scale 12 for intermediate
            $diffPct = bcdiv(bcmul($absDiff, '100', 12), $denominator, 12);
        }

        // Check amount tolerance
        if (bccomp($this->tolerancePct, '0', 8) > 0) {
            if (bccomp($diffPct, $this->tolerancePct, 8) > 0) {
                return null; // outside amount tolerance
            }
        } else {
            // No tolerance: amounts must be exact for time-window match to proceed
            if (bccomp($absDiff, '0', self::SCALE) !== 0) {
                return null;
            }
        }

        // ── Time window check ─────────────────────────────────────────────────
        if ($this->windowMinutes > 0) {
            $timeDiffMinutes = abs($left->timestamp->diffInMinutes($right->timestamp));
            if ($timeDiffMinutes > $this->windowMinutes) {
                return null; // outside time window
            }
        }

        // ── Confidence formula ────────────────────────────────────────────────
        // confidence = 1.0 - (diffPct / tolerancePct) * 0.3
        // If tolerancePct is 0, we can't divide; treat as exact (but cap at MAX_CONF)
        if (bccomp($this->tolerancePct, '0', 8) === 0) {
            $confidence = self::MAX_CONF;
        } else {
            // Use float for confidence calculation only (not money)
            $diffPctFloat  = (float) $diffPct;
            $tolPctFloat   = (float) $this->tolerancePct;
            $confidence    = 1.0 - ($diffPctFloat / $tolPctFloat) * 0.3;
            $confidence    = min(self::MAX_CONF, max(self::MIN_CONF, $confidence));
        }

        $note = sprintf(
            'Fuzzy match: amount diff=%s%% (tolerance=%s%%), time diff=%d min (window=%d min)',
            round((float) $diffPct, 6),
            $this->tolerancePct,
            $this->windowMinutes > 0 ? abs($left->timestamp->diffInMinutes($right->timestamp)) : 0,
            $this->windowMinutes,
        );

        return new MatchResult(
            matchType:       'amount_time_window',
            confidenceScore: $confidence,
            evidence:        [$left->sourceRef, $right->sourceRef],
            leftRef:         $left->sourceRef,
            rightRef:        $right->sourceRef,
            discrepancyNote: $note,
        );
    }

    /**
     * Match a left record against an array of right-side candidates.
     * Returns the highest-confidence result found.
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

            if ($bestResult === null || $result->confidenceScore > $bestResult->confidenceScore) {
                $bestResult = $result;
            }
        }

        return $bestResult;
    }
}
