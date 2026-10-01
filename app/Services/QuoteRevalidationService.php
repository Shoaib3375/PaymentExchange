<?php

namespace App\Services;

use App\Exchange\LiquidityRouter;
use App\Models\Quote;
use Illuminate\Support\Facades\Log;

/**
 * QuoteRevalidationService — M6 pre-execution quote safety check.
 *
 * Called by OrderService::createFromQuote() just before submitting an order
 * to the provider. Its job is to ensure the accepted quote is still valid
 * and that the current market rate has not moved materially against the
 * customer since they accepted it.
 *
 * Rules (M6 spec):
 *   1. Never trust quote data from the frontend — always recheck server-side.
 *   2. Never use an expired quote.
 *   3. Revalidate the quote before provider transaction creation.
 *   4. If the rate has moved beyond tolerance, reject the order and return
 *      a RATE_CHANGED error so the customer can see the new quote.
 *
 * Tolerance is read from config('exchange.quote_revalidation.tolerance_percent').
 * Default: 1.0% — if the fresh provider quote is more than 1% below the
 * accepted quote, the order is rejected.
 *
 * Grace period: config('exchange.quote_revalidation.grace_seconds').
 * Default: 0 — no grace period. The quote must still be valid at revalidation time.
 */
class QuoteRevalidationService
{
    // LiquidityRouter is resolved lazily (not via constructor) to break the
    // circular dependency: OrderService → QuoteRevalidationService → LiquidityRouter → OrderService.
    // Injecting it via constructor would force the entire service chain to resolve at boot,
    // exhausting memory before the first request is handled.

    public function __construct() {}

    // ── Public API ────────────────────────────────────────────────────────────

