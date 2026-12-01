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
     * Maps our internal network identifiers to ChangeNOW network codes.
     * The ChangeNOW API uses ticker=usdt + fromNetwork=trx separately.
     *
     * Source: GET /v2/exchange/currencies?active=true&flow=standard
     */
    private const NETWORK_MAP = [
        'TRC20'      => 'trx',
        'ERC20'      => 'eth',
        'BEP20'      => 'bsc',
        'SOL'        => 'sol',
        'MATIC'      => 'matic',
        'ARBITRUM'   => 'arbitrum',
        'ARB'        => 'arbitrum',
        'OP'         => 'op',
        'AVAXC'      => 'avaxc',
        'AVAX'       => 'avaxc',
        'BASE'       => 'base',
        'TON'        => 'ton',
        'ZKSYNC'     => 'zksync',
        'ALGO'       => 'algo',
        'LNA'        => 'lna',          // Linea
        'LINEA'      => 'lna',
        'LINEAETH'   => 'lna',
        'STRK'       => 'strk',         // StarkNet
        'STARKNET'   => 'strk',
        'MANTA'      => 'manta',
        'APT'        => 'apt',          // Aptos
        'SUI'        => 'sui',
        'RON'        => 'ron',          // Ronin
        'OPBNB'      => 'opbnb',
        'MNT'        => 'mnt',          // Mantle
        'CELO'       => 'celo',
        'FANTOM'     => 'ftm',
        'XLM'        => 'xlm',
        'XTZ'        => 'xtz',
        'HBAR'       => 'hbar',
        'ADA'        => 'ada',
        'VET'        => 'vet',
        'NEO3'       => 'neo3',
        'EOS'        => 'eos',
        'THETA'      => 'theta',
        'KAIA'       => 'kaia',
        'KAVAEVM'    => 'kavaevm',
        'SONIC'      => 'sonic',
        'SCROLL'     => 'scroll',
        'ZKSERA'     => 'zksera',
        'BSC-BEP20'  => 'bsc',
        'ETH-ERC20'  => 'eth',
        'ASSETHUB'   => 'statemint',
        'STATEMINT'  => 'statemint',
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
        // Split "1INCH-BEP20" → ticker='1inch', networkSuffix='BEP20'
        // The sell_network/buy_network fields take precedence; the suffix is a fallback.
        [$fromBase, $fromSuffix] = $this->splitCode($request['sell_asset']);
        [$toBase,   $toSuffix  ] = $this->splitCode($request['buy_asset']);

        $fromTicker  = $fromBase;
        $toTicker    = $toBase;
        // Use explicit network if provided, fall back to the suffix in the currency code
        $fromNetwork = $this->resolveNetwork(($request['sell_network'] ?? '') ?: $fromSuffix);
        $toNetwork   = $this->resolveNetwork(($request['buy_network']  ?? '') ?: $toSuffix);

        $query = [
            'fromCurrency' => $fromTicker,
            'toCurrency'   => $toTicker,
            'fromAmount'   => $request['sell_amount'],
            'flow'         => $this->flow(),
            'type'         => 'direct',
        ];

        // Only add network params when a specific network is requested
        if ($fromNetwork) $query['fromNetwork'] = $fromNetwork;
        if ($toNetwork)   $query['toNetwork']   = $toNetwork;

        $response = $this->get('/exchange/estimated-amount', $query);
        $data     = $response->json();

        $buyAmount = (string) ($data['toAmount'] ?? $data['estimatedAmount'] ?? '0');
        $rateId    = $data['rateId'] ?? null;

        $providerQuoteId = $rateId ?? hash('sha256', json_encode($query) . time());

        $ttl = (int) config('providers.changenow.quote_ttl_seconds', 30);

        // ── True market rate ─────────────────────────────────────────────────
        // Fetch rate for 1 unit so the display shows the real exchange rate
        // (e.g. "1 ETH = 763 0G") rather than the net-output/gross-input
        // ratio which is close to 1 whenever the fee is small.
        $marketRate = $this->fetchMarketRate($query, $request['sell_amount'], $buyAmount);

        return [
            'provider_quote_id' => $providerQuoteId,
            'sell_amount'       => (string) $request['sell_amount'],
            'buy_amount'        => $buyAmount,
            'provider_fee'      => '0.00000000',
            'network_cost'      => '0.00000000',
            'rate'              => $marketRate,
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

        // Split "USDT-SOL" → ticker='usdt', suffix='SOL' to get correct fromCurrency/toNetwork
        [$fromTicker, $fromSuffix] = $this->splitCode($sellCurrency->code);
        [$toTicker,   $toSuffix  ] = $this->splitCode($buyCurrency->code);

        // Network from explicit AssetNetwork relation first, fall back to code suffix
        $fromNetwork = $this->resolveNetwork(($sellNetwork?->identifier ?? '') ?: $fromSuffix);
        $toNetwork   = $this->resolveNetwork(($buyNetwork?->identifier  ?? '') ?: $toSuffix);

        $body = [
            'fromCurrency' => $fromTicker,
            'toCurrency'   => $toTicker,
            'fromAmount'   => (string) $order->sell_amount,
            'address'      => $order->destination_address,
            'flow'         => $this->flow(),
            'type'         => 'direct',
        ];

        // Optional guest-supplied refund address (sell-asset format); only sent when set.
        if (! empty($order->refund_address)) {
            $body['refundAddress'] = $order->refund_address;
        }
        if ($fromNetwork) $body['fromNetwork'] = $fromNetwork;
        if ($toNetwork)   $body['toNetwork']   = $toNetwork;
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

    /**
     * Fetch all active currencies supported by ChangeNOW.
     *
     * GET /v2/exchange/currencies?active=true&flow=standard
     *
     * Returns a normalized array:
     *   [['ticker' => 'btc', 'network' => 'btc', 'name' => 'Bitcoin', 'enabled' => true], ...]
     */
    public function getCurrencies(): array
    {
        $response = $this->get('/exchange/currencies', [
            'active' => 'true',
            'flow'   => $this->flow(),
        ]);

        $currencies = $response->json();

        if (! is_array($currencies)) {
            throw new ProviderException(
                'ChangeNOW getCurrencies: unexpected response format.',
                self::IDENTIFIER,
                ['raw' => $currencies],
            );
        }

        $normalized = [];

        foreach ($currencies as $c) {
            $ticker  = strtolower(trim($c['ticker']  ?? ''));
            $network = strtolower(trim($c['network'] ?? $ticker));
            $name    = trim($c['name'] ?? $ticker);

            if (empty($ticker)) {
                continue;
            }

            $normalized[] = [
                'ticker'  => $ticker,
                'network' => $network ?: $ticker,
                'name'    => $name,
                'enabled' => (bool) ($c['isFiat'] ?? false) === false,
            ];
        }

        return $normalized;
    }

    /**
     * ChangeNOW does not expose an explicit pairs endpoint on the v2 API.
     * We derive pairs from the currency list — any active currency can be
     * exchanged with any other (minus same-ticker pairs).
     *
     * For large catalogues this is a cross-product; callers should cache
     * the result and not call this on every request.
     *
     * @return array<int, array{from_ticker: string, from_network: string, to_ticker: string, to_network: string}>
     */
    public function getPairs(): array
    {
        $currencies = $this->getCurrencies();

        $pairs = [];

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
     * Resolve our internal network identifier to a ChangeNOW network code.
     * Returns null when no mapping found (API will use the default network for the asset).
     */
    private function resolveNetwork(string $identifier): ?string
    {
        if (empty($identifier)) return null;
        return self::NETWORK_MAP[strtoupper($identifier)] ?? null;
    }

    /**
     * Map ChangeNOW status strings to our internal status vocabulary.
     *
     * PUBLIC so LiquidityRouter::normalizeProviderStatus() can access it
     * for bulk status normalization in M10 SyncProviderStatuses.
     */
    public const PROVIDER_STATUS_MAP = [
        'new'        => 'pending',
        'waiting'    => 'pending',
        'confirming' => 'pending',
        'exchanging' => 'pending',
        'verifying'  => 'pending',
        'sending'    => 'settlement_pending',
        'finished'   => 'completed',
        'failed'     => 'failed',
        'refunded'   => 'failed',
        'expired'    => 'failed',
        'cancelled'  => 'cancelled',
    ];

    private function mapStatus(string $cnStatus): string
    {
        return self::PROVIDER_STATUS_MAP[strtolower($cnStatus)] ?? 'pending';
    }

    /**
     * Split a currency code like "1INCH-BEP20" into ["1inch", "BEP20"].
     * Returns ["btc", ""] for plain codes with no network suffix.
     */
    private function splitCode(string $code): array
    {
        $parts = explode('-', $code, 2);
        return [strtolower($parts[0]), $parts[1] ?? ''];
    }

    private function safeRate(string $sellAmount, string $buyAmount): string
    {
        if (bccomp($sellAmount, '0', 8) === 0) {
            return '0.00000000';
        }

        return bcdiv($buyAmount, $sellAmount, 8);
    }

    // ── FE-M06: client reference lookup ──────────────────────────────────────

    /**
     * Whether ChangeNOW supports lookup by our client reference.
     * Defaults to false until confirmed via CHANGENOW_LOOKUP_BY_CLIENT_REF=true.
     */
    public function supportsClientReferenceLookup(): bool
    {
        return (bool) config('providers.changenow.capabilities.lookup_by_client_reference', false);
    }

    /**
     * Look up a ChangeNOW exchange by our client reference UUID.
     *
     * When enabled: calls GET /v2/exchange/by-id using the client_reference as the id.
     * Maps the response status via PROVIDER_STATUS_MAP.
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
            $response = $this->get('/exchange/by-id', ['id' => $clientReference]);
            $data     = $response->json();
            $duration = (int) $start->diffInMilliseconds(now());

            if (empty($data) || empty($data['id'])) {
                return ProviderResponse::failure(
                    provider:   self::IDENTIFIER,
                    operation:  'findByClientReference',
                    data:       ['status' => 'not_found'],
                    rawResponse: (array) $data,
                    httpStatus: $response->status(),
                    durationMs: $duration,
                );
            }

            $rawStatus        = $data['status'] ?? 'unknown';
            $normalizedStatus = self::PROVIDER_STATUS_MAP[strtolower($rawStatus)] ?? 'reconciliation_required';

            return ProviderResponse::success(
                provider:   self::IDENTIFIER,
                operation:  'findByClientReference',
                data:       [
                    'status'                 => 'found',
                    'provider_execution_id'  => $data['id'],
                    'normalized_status'      => $normalizedStatus,
                    'raw_status'             => $rawStatus,
                    'client_reference'       => $clientReference,
                ],
                rawResponse: $data,
                httpStatus:  $response->status(),
                durationMs:  $duration,
            );
        } catch (ProviderFatalException $e) {
            // 4xx with "not found" semantics — treat as authoritative absence
            $duration = (int) $start->diffInMilliseconds(now());
            if (str_contains(strtolower($e->getMessage()), 'not found')) {
                return ProviderResponse::failure(
                    provider:   self::IDENTIFIER,
                    operation:  'findByClientReference',
                    data:       ['status' => 'not_found'],
                    rawResponse: $e->getProviderResponse() ?? [],
                    httpStatus:  0,
                    durationMs:  $duration,
                );
            }
            throw $e;
        }
    }

    /**
     * Derive the display exchange rate from the actual quote response.
     *
     * We use the real sell_amount and buy_amount already returned by the quote
     * call — no extra API round-trip needed. The separate fromAmount=100 call
     * was unreliable because ChangeNOW prices large amounts differently
     * (volume tiers), producing a display rate inconsistent with the actual quote.
     *
     * Falls back to safeRate() which is the same calculation.
     */
    private function fetchMarketRate(
        array  $baseQuery,
        string $sellAmount,
        string $buyAmount,
    ): string {
        return $this->safeRate($sellAmount, $buyAmount);
    }
}
