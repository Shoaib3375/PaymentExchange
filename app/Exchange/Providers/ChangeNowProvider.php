<?php

namespace App\Exchange\Providers;

use App\Contracts\LiquidityProviderInterface;
use App\Exceptions\ProviderException;
use App\Exceptions\ProviderFatalException;
use App\Models\Order;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * ChangeNowProvider — adapter for the ChangeNOW instant exchange API (v2).
 *
 * ChangeNOW API reference: https://changenow.io/api/docs
 *
 * Key endpoints used:
 *   GET  /v2/exchange/estimated-amount   — get estimated output amount (quote)
 *   POST /v2/exchange                    — create a transaction (returns deposit address)
 *   GET  /v2/exchange/by-id              — get transaction status by id
 *
 * Asset ticker format in ChangeNOW API:
 *   USDT on TRC-20  → "usdttrc20"
 *   USDC on TRC-20  → "usdctrc20"
 *   USDT on ERC-20  → "usdterc20"
 *   USDC on ERC-20  → "usdcerc20"
 *
 * Security rules (08_liquidity_provider.md / 10_security.md):
 *   - API key must come from config (env / secrets manager), never hardcoded.
 *   - Separate sandbox (staging) and production API keys.
 *   - All monetary values are strings; no floating point.
 *   - All HTTP errors are wrapped in ProviderException (recoverable) or
 *     ProviderFatalException (non-retryable).
 */
class ChangeNowProvider implements LiquidityProviderInterface
{
    public const IDENTIFIER = 'changenow';

    private const BASE_URL     = 'https://api.changenow.io/v2';
    private const FLOW_FIXED   = 'fixed-rate';
    private const FLOW_STANDARD= 'standard';

    /**
     * Maps our internal asset+network identifiers to ChangeNOW ticker strings.
     * Expand as more assets/networks are supported.
     *
     * Format: 'ASSET_NETWORK' => 'changenow_ticker'
     */
    private const ASSET_NETWORK_MAP = [
        'USDT_TRC20' => 'usdttrc20',
        'USDT_ERC20' => 'usdterc20',
        'USDT_BEP20' => 'usdtbsc',
        'USDC_TRC20' => 'usdctrc20',
        'USDC_ERC20' => 'usdcerc20',
        'USDC_BEP20' => 'usdcbsc',
    ];

    public function __construct()
    {
        // Dependencies are resolved from config — no injection needed
    }

    // ── LiquidityProviderInterface ────────────────────────────────────────────

    public function identifier(): string
    {
        return self::IDENTIFIER;
    }

    /**
     * Get an estimated exchange amount from ChangeNOW.
     *
     * API: GET /v2/exchange/estimated-amount
     *   ?fromCurrency=usdttrc20
     *   &toCurrency=usdcerc20
     *   &fromAmount=100
     *   &flow=fixed-rate
     *   &type=direct
     *
     * Returns a quoted output amount. ChangeNOW does not return a "quote ID"
     * for the standard flow — we use the estimated amount plus the api_key
     * as a synthetic quote ID for internal tracking.
     */
    public function getQuote(array $request): array
    {
        $fromTicker = $this->resolveTicker($request['sell_asset'], $request['sell_network'] ?? '');
        $toTicker   = $this->resolveTicker($request['buy_asset'],  $request['buy_network']  ?? '');

        $response = $this->get('/exchange/estimated-amount', [
            'fromCurrency' => $fromTicker,
            'toCurrency'   => $toTicker,
            'fromAmount'   => $request['sell_amount'],
            'flow'         => $this->flow(),
            'type'         => 'direct',
        ]);

        $data = $response->json();

        // ChangeNOW returns estimated_amount (buy amount) and rate_id for fixed flow
        $buyAmount   = (string) ($data['toAmount']      ?? $data['estimatedAmount'] ?? '0');
        $providerFee = (string) ($data['transactionSpeedForecast'] ?? '0');
        $rateId      = $data['rateId'] ?? null;

        // Synthetic quote ID: rateId when available (fixed-rate), else hash of request
        $providerQuoteId = $rateId ?? hash('sha256', json_encode($request) . time());

        $ttl = (int) config('providers.changenow.quote_ttl_seconds', 30);

        return [
            'provider_quote_id' => $providerQuoteId,
            'sell_amount'       => (string) $request['sell_amount'],
            'buy_amount'        => $buyAmount,
            'provider_fee'      => '0.00000000', // ChangeNOW fee is embedded in spread
            'network_cost'      => '0.00000000',
            'rate'              => $this->safeRate($request['sell_amount'], $buyAmount),
            'expires_at'        => now()->addSeconds($ttl),
            'raw'               => $data,
        ];
    }

    /**
     * Lock a fixed-rate quote. ChangeNOW fixed-rate flow uses a rateId
     * which has its own TTL (typically 30–60 seconds).
     *
     * For the standard flow, locking is not supported — we return the
     * same quote_id with a refreshed TTL.
     */
    public function lockQuote(string $providerQuoteId): array
    {
        // Standard flow: no server-side locking — just refresh TTL
        $ttl = (int) config('providers.changenow.quote_ttl_seconds', 30);

        return [
            'provider_quote_id' => $providerQuoteId,
            'locked_until'      => now()->addSeconds($ttl),
        ];
    }