    /**
     * Validate a previously accepted quote is still usable for order creation.
     *
     * Returns a RevalidationResult with:
     *   valid: bool
     *   reason: string|null (why it failed)
     *   code: string|null   (QUOTE_EXPIRED | RATE_CHANGED | PROVIDER_UNAVAILABLE)
     *   fresh_estimate: array|null (fresh quote for RATE_CHANGED responses)
     */
    public function revalidate(Quote $quote): RevalidationResult
    {
        // ── 1. Quote must be accepted ─────────────────────────────────────────
        if (! $quote->isAccepted()) {
            return RevalidationResult::fail(
                'QUOTE_NOT_ACCEPTED',
                "Quote is in status '{$quote->status}' — only accepted quotes can be used for orders.",
            );
        }

        // ── 2. Quote must not be expired (with optional grace) ────────────────
        $graceSeconds = (int) config('exchange.quote_revalidation.grace_seconds', 0);
        $deadline     = $quote->expires_at->addSeconds($graceSeconds);

        if (now()->isAfter($deadline)) {
            Log::info("QuoteRevalidationService: quote #{$quote->id} expired at {$quote->expires_at} (grace {$graceSeconds}s).");
            return RevalidationResult::fail(
                'QUOTE_EXPIRED',
                'This quote has expired. Please request a new quote to proceed.',
            );
        }

        // ── 3. Check provider availability ───────────────────────────────────
        $sellCurrency  = $quote->sellCurrency;
        $buyCurrency   = $quote->buyCurrency;

        if (! $sellCurrency || ! $buyCurrency) {
            return RevalidationResult::fail(
                'QUOTE_INVALID',
                'Quote is missing currency information.',
            );
        }

        // ── 4. Fetch a fresh estimate from the provider ───────────────────────
        // Uses the same QuoteEngine path as the original quote, but without
        // persisting a Quote model (lightweight estimate).
        $freshEstimate = null;

        try {
            /** @var LiquidityRouter $router */
            $router = app(LiquidityRouter::class);
            $freshEstimate = $router->getEstimatedQuote([
                'sell_asset'   => $sellCurrency->code,
                'buy_asset'    => $buyCurrency->code,
                'sell_amount'  => (string) $quote->sell_amount,
                'sell_network' => $quote->sellNetwork?->identifier ?? '',
                'buy_network'  => $quote->buyNetwork?->identifier ?? '',
            ]);
        } catch (\Throwable $e) {
            Log::warning("QuoteRevalidationService: provider estimate failed for quote #{$quote->id} — {$e->getMessage()}");
            // Provider unavailable — don't block the order, but log the warning.
            // The order will proceed with the accepted quote amounts.
            // If the provider is truly down, LiquidityRouter::executeOrder() will
            // fail properly and the order can be retried.
            return RevalidationResult::providerUnavailable(
                "Cannot reach provider for fresh estimate — proceeding with accepted quote.",
            );
        }

        if ($freshEstimate === null) {
            Log::warning("QuoteRevalidationService: no fresh estimate available for quote #{$quote->id}.");
            return RevalidationResult::providerUnavailable(
                "No provider available for fresh rate check — proceeding with accepted quote.",
            );
        }

        // ── 5. Compare fresh rate against accepted quote ──────────────────────
        $acceptedOutput = (string) ($quote->customer_output ?? $quote->buy_amount);
        $freshOutput    = (string) $freshEstimate['estimated_amount'];

        if (bccomp($acceptedOutput, '0', 8) <= 0 || bccomp($freshOutput, '0', 8) <= 0) {
            // Can't compare — proceed with accepted quote
            return RevalidationResult::ok();
        }

        $tolerancePercent = (string) config('exchange.quote_revalidation.tolerance_percent', '1.0');

        // Calculate how far the fresh output has moved from the accepted output.
        // We care about downward movement (less USDT than promised) — that harms
        // the customer. Upward movement is acceptable.
        if (bccomp($freshOutput, $acceptedOutput, 8) >= 0) {
            // Fresh rate is equal or better — always OK
            return RevalidationResult::ok($freshEstimate);
        }

        // Fresh rate is worse — check if it's within tolerance
        $drop = bcsub($acceptedOutput, $freshOutput, 8);   // absolute drop
        $dropPercent = bcmul(
            bcdiv($drop, $acceptedOutput, 10),
            '100',
            4,
        );

        if (bccomp($dropPercent, $tolerancePercent, 4) > 0) {
            Log::info(sprintf(
                'QuoteRevalidationService: quote #%d rate moved %.4f%% (tolerance %.4f%%) — rejecting order.',
                $quote->id,
                (float) $dropPercent,
                (float) $tolerancePercent,
            ));

            return RevalidationResult::rateChanged(
                sprintf(
                    'The exchange rate has moved %.2f%% since your quote. '
                    . 'Accepted: %s %s — Current: %s %s. '
                    . 'Please review the new rate and confirm.',
                    (float) $dropPercent,
                    $acceptedOutput,
                    $buyCurrency->code,
                    $freshOutput,
                    $buyCurrency->code,
                ),
                $freshEstimate,
            );
        }

        // Within tolerance — proceed
        return RevalidationResult::ok($freshEstimate);
    }

    /**
     * Convenience wrapper: throws an InvalidArgumentException when invalid.
     * Used by OrderService::createFromQuote() for inline revalidation.
     *
     * @throws \InvalidArgumentException with structured message when rate changed
     * @throws \InvalidArgumentException when quote expired
     */
    public function revalidateOrFail(Quote $quote): void
    {
        $result = $this->revalidate($quote);

        if (! $result->valid && $result->code !== 'PROVIDER_UNAVAILABLE') {
            throw new \InvalidArgumentException($result->reason, 0);
        }

        // PROVIDER_UNAVAILABLE is a soft failure — we log it but proceed
    }
}

/**
 * Value object for revalidation results.
 */
readonly class RevalidationResult
{
    public function __construct(
        public bool         $valid,
        public ?string      $code,
        public ?string      $reason,
        public ?array       $freshEstimate,
    ) {}

    public static function ok(?array $freshEstimate = null): self
    {
        return new self(true, null, null, $freshEstimate);
    }

    public static function fail(string $code, string $reason): self
    {
        return new self(false, $code, $reason, null);
    }

    public static function rateChanged(string $reason, ?array $freshEstimate = null): self
    {
        return new self(false, 'RATE_CHANGED', $reason, $freshEstimate);
    }

    public static function providerUnavailable(string $reason): self
    {
        // valid = true so the order is not blocked — we just warn
        return new self(true, 'PROVIDER_UNAVAILABLE', $reason, null);
    }
}
