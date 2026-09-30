<?php

namespace App\Http\Controllers\Api;

use App\Exchange\QuoteEngine;
use App\Models\Currency;
use App\Models\Network;
use App\Models\Quote;
use App\Services\QuoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * SwapQuoteController
 *
 * Provides a single aggregated quote endpoint that fans out to all enabled
 * providers concurrently and returns the single best executable quote.
 *
 * This is the M5 public-facing endpoint described in the spec:
 *
 *   GET /v1/swap/quote
 *   POST /v1/swap/quote
 *
 * Both GET (for browser caching / link-sharing) and POST (for JSON body) are
 * supported. POST takes precedence when both query string and body are present.
 *
 * Response shape:
 * {
 *   "quote_id":      "internal-uuid",
 *   "provider":      "changelly",
 *   "from_currency": "BTC",
 *   "to_currency":   "USDT",
 *   "from_network":  "BTC",
 *   "to_network":    "TRC20",
 *   "from_amount":   "1.00000000",
 *   "to_amount":     "79850.00000000",    ← gross provider output
 *   "customer_output":"79452.25000000",   ← net output after all fees
 *   "provider_fee":  "0.00000000",
 *   "network_fee":   "0.00000000",
 *   "platform_fee":  "397.75000000",
 *   "rate":          "79452.25000000",    ← effective rate (customer_output / from_amount)
 *   "rate_type":     "floating",
 *   "expires_at":    "2026-09-29T23:40:00Z",
 *   "executable":    true
 * }
 *
 * The customer sees ONE quote. Provider selection is transparent to them.
 *
 * Security:
 *   - No API key or provider-specific detail is exposed.
 *   - Results are cached 15 seconds by pair+amount so the same customer
 *     hammering the wizard doesn't hammer the provider APIs.
 *   - Auth is optional — unauthenticated callers get an estimate-only response
 *     (quote_id is null, quote is not persisted). Authenticated users get a
 *     persisted Quote that can be accepted and converted to an Order.
 */
class SwapQuoteController
{
    private const ESTIMATE_CACHE_TTL = 15;   // seconds — for unauthenticated/preview calls
    private const AUTH_CACHE_TTL     = 5;    // seconds — shorter cache for authenticated quotes

    public function __construct(
        private readonly QuoteEngine  $quoteEngine,
        private readonly QuoteService $quoteService,
    ) {}

    /**
     * GET /v1/swap/quote
     *
     * Public estimate — no authentication required, no Quote row created.
     * Useful for the pricing wizard before the user logs in.
     */
    public function estimate(Request $request): JsonResponse
    {
        $params = $this->validateParams($request);

        if ($params instanceof JsonResponse) {
            return $params;
        }

        $cacheKey = 'swap.quote.estimate.' . md5(implode('|', [
            $params['from_currency'],
            $params['from_network'],
            $params['to_currency'],
            $params['to_network'],
            $params['amount'],
        ]));

        $result = Cache::remember($cacheKey, self::ESTIMATE_CACHE_TTL, function () use ($params) {
            return $this->quoteEngine->getEstimate([
                'sell_asset'   => $params['from_currency'],
                'buy_asset'    => $params['to_currency'],
                'sell_amount'  => $params['amount'],
                'sell_network' => $params['from_network'],
                'buy_network'  => $params['to_network'],
            ]);
        });

        if ($result === null) {
            return response()->json([
                'code'    => 'NO_QUOTE_AVAILABLE',
                'message' => 'No liquidity provider could quote this pair at this time. Please try again.',
            ], 503);
        }

        return response()->json([
            'quote_id'        => null,
            'provider'        => null,   // not disclosed on unauthenticated estimates
            'from_currency'   => strtoupper($params['from_currency']),
            'to_currency'     => strtoupper($params['to_currency']),
            'from_network'    => strtoupper($params['from_network']),
            'to_network'      => strtoupper($params['to_network']),
            'from_amount'     => $result['from_amount'],
            'to_amount'       => $result['to_amount'],
            'customer_output' => $result['customer_output'],
            'provider_fee'    => null,
            'network_fee'     => null,
            'platform_fee'    => null,
            'rate'            => $result['rate'],
            'rate_type'       => 'floating',
            'expires_at'      => null,
            'executable'      => false,
            'authenticated'   => false,
        ]);
    }