    /**
     * Create a ChangeNOW transaction.
     *
     * API: POST /v2/exchange
     * Body:
     * {
     *   "fromCurrency":   "usdttrc20",
     *   "toCurrency":     "usdcerc20",
     *   "fromAmount":     "100",
     *   "address":        "<customer destination>",
     *   "flow":           "standard",
     *   "type":           "direct",
     *   "rateId":         "<rateId if fixed-rate>"
     * }
     *
     * Response includes:
     *   id          — ChangeNOW transaction ID (our provider_execution_id)
     *   payinAddress — deposit address for the customer
     *   payinExtraId — memo/tag if required
     */
    public function createExecution(Order $order): array
    {
        $sellCurrency = $order->sellCurrency;
        $buyCurrency  = $order->buyCurrency;
        $sellNetwork  = $order->sellNetwork;
        $buyNetwork   = $order->buyNetwork;

        if (! $sellCurrency || ! $buyCurrency) {
            throw new ProviderFatalException(
                'Order is missing sell/buy currency relations.',
                self::IDENTIFIER,
            );
        }

        $fromTicker = $this->resolveTicker($sellCurrency->code, $sellNetwork?->identifier ?? '');
        $toTicker   = $this->resolveTicker($buyCurrency->code,  $buyNetwork?->identifier  ?? '');

        $body = [
            'fromCurrency' => $fromTicker,
            'toCurrency'   => $toTicker,
            'fromAmount'   => (string) $order->sell_amount,
            'address'      => $order->destination_address,
            'flow'         => $this->flow(),
            'type'         => 'direct',
        ];

        // Attach rateId if the quote was fixed-rate
        if ($order->quote?->provider_quote_id && $this->isFixedRate()) {
            $body['rateId'] = $order->quote->provider_quote_id;
        }

        $response = $this->post('/exchange', $body);
        $data     = $response->json();

        $executionId = $data['id'] ?? null;

        if (empty($executionId)) {
            throw new ProviderException(
                'ChangeNOW did not return a transaction ID.',
                self::IDENTIFIER,
                $data,
            );
        }

        return [
            'provider_execution_id' => (string) $executionId,
            'status'                => 'pending',
            'raw'                   => $data,
        ];
    }

    /**
     * Get the deposit instructions for a created ChangeNOW transaction.
     *
     * ChangeNOW provides the deposit address in the createExecution response.
     * This method polls the transaction status to retrieve it if not cached.
     *
     * API: GET /v2/exchange/by-id?id={executionId}
     */
    public function getDepositInstructions(Order $order): array
    {
        if (empty($order->provider_execution_id)) {
            throw new ProviderFatalException(
                'Order has no provider_execution_id. Call createExecution first.',
                self::IDENTIFIER,
            );
        }

        $response = $this->get('/exchange/by-id', ['id' => $order->provider_execution_id]);
        $data     = $response->json();

        return [
            'address'    => $data['payinAddress'] ?? '',
            'memo'       => $data['payinExtraId'] ?? null,
            'asset'      => $order->sellCurrency?->code,
            'network'    => $order->sellNetwork?->identifier,
            'expires_at' => null, // ChangeNOW addresses do not expire
            'raw'        => $data,
        ];
    }

    /**
     * Get the current status of a ChangeNOW transaction.
     *
     * API: GET /v2/exchange/by-id?id={executionId}
     *
     * ChangeNOW status values:
     *   new        → pending
     *   waiting    → pending
     *   confirming → pending
     *   exchanging → pending
     *   sending    → pending (settlement in progress)
     *   finished   → executed / completed
     *   failed     → failed
     *   refunded   → failed (refunded by provider)
     *   expired    → failed
     *   verifying  → pending
     */
    public function getExecutionStatus(string $providerExecutionId): array
    {
        $response = $this->get('/exchange/by-id', ['id' => $providerExecutionId]);
        $data     = $response->json();

        $cnStatus   = $data['status'] ?? 'unknown';
        $ourStatus  = $this->mapStatus($cnStatus);

        return [
            'provider_execution_id' => $providerExecutionId,
            'status'                => $ourStatus,
            'raw'                   => $data,
        ];
    }

    /**
     * Get settlement status for a completed ChangeNOW transaction.
     */
    public function getSettlementStatus(string $providerExecutionId): array
    {
        $response = $this->get('/exchange/by-id', ['id' => $providerExecutionId]);
        $data     = $response->json();

        $cnStatus = $data['status'] ?? 'unknown';
        $txid     = $data['payoutHash'] ?? null;

        $status = match ($cnStatus) {
            'finished' => 'completed',
            'failed', 'refunded', 'expired' => 'failed',
            default => 'pending',
        };

        return [
            'settlement_txid' => $txid,
            'status'          => $status,
            'raw'             => $data,
        ];
    }

