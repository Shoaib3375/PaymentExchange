<?php

namespace App\Exchange\Providers;

use App\Contracts\LiquidityProviderInterface;
use App\DTOs\ProviderResponse;
use App\Exceptions\ProviderException;
use App\Exceptions\ProviderFatalException;
use App\Exceptions\ProviderLookupNotSupportedException;
use App\Models\Order;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * SimpleSwapProvider — adapter for the SimpleSwap Exchange API v3.
 *
 * Official API spec: https://api.simpleswap.io/v3/ (Swagger UI embedded)
 *
 * Authentication: `x-api-key` header + `api_key` query param on all requests.
 *
 * Key endpoints (base: https://api.simpleswap.io/v3):
 *   GET  /v3/estimates?tickerFrom=&networkFrom=&tickerTo=&networkTo=&amount=&fixed=false
 *     → estimated output (getQuote)
 *   GET  /v3/ranges?tickerFrom=&networkFrom=&tickerTo=&networkTo=&fixed=false
 *     → min/max amounts for validation
 *   POST /v3/exchanges
 *     → create exchange (createExecution + getDepositInstructions)
 *     → required body: tickerFrom, networkFrom, tickerTo, networkTo, amount,
 *                       addressTo, userRefundAddress (required!)
 *   GET  /v3/exchanges/{publicId}
 *     → exchange status + payout txid (getExecutionStatus + getSettlementStatus)
 *     → Response fields: id, status, addressFrom, extraIdFrom, txFrom, txTo,
 *                        amountFrom, amountTo, expectedAmount
 *
 * Exchange status lifecycle:
 *   waiting → confirming → exchanging → sending → finished | failed | refunded | expired
 *
 * Security rules (instruction §22):
 *   - API key from .env / secrets manager only. Never logged.
 *   - Never hardcoded.
 */
class SimpleSwapProvider implements LiquidityProviderInterface
{
    public const IDENTIFIER = 'simpleswap';

    private const BASE_URL = 'https://api.simpleswap.io/v3';

    // ── LiquidityProviderInterface ────────────────────────────────────────────

    public function identifier(): string
    {
        return self::IDENTIFIER;
    }

    /**
     * Get an estimated exchange amount from SimpleSwap.
     *
     * GET /v3/estimates
     * Params: tickerFrom, networkFrom, tickerTo, networkTo, amount, fixed
     * Response: { result: { estimatedAmount, rateId, validUntil } }
     */
    public function getQuote(array $request): array
    {
        [$fromTicker, $fromNetwork] = $this->parseAsset($request['sell_asset'], $request['sell_network'] ?? '');
        [$toTicker,   $toNetwork]   = $this->parseAsset($request['buy_asset'],  $request['buy_network']  ?? '');

        $params = [
            'tickerFrom'  => $fromTicker,
            'networkFrom' => $fromNetwork ?: $fromTicker,  // SimpleSwap uses ticker as network for base assets
            'tickerTo'    => $toTicker,
            'networkTo'   => $toNetwork ?: $toTicker,
            'amount'      => (string) $request['sell_amount'],
            'fixed'       => 'false',
        ];

        $response = $this->get('/estimates', $params);
        $result   = $response->json('result');

        $buyAmount = is_array($result) ? ($result['estimatedAmount'] ?? null) : null;

        if ($buyAmount === null || !is_numeric($buyAmount) || bccomp((string) $buyAmount, '0', 8) <= 0) {
            throw new ProviderException(
                'SimpleSwap did not return a valid estimated amount.',
                self::IDENTIFIER,
                is_array($result) ? $result : ['raw' => $result],
            );
        }

        $ttl = (int) config('providers.simpleswap.quote_ttl_seconds', 30);

        // SimpleSwap has no server-side quote ID for floating estimates — generate synthetic
        $providerQuoteId = hash('sha256', json_encode([
            'from'    => "{$fromTicker}:{$fromNetwork}",
            'to'      => "{$toTicker}:{$toNetwork}",
            'amount'  => $request['sell_amount'],
            'ts'      => time(),
        ]));

        // True market rate: query with amount=1 so display shows e.g. "1 ETH = 763 0G"
        $marketRate = $this->fetchMarketRate($params, $request['sell_amount'], (string) $buyAmount);

        return [
            'provider_quote_id' => $providerQuoteId,
            'sell_amount'       => (string) $request['sell_amount'],
            'buy_amount'        => (string) $buyAmount,
            'provider_fee'      => '0.00000000',  // embedded in spread
            'network_cost'      => '0.00000000',
            'rate'              => $marketRate,
            'expires_at'        => now()->addSeconds($ttl),
            'raw'               => is_array($result) ? $result : [],
        ];
    }

    /**
     * SimpleSwap floating-rate has no server-side quote locking.
     * Returns same quote ID with refreshed TTL.
     */
    public function lockQuote(string $providerQuoteId): array
    {
        $ttl = (int) config('providers.simpleswap.quote_ttl_seconds', 30);

        return [
            'provider_quote_id' => $providerQuoteId,
            'locked_until'      => now()->addSeconds($ttl),
        ];
    }

    /**
     * Create a SimpleSwap exchange.
     *
     * POST /v3/exchanges
     * Required body: tickerFrom, networkFrom, tickerTo, networkTo, amount,
     *                addressTo, userRefundAddress
     *
     * Response: ExchangeDto — id, addressFrom, extraIdFrom, status, ...
     */
    public function createExecution(Order $order): array
    {
        $sellCurrency = $order->sellCurrency;
        $buyCurrency  = $order->buyCurrency;

        if (! $sellCurrency || ! $buyCurrency) {
            throw new ProviderFatalException(
                'Order is missing sell/buy currency relations.',
                self::IDENTIFIER,
            );
        }

        [$fromTicker, $fromNetwork] = $this->parseAsset(
            $sellCurrency->code, $order->sellNetwork?->identifier ?? ''
        );
        [$toTicker, $toNetwork] = $this->parseAsset(
            $buyCurrency->code, $order->buyNetwork?->identifier ?? ''
        );

        $body = [
            'tickerFrom'  => $fromTicker,
            'networkFrom' => $fromNetwork ?: $fromTicker,
            'tickerTo'    => $toTicker,
            'networkTo'   => $toNetwork ?: $toTicker,
            'amount'      => (string) $order->sell_amount,
            'addressTo'   => $order->destination_address,
            'fixed'       => false,
        ];

        // userRefundAddress must match the SELL asset address format.
        // We don't collect the user's sell-asset address at order time,
        // so we leave it out — SimpleSwap will use its own internal refund address.
        // (Per the OpenAPI spec, userRefundAddress is optional, not required.)

        // Guest-supplied refund address (sell-asset format) is sent only when present.
        if (! empty($order->refund_address)) {
            $body['userRefundAddress'] = $order->refund_address;
        }
        if (! empty($order->destination_memo)) {
            $body['extraIdTo'] = $order->destination_memo;
        }

        $response = $this->post('/exchanges', $body);
        $data     = $response->json('result') ?? $response->json();

        // Response may be wrapped in `result` or at root level
        if (! is_array($data)) {
            $data = $response->json();
        }

        $exchangeId = $data['id'] ?? null;

        if (empty($exchangeId)) {
            throw new ProviderException(
                'SimpleSwap did not return an exchange ID.',
                self::IDENTIFIER,
                is_array($data) ? $data : [],
            );
        }

        return [
            'provider_execution_id' => (string) $exchangeId,
            'status'                => 'pending',
            'raw'                   => $data,
        ];
    }

    /**
     * Get deposit instructions by fetching the exchange details.
     *
     * GET /v3/exchanges/{publicId}
     * Returns addressFrom (deposit address) and extraIdFrom (memo).
     */
    public function getDepositInstructions(Order $order): array
    {
        if (empty($order->provider_execution_id)) {
            throw new ProviderFatalException(
                'Order has no provider_execution_id. Call createExecution first.',
                self::IDENTIFIER,
            );
        }

        $response = $this->get("/exchanges/{$order->provider_execution_id}");
        $data     = $response->json('result') ?? $response->json();

        if (! is_array($data) || empty($data)) {
            throw new ProviderException(
                "SimpleSwap: exchange {$order->provider_execution_id} not found.",
                self::IDENTIFIER,
            );
        }

        return [
            'address'    => $data['addressFrom']  ?? '',
            'memo'       => $data['extraIdFrom']  ?? null,
            'asset'      => $order->sellCurrency?->code,
            'network'    => $order->sellNetwork?->identifier,
            'expires_at' => $data['validUntil']   ?? null,
            'raw'        => $data,
        ];
    }

    /**
     * Get execution status.
     *
     * GET /v3/exchanges/{publicId}
     *
     * SimpleSwap status → internal status:
     *   waiting    → pending
     *   confirming → pending
     *   exchanging → pending
     *   sending    → settlement_pending
     *   finished   → completed
     *   failed     → failed
     *   refunded   → failed
     *   expired    → failed
     */
    public function getExecutionStatus(string $providerExecutionId): array
    {
        $response = $this->get("/exchanges/{$providerExecutionId}");
        $data     = $response->json('result') ?? $response->json();

        if (! is_array($data)) {
            $data = [];
        }

        $status = $data['status'] ?? 'waiting';

        return [
            'provider_execution_id' => $providerExecutionId,
            'status'                => $this->mapStatus($status),
            'raw'                   => $data,
        ];
    }

    /**
     * Get settlement status including outgoing txid.
     *
     * GET /v3/exchanges/{publicId}
     * Uses `txTo` field as the settlement txid.
     */
    public function getSettlementStatus(string $providerExecutionId): array
    {
        $response = $this->get("/exchanges/{$providerExecutionId}");
        $data     = $response->json('result') ?? $response->json();

        if (! is_array($data)) {
            $data = [];
        }

        $status = $data['status'] ?? 'waiting';
        $txid   = $data['txTo']   ?? null;

        return [
            'settlement_txid' => $txid,
            'status'          => $this->mapStatus($status),
            'raw'             => $data,
        ];
    }

    /**
     * SimpleSwap has no public cancellation API.
     */
    public function cancelExecution(string $providerExecutionId): array
    {
        Log::warning(
            "SimpleSwapProvider: cancelExecution called for {$providerExecutionId}. " .
            'SimpleSwap has no public cancellation API.'
        );

        return [
            'cancelled' => false,
            'raw'       => ['note' => 'SimpleSwap does not support API cancellation.'],
        ];
    }

    public function isAvailable(): bool
    {
        return (bool) config('providers.simpleswap.enabled', false);
    }

    /**
     * Fetch all currencies supported by SimpleSwap.
     *
     * GET /v3/currencies
     * Response: array of currency objects with ticker, network, name, enabled fields.
     *
     * Returns a normalized array:
     *   [['ticker' => 'btc', 'network' => 'btc', 'name' => 'Bitcoin', 'enabled' => true], ...]
     */
    public function getCurrencies(): array
    {
        $response = $this->get('/currencies');
        $result   = $response->json('result') ?? $response->json();

        if (! is_array($result)) {
            throw new ProviderException(
                'SimpleSwap getCurrencies: unexpected response format.',
                self::IDENTIFIER,
                ['raw' => $result],
            );
        }

        $normalized = [];

        foreach ($result as $c) {
            $ticker  = strtolower(trim($c['ticker']  ?? $c['symbol'] ?? ''));
            $network = strtolower(trim($c['network'] ?? $ticker));
            $name    = trim($c['name'] ?? $ticker);
            $enabled = (bool) ($c['enabled'] ?? true);

            if (empty($ticker)) {
                continue;
            }

            $normalized[] = [
                'ticker'  => $ticker,
                'network' => $network ?: $ticker,
                'name'    => $name,
                'enabled' => $enabled,
            ];
        }

        return $normalized;
    }

    /**
     * Fetch all supported trading pairs from SimpleSwap.
     *
     * GET /v3/pairs?fixed=false
     * Response: array of pair objects with tickerFrom, networkFrom, tickerTo, networkTo.
     *
     * @return array<int, array{from_ticker: string, from_network: string, to_ticker: string, to_network: string}>
     */
    public function getPairs(): array
    {
        $response = $this->get('/pairs', ['fixed' => 'false']);
        $result   = $response->json('result') ?? $response->json();

        if (! is_array($result)) {
            // Fallback: derive from currencies (cross-product)
            $currencies = $this->getCurrencies();
            $pairs      = [];

            foreach ($currencies as $from) {
                foreach ($currencies as $to) {
                    if ($from['ticker'] === $to['ticker'] && $from['network'] === $to['network']) {
                        continue;
                    }
                    $pairs[] = [
                        'from_ticker'  => $from['ticker'],
                        'from_network' => $from['network'],
                        'to_ticker'    => $to['ticker'],
                        'to_network'   => $to['network'],
                    ];
                }
            }

            return $pairs;
        }

        $normalized = [];

        foreach ($result as $pair) {
            // SimpleSwap v3 pairs may be returned as strings "btc:btc" or objects
            if (is_string($pair)) {
                $parts = explode(':', $pair, 2);
                if (count($parts) === 2) {
                    $normalized[] = [
                        'from_ticker'  => strtolower($parts[0]),
                        'from_network' => strtolower($parts[0]),
                        'to_ticker'    => strtolower($parts[1]),
                        'to_network'   => strtolower($parts[1]),
                    ];
                }
                continue;
            }

            $fromTicker  = strtolower(trim($pair['tickerFrom']  ?? $pair['from'] ?? ''));
            $fromNetwork = strtolower(trim($pair['networkFrom'] ?? $fromTicker));
            $toTicker    = strtolower(trim($pair['tickerTo']    ?? $pair['to']   ?? ''));
            $toNetwork   = strtolower(trim($pair['networkTo']   ?? $toTicker));

            if (empty($fromTicker) || empty($toTicker)) {
                continue;
            }

            $normalized[] = [
                'from_ticker'  => $fromTicker,
                'from_network' => $fromNetwork,
                'to_ticker'    => $toTicker,
                'to_network'   => $toNetwork,
            ];
        }

        return $normalized;
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * GET request to SimpleSwap API v3.
     */
    private function get(string $path, array $query = []): Response
    {
        $query['api_key'] = $this->apiKey();

        try {
            $response = Http::withHeaders($this->headers())
                ->timeout((int) config('providers.simpleswap.timeout_ms', 10000) / 1000)
                ->get(self::BASE_URL . $path, $query);
        } catch (ConnectionException $e) {
            throw new ProviderException(
                "SimpleSwap connection error: {$e->getMessage()}",
                self::IDENTIFIER,
                null, 0, $e,
            );
        }

        $this->assertSuccess($response, $path);

        return $response;
    }

    /**
     * POST request to SimpleSwap API v3.
     */
    private function post(string $path, array $body): Response
    {
        // api_key in query param as well for POST
        $url = self::BASE_URL . $path . '?api_key=' . urlencode($this->apiKey());

        try {
            $response = Http::withHeaders($this->headers())
                ->timeout((int) config('providers.simpleswap.timeout_ms', 10000) / 1000)
                ->post($url, $body);
        } catch (ConnectionException $e) {
            throw new ProviderException(
                "SimpleSwap connection error: {$e->getMessage()}",
                self::IDENTIFIER,
                null, 0, $e,
            );
        }

        $this->assertSuccess($response, $path);

        return $response;
    }

    private function assertSuccess(Response $response, string $path): void
    {
        if ($response->successful()) return;

        $body    = $response->json();
        $message = (is_array($body) ? ($body['message'] ?? $body['error'] ?? $body['description'] ?? null) : null)
            ?? "HTTP {$response->status()} from SimpleSwap ({$path})";

        // 429 or 5xx = recoverable
        if ($response->status() === 429 || $response->serverError()) {
            throw new ProviderException($message, self::IDENTIFIER, is_array($body) ? $body : []);
        }

        // 4xx = fatal (unsupported pair, invalid params, etc.)
        throw new ProviderFatalException($message, self::IDENTIFIER, is_array($body) ? $body : []);
    }

    private function headers(): array
    {
        return [
            'x-api-key'    => $this->apiKey(),
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
        ];
    }

    private function apiKey(): string
    {
        $key = config('providers.simpleswap.api_key', '');
        if (empty($key)) {
            throw new ProviderFatalException(
                'SimpleSwap API key is not configured. Set SIMPLESWAP_API_KEY in .env.',
                self::IDENTIFIER,
            );
        }
        return $key;
    }

    /**
     * Parse a currency code into [ticker, network] for SimpleSwap.
     *
     * SimpleSwap v3 uses `ticker` and `network` as separate fields.
     * Networks use lowercase short codes matching what the /v3/currencies endpoint returns.
     *
     * e.g. USDT + TRC20 → ticker='usdt', network='trx'
     *      BTC          → ticker='btc',  network='btc' (same as ticker for base assets)
     */
    private function parseAsset(string $assetCode, string $networkIdentifier): array
    {
        // Split "USDT-ERC20" → ticker=USDT, networkSuffix=ERC20
        $parts  = explode('-', $assetCode, 2);
        $ticker = strtolower($parts[0]);

        // Prefer the explicitly passed network; fall back to the code suffix
        $network = $networkIdentifier ?: ($parts[1] ?? '');
        $ssNetwork = $this->resolveNetwork($network, $ticker);

        return [$ticker, $ssNetwork];
    }

    /**
     * Map our internal network identifiers to SimpleSwap v3 network strings.
     * SimpleSwap uses short lowercase network codes (trx, eth, bsc, sol, matic, etc.)
     * that match the `network` field in their /v3/currencies response.
     *
     * For base-layer assets (BTC, ETH, LTC etc.) with no explicit network,
     * return the ticker itself (SimpleSwap convention: btc→btc, eth→eth).
     */
    private function resolveNetwork(string $identifier, string $ticker = ''): string
    {
        if (empty($identifier)) {
            return $ticker;  // base-layer: use ticker as network
        }

        return match (strtoupper($identifier)) {
            'ERC20', 'ETH'             => 'eth',
            'TRC20', 'TRX'             => 'trx',
            'BEP20', 'BSC'             => 'bsc',
            'SOL'                      => 'sol',
            'MATIC', 'POLYGON'         => 'matic',
            'ARBITRUM', 'ARB'          => 'arbitrum',
            'OP', 'OPTIMISM'           => 'optimism',
            'AVAX', 'AVAXC'            => 'avaxc',
            'BASE'                     => 'base',
            'TON'                      => 'ton',
            'BTC'                      => 'btc',
            'LTC'                      => 'ltc',
            'XRP'                      => 'xrp',
            'DOGE'                     => 'doge',
            default                    => strtolower($identifier),
        };
    }

    /**
     * Map SimpleSwap status strings to our internal vocabulary.
     *
     * PUBLIC so LiquidityRouter::normalizeProviderStatus() can access it.
     */
    public const PROVIDER_STATUS_MAP = [
        'waiting'    => 'pending',
        'confirming' => 'pending',
        'exchanging' => 'pending',
        'sending'    => 'settlement_pending',
        'finished'   => 'completed',
        'failed'     => 'failed',
        'refunded'   => 'failed',
        'expired'    => 'failed',
    ];

    private function mapStatus(string $simpleswapStatus): string
    {
        return self::PROVIDER_STATUS_MAP[strtolower($simpleswapStatus)] ?? 'pending';
    }

    private function safeRate(string $sellAmount, string $buyAmount): string
    {
        if (bccomp($sellAmount, '0', 8) === 0) return '0.00000000';
        return bcdiv($buyAmount, $sellAmount, 8);
    }

    /**
     * Derive the display exchange rate directly from the actual quote response.
     * No extra API call needed — avoids volume-tier pricing discrepancies.
     */
    private function fetchMarketRate(
        array  $baseParams,
        string $sellAmount,
        string $buyAmount,
    ): string {
        return $this->safeRate($sellAmount, $buyAmount);
    }

    // ── FE-M06: client reference lookup ──────────────────────────────────────

    /**
     * Whether SimpleSwap supports lookup by our client reference.
     * Defaults to false until confirmed via SIMPLESWAP_LOOKUP_BY_CLIENT_REF=true.
     */
    public function supportsClientReferenceLookup(): bool
    {
        return (bool) config('providers.simpleswap.capabilities.lookup_by_client_reference', false);
    }

    /**
     * Look up a SimpleSwap exchange by our client reference UUID.
     *
     * When enabled: calls GET /v3/exchanges/{clientReference}.
     *
     * @throws ProviderLookupNotSupportedException when capability is not enabled.
     * @throws ProviderException on transient failures.
     */
    public function findExecutionByClientReference(string $clientReference): ProviderResponse
    {
        if (! $this->supportsClientReferenceLookup()) {
            throw new ProviderLookupNotSupportedException(self::IDENTIFIER);
        }

        $start = now();
        try {
            $response = $this->get("/exchanges/{$clientReference}");
            $data     = $response->json('result') ?? $response->json();
            $duration = (int) $start->diffInMilliseconds(now());

            if (! is_array($data) || empty($data)) {
                return ProviderResponse::failure(
                    provider:    self::IDENTIFIER,
                    operation:   'findByClientReference',
                    data:        ['status' => 'not_found'],
                    rawResponse: [],
                    httpStatus:  $response->status(),
                    durationMs:  $duration,
                );
            }

            $rawStatus        = $data['status'] ?? 'waiting';
            $normalizedStatus = self::PROVIDER_STATUS_MAP[strtolower($rawStatus)] ?? 'reconciliation_required';

            return ProviderResponse::success(
                provider:    self::IDENTIFIER,
                operation:   'findByClientReference',
                data:        [
                    'status'                => 'found',
                    'provider_execution_id' => $data['id'] ?? null,
                    'normalized_status'     => $normalizedStatus,
                    'raw_status'            => $rawStatus,
                    'client_reference'      => $clientReference,
                ],
                rawResponse: $data,
                httpStatus:  $response->status(),
                durationMs:  $duration,
            );
        } catch (ProviderFatalException $e) {
            $duration = (int) $start->diffInMilliseconds(now());
            return ProviderResponse::failure(
                provider:    self::IDENTIFIER,
                operation:   'findByClientReference',
                data:        ['status' => 'not_found'],
                rawResponse: $e->getProviderResponse() ?? [],
                httpStatus:  0,
                durationMs:  $duration,
            );
        }
    }
}