    /**
     * POST /v1/swap/quote   (authenticated)
     *
     * Creates a persisted Quote via QuoteService and returns the full
     * normalized breakdown. The returned quote_id can be accepted immediately.
     *
     * Delegates to the existing QuoteService::requestQuote() pipeline so that
     * all existing validation (jurisdiction, network support, min amounts) is
     * applied exactly as before.
     */
    public function store(Request $request): JsonResponse
    {
        $params = $this->validateParams($request);

        if ($params instanceof JsonResponse) {
            return $params;
        }

        $data = [
            'sell_asset'   => $params['from_currency'],
            'buy_asset'    => $params['to_currency'],
            'sell_amount'  => $params['amount'],
            'sell_network' => $params['from_network'] ?: null,
            'buy_network'  => $params['to_network']   ?: null,
        ];

        try {
            $quote = $this->quoteService->requestQuote($request->user(), $data);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'code'    => 'QUOTE_INVALID',
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error("SwapQuoteController: unexpected error — {$e->getMessage()}");
            return response()->json([
                'code'    => 'INTERNAL_ERROR',
                'message' => 'An unexpected error occurred. Please try again.',
            ], 500);
        }

        return response()->json(
            $this->formatQuote($quote),
            201,
        );
    }

    /**
     * GET /v1/swap/quote/{uuid}   (authenticated)
     *
     * Retrieve a previously created quote by its public UUID.
     */
    public function show(Request $request, Quote $quote): JsonResponse
    {
        if ($quote->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $quote->load(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork']);

        return response()->json($this->formatQuote($quote));
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Validate and normalize incoming request parameters.
     * Accepts both query string (GET) and JSON body (POST).
     *
     * @return array{from_currency: string, to_currency: string, from_network: string, to_network: string, amount: string}|JsonResponse
     */
    private function validateParams(Request $request): array|JsonResponse
    {
        $validated = $request->validate([
            'from_currency' => ['required', 'string', 'max:30'],
            'to_currency'   => ['required', 'string', 'max:30'],
            'from_network'  => ['nullable', 'string', 'max:20'],
            'to_network'    => ['nullable', 'string', 'max:20'],
            'amount'        => ['required', 'numeric', 'gt:0'],
        ]);

        return [
            'from_currency' => strtoupper(trim($validated['from_currency'])),
            'to_currency'   => strtoupper(trim($validated['to_currency'])),
            'from_network'  => strtoupper(trim($validated['from_network'] ?? '')),
            'to_network'    => strtoupper(trim($validated['to_network']   ?? '')),
            'amount'        => (string) $validated['amount'],
        ];
    }

    /**
     * Format a persisted Quote model into the M5 normalized response shape.
     */
    private function formatQuote(Quote $quote): array
    {
        $quote->loadMissing(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork']);

        $customerOutput = $quote->customer_output ?? $quote->buy_amount;
        $platformFee    = $quote->platform_fee    ?? '0.00000000';
        $toAmount       = $quote->best_provider_raw_output ?? $quote->buy_amount;

        // Effective rate: what the customer actually gets per unit sent
        $effectiveRate = bccomp((string) $quote->sell_amount, '0', 8) > 0
            ? bcdiv((string) $customerOutput, (string) $quote->sell_amount, 8)
            : (string) $quote->rate;

        return [
            'quote_id'        => $quote->uuid,
            'provider'        => $quote->selected_provider_identifier,
            'from_currency'   => $quote->sellCurrency?->code,
            'to_currency'     => $quote->buyCurrency?->code,
            'from_network'    => $quote->sellNetwork?->identifier,
            'to_network'      => $quote->buyNetwork?->identifier,
            'from_amount'     => (string) $quote->sell_amount,
            'to_amount'       => (string) $toAmount,
            'customer_output' => (string) $customerOutput,
            'provider_fee'    => (string) $quote->provider_fee,
            'network_fee'     => (string) $quote->network_cost,
            'platform_fee'    => (string) $platformFee,
            'rate'            => $effectiveRate,
            'rate_type'       => 'floating',
            'expires_at'      => $quote->expires_at?->toIso8601String(),
            'expires_in'      => $quote->secondsUntilExpiry(),
            'executable'      => $quote->isValid(),
            'status'          => $quote->status,
            'providers_tried' => $quote->providers_tried,
            'authenticated'   => true,
        ];
    }
}