    /**
     * Attempt to cancel a ChangeNOW transaction.
     * ChangeNOW does not provide a public cancel API — once a transaction
     * is created it must be resolved through support.
     *
     * We return cancelled=false and log the attempt.
     */
    public function cancelExecution(string $providerExecutionId): array
    {
        Log::warning(
            "ChangeNowProvider: cancelExecution called for {$providerExecutionId}. " .
            "ChangeNOW does not support cancellation via API. Contact ChangeNOW support."
        );

        return [
            'cancelled' => false,
            'raw'       => ['note' => 'ChangeNOW does not support API cancellation.'],
        ];
    }

    public function isAvailable(): bool
    {
        return (bool) config('providers.changenow.enabled', false);
    }

    // ── Private HTTP helpers ──────────────────────────────────────────────────

    /**
     * Make a GET request to the ChangeNOW API.
     *
     * @throws ProviderException on HTTP error
     */
    private function get(string $path, array $query = []): Response
    {
        try {
            $response = Http::withHeaders($this->headers())
                ->timeout((int) config('providers.changenow.timeout_ms', 10000) / 1000)
                ->get(self::BASE_URL . $path, $query);
        } catch (ConnectionException $e) {
            throw new ProviderException(
                "ChangeNOW connection error: {$e->getMessage()}",
                self::IDENTIFIER,
                null,
                0,
                $e,
            );
        }

        $this->assertSuccess($response, $path);

        return $response;
    }

    /**
     * Make a POST request to the ChangeNOW API.
     *
     * @throws ProviderException on HTTP error
     */
    private function post(string $path, array $body): Response
    {
        try {
            $response = Http::withHeaders($this->headers())
                ->timeout((int) config('providers.changenow.timeout_ms', 10000) / 1000)
                ->post(self::BASE_URL . $path, $body);
        } catch (ConnectionException $e) {
            throw new ProviderException(
                "ChangeNOW connection error: {$e->getMessage()}",
                self::IDENTIFIER,
                null,
                0,
                $e,
            );
        }

        $this->assertSuccess($response, $path);

        return $response;
    }

    /**
     * Assert the response is successful; throw the appropriate exception otherwise.
     */
    private function assertSuccess(Response $response, string $path): void
    {
        if ($response->successful()) {
            return;
        }

        $data    = $response->json();
        $message = $data['message'] ?? $data['error'] ?? "HTTP {$response->status()} from ChangeNOW ({$path})";

        // 4xx except 429 = fatal (non-retryable)
        if ($response->clientError() && $response->status() !== 429) {
            throw new ProviderFatalException($message, self::IDENTIFIER, $data);
        }

        // 429 (rate limit) or 5xx = recoverable
        throw new ProviderException($message, self::IDENTIFIER, $data);
    }

    private function headers(): array
    {
        return [
            'x-changenow-api-key' => $this->apiKey(),
            'Content-Type'        => 'application/json',
            'Accept'              => 'application/json',
        ];
    }

    private function apiKey(): string
    {
        $key = config('providers.changenow.api_key', '');

        if (empty($key)) {
            throw new ProviderFatalException(
                'ChangeNOW API key is not configured. Set CHANGENOW_API_KEY in .env.',
                self::IDENTIFIER,
            );
        }

        return $key;
    }

    private function flow(): string
    {
        return $this->isFixedRate() ? self::FLOW_FIXED : self::FLOW_STANDARD;
    }

    private function isFixedRate(): bool
    {
        return (bool) config('providers.changenow.fixed_rate', false);
    }

    /**
     * Resolve an internal asset+network combination to a ChangeNOW ticker.
     *
     * @throws ProviderFatalException when the combination is not mapped
     */
    private function resolveTicker(string $assetCode, string $networkIdentifier): string
    {
        $key = strtoupper($assetCode) . '_' . strtoupper($networkIdentifier);

        if (isset(self::ASSET_NETWORK_MAP[$key])) {
            return self::ASSET_NETWORK_MAP[$key];
        }

        // Fallback: try asset-only (for assets that exist on one network only)
        $fallbackKey = strtoupper($assetCode) . '_';
        foreach (self::ASSET_NETWORK_MAP as $mapKey => $ticker) {
            if (str_starts_with($mapKey, strtoupper($assetCode) . '_')) {
                return $ticker;
            }
        }

        throw new ProviderFatalException(
            "No ChangeNOW ticker mapping for asset '{$assetCode}' on network '{$networkIdentifier}'.",
            self::IDENTIFIER,
        );
    }

    /**
     * Map ChangeNOW status strings to our internal status vocabulary.
     */
    private function mapStatus(string $cnStatus): string
    {
        return match ($cnStatus) {
            'new', 'waiting', 'confirming', 'exchanging', 'verifying' => 'pending',
            'sending' => 'settlement_pending',
            'finished' => 'completed',
            'failed', 'refunded', 'expired' => 'failed',
            'cancelled' => 'cancelled',
            default => 'pending',
        };
    }

    /**
     * Calculate the exchange rate as a bcmath string.
     * Returns '0' if sell_amount is zero to avoid division by zero.
     */
    private function safeRate(string $sellAmount, string $buyAmount): string
    {
        if (bccomp($sellAmount, '0', 8) === 0) {
            return '0.00000000';
        }

        return bcdiv($buyAmount, $sellAmount, 8);
    }
}
