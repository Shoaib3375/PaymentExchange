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
 * FixedFloatProvider — adapter for the FixedFloat exchange API v2.
 *
 * Official docs: https://ff.io/api
 *
 * Authentication:
 *   Every POST request must include two headers:
 *     X-API-KEY:  your API key
 *     X-API-SIGN: HMAC-SHA256(json_body, api_secret)  — hex string
 *
 *   The signature is computed over the exact JSON body string sent.
 *   An empty-parameter request signs an empty JSON object "{}".
 *
 * Base URL: https://ff.io/api/v2
 *
 * Key endpoints:
 *   POST /ccies   — list all supported currencies
 *   POST /price   — get exchange rate / quote for a pair
 *   POST /create  — create an order (returns deposit address + order token)
 *   POST /order   — get order status by id + token
 *
 * Currency code format:
 *   FixedFloat uses combined codes like "USDTTRC" (USDT on TRC20), "USDTBSC",
 *   "ETHBSC", "BTC". The /ccies endpoint returns code + network separately.
 *
 * Order status lifecycle:
 *   NEW → PENDING → EXCHANGE → WITHDRAW → DONE
 *   EXPIRED  — order timed out before payment received
 *   EMERGENCY — underpaid/overpaid/late; customer must choose EXCHANGE or REFUND
 *
 * Rate types:
 *   float — floating rate (market rate at execution time)
 *   fixed — fixed rate (rate locked at quote time, slightly higher fee)
 *
 * Security rules:
 *   - API key and secret must come from config (env / secrets manager).
 *   - Never log credentials or sign secrets.
 *   - All amounts returned as strings via bcmath — no float arithmetic.
 */
class FixedFloatProvider implements LiquidityProviderInterface
{
    public const IDENTIFIER = 'fixedfloat';

    private const BASE_URL = 'https://ff.io/api/v2';

    /**
     * FixedFloat status → internal status mapping.
     *
     * PUBLIC so LiquidityRouter::normalizeProviderStatus() can access it.
     *
     * EMERGENCY is mapped to 'provider_hold' because the customer must make
     * a choice (continue or refund) — it is NOT a final failure.
     */
    public const PROVIDER_STATUS_MAP = [
        'NEW'       => 'pending',
        'PENDING'   => 'pending',
        'EXCHANGE'  => 'pending',
        'WITHDRAW'  => 'settlement_pending',
        'DONE'      => 'completed',
        'EXPIRED'   => 'failed',
        'EMERGENCY' => 'provider_hold',    // underpaid/overpaid — not a final state
    ];

    // ── LiquidityProviderInterface ────────────────────────────────────────────

    public function identifier(): string
    {
        return self::IDENTIFIER;
    }

    /**
     * Fetch all currencies supported by FixedFloat.
     *
     * POST /ccies — no parameters needed; signs empty JSON object.
     *
     * Returns normalized: [['ticker' => 'BTC', 'network' => 'BTC', 'name' => 'Bitcoin', 'enabled' => true], ...]
     */
    public function getCurrencies(): array
    {
        $response = $this->post('/ccies', []);
        $list     = $response->json('data');

        if (! is_array($list)) {
            throw new ProviderException(
                'FixedFloat getCurrencies: unexpected response format.',
                self::IDENTIFIER,
                ['raw' => $list],
            );
        }

        $normalized = [];

        foreach ($list as $c) {
            $ticker  = strtolower(trim($c['coin']    ?? $c['code'] ?? ''));
            $network = strtolower(trim($c['network'] ?? $ticker));
            $name    = trim($c['name']    ?? $ticker);
            $recv    = (bool) ($c['recv'] ?? true);
            $send    = (bool) ($c['send'] ?? true);
            $enabled = $recv || $send;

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
     * FixedFloat does not expose an explicit trading pairs endpoint.
     * Pairs are derived from the currency list — any send-enabled currency
     * can be exchanged with any recv-enabled currency.
     *
     * @return array<int, array{from_ticker: string, from_network: string, to_ticker: string, to_network: string}>
     */
    public function getPairs(): array
    {
        $response = $this->post('/ccies', []);
        $list     = $response->json('data');

        if (! is_array($list)) {
            return [];
        }

        $sendable  = [];
        $receivable = [];

        foreach ($list as $c) {
            $ticker  = strtolower(trim($c['coin']    ?? $c['code'] ?? ''));
            $network = strtolower(trim($c['network'] ?? $ticker));

            if (empty($ticker)) continue;

            if ((bool) ($c['send'] ?? true)) {
                $sendable[] = ['ticker' => $ticker, 'network' => $network ?: $ticker];
            }
            if ((bool) ($c['recv'] ?? true)) {
                $receivable[] = ['ticker' => $ticker, 'network' => $network ?: $ticker];
            }
        }

        $pairs = [];
        foreach ($sendable as $from) {
            foreach ($receivable as $to) {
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

    /**
     * Get a quote (exchange rate) from FixedFloat.
     *
     * POST /price
     *   fromCcy   — FixedFloat currency code for sell asset (e.g. "BTC", "USDTTRC")
     *   toCcy     — FixedFloat currency code for buy asset
     *   amount    — sell amount
     *   direction — "from" (we specify how much to send)
     *   type      — "float" (floating rate) or "fixed"
     *
     * The response includes:
     *   data.from.amount  — amount to send (matches request)
     *   data.to.amount    — estimated receive amount
     *   data.from.min/max — provider min/max limits
     *   data.errors       — non-empty if pair/amount is not executable
     */
    public function getQuote(array $request): array
    {
        $fromCode = $this->resolveCode($request['sell_asset'], $request['sell_network'] ?? '');
        $toCode   = $this->resolveCode($request['buy_asset'],  $request['buy_network']  ?? '');
        $type     = $this->rateType();

        $params = [
            'fromCcy'   => $fromCode,
            'toCcy'     => $toCode,
            'amount'    => (float) $request['sell_amount'],
            'direction' => 'from',
            'type'      => $type,
        ];

        $response = $this->post('/price', $params);
        $data     = $response->json('data');

        if (! is_array($data)) {
            throw new ProviderException(
                'FixedFloat getQuote: unexpected response format.',
                self::IDENTIFIER,
                ['raw' => $data],
            );
        }

        // data.errors is non-empty if the pair/amount is blocked
        $errors = $data['errors'] ?? [];
        if (! empty($errors)) {
            $errorStr = implode(', ', $errors);
            // LIMIT_MIN / LIMIT_MAX are fatal for this amount but recoverable overall
            throw new ProviderFatalException(
                "FixedFloat: pair unavailable — {$errorStr}",
                self::IDENTIFIER,
                $data,
            );
        }

        $buyAmount  = (string) ($data['to']['amount']   ?? '0');
        $sellAmount = (string) ($data['from']['amount'] ?? $request['sell_amount']);
        $minAmount  = (string) ($data['from']['min']    ?? '0');
        $maxAmount  = (string) ($data['from']['max']    ?? '0');

        if (bccomp($buyAmount, '0', 8) <= 0) {
            throw new ProviderException(
                'FixedFloat: zero buy amount returned.',
                self::IDENTIFIER,
                $data,
            );
        }

        // Compute market rate: to_amount / from_amount
        $rate = bccomp($sellAmount, '0', 8) > 0
            ? bcdiv($buyAmount, $sellAmount, 8)
            : '0.00000000';

        $ttl = (int) config('providers.fixedfloat.quote_ttl_seconds', 30);

        // Synthetic quote ID — FixedFloat does not return a server-side quote ID for /price
        $providerQuoteId = hash('sha256', json_encode($params) . time());

        return [
            'provider_quote_id' => $providerQuoteId,
            'sell_amount'       => $sellAmount,
            'buy_amount'        => $buyAmount,
            'provider_fee'      => '0.00000000',  // fee baked into rate (spread model)
            'network_cost'      => '0.00000000',  // FixedFloat embeds network cost in quoted amount;
                                                  // to.rate is the inverse exchange rate (ETH→BTC),
                                                  // NOT a network fee — do not subtract it
            'rate'              => $rate,
            'expires_at'        => now()->addSeconds($ttl),
            'raw'               => array_merge($data, [
                'min_amount' => $minAmount,
                'max_amount' => $maxAmount,
            ]),
        ];
    }

    /**
     * FixedFloat does not support quote locking on /price.
     * Returns same quote ID with refreshed TTL.
     */
    public function lockQuote(string $providerQuoteId): array
    {
        $ttl = (int) config('providers.fixedfloat.quote_ttl_seconds', 30);

        return [
            'provider_quote_id' => $providerQuoteId,
            'locked_until'      => now()->addSeconds($ttl),
        ];
    }

    /**
     * Create a FixedFloat exchange order.
     *
     * POST /create
     *   fromCcy   — sell currency code
     *   toCcy     — buy currency code
     *   amount    — sell amount
     *   direction — "from"
     *   type      — "float" or "fixed"
     *   toAddress — customer destination address
     *   tag       — memo/destination tag (if required by receiving network)
     *
     * Response includes:
     *   data.id           — 6-character order ID (provider_execution_id)
     *   data.token        — order security token (needed for status polling)
     *   data.from.address — deposit address customer sends to
     *   data.from.tag     — memo/tag (may be null)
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

        $fromCode = $this->resolveCode(
            $sellCurrency->code,
            $order->sellNetwork?->identifier ?? '',
        );
        $toCode = $this->resolveCode(
            $buyCurrency->code,
            $order->buyNetwork?->identifier ?? '',
        );

        $params = [
            'fromCcy'   => $fromCode,
            'toCcy'     => $toCode,
            'amount'    => (float) $order->sell_amount,
            'direction' => 'from',
            'type'      => $this->rateType(),
            'toAddress' => $order->destination_address,
        ];

        // Memo / destination tag (required for XRP, XLM, HBAR, TON, etc.)
        if (! empty($order->destination_memo)) {
            $params['tag'] = $order->destination_memo;
        }

        $response = $this->post('/create', $params);
        $data     = $response->json('data');

        $orderId = $data['id']    ?? null;
        $token   = $data['token'] ?? null;

        if (empty($orderId) || empty($token)) {
            throw new ProviderException(
                'FixedFloat did not return an order ID or token.',
                self::IDENTIFIER,
                is_array($data) ? $data : [],
            );
        }

        // Combine id + token as provider_execution_id so we can retrieve later.
        // Format: "{id}:{token}" — split on ':' when calling /order.
        $providerExecutionId = $orderId . ':' . $token;

        return [
            'provider_execution_id' => $providerExecutionId,
            'status'                => 'pending',
            'raw'                   => $data,
        ];
    }

    /**
     * Get deposit instructions for an existing FixedFloat order.
     *
     * Calls POST /order to retrieve the current order state and extract
     * the deposit address and optional memo tag.
     */
    public function getDepositInstructions(Order $order): array
    {
        if (empty($order->provider_execution_id)) {
            throw new ProviderFatalException(
                'Order has no provider_execution_id. Call createExecution first.',
                self::IDENTIFIER,
            );
        }

        $data = $this->fetchOrder($order->provider_execution_id);

        $address = $data['from']['address'] ?? '';
        $memo    = $data['from']['tag']     ?? null;

        // FixedFloat also provides addressMix ("address:tag") for some networks
        if (empty($address) && ! empty($data['from']['addressMix'])) {
            [$address, $memo] = array_pad(explode(':', $data['from']['addressMix'], 2), 2, null);
        }

        return [
            'address'    => $address,
            'memo'       => $memo,
            'asset'      => $order->sellCurrency?->code,
            'network'    => $order->sellNetwork?->identifier,
            'expires_at' => isset($data['time']['expiration'])
                ? \Carbon\Carbon::createFromTimestamp($data['time']['expiration'])
                : null,
            'raw'        => $data,
        ];
    }

    /**
     * Get the current execution status for a FixedFloat order.
     *
     * POST /order — requires id and token.
     *
     * FixedFloat status → internal status:
     *   NEW / PENDING / EXCHANGE → pending
     *   WITHDRAW                 → settlement_pending
     *   DONE                     → completed
     *   EXPIRED                  → failed
     *   EMERGENCY                → provider_hold (underpaid/overpaid; not final)
     */
    public function getExecutionStatus(string $providerExecutionId): array
    {
        $data      = $this->fetchOrder($providerExecutionId);
        $rawStatus = strtoupper($data['status'] ?? 'NEW');

        $internalStatus = self::PROVIDER_STATUS_MAP[$rawStatus] ?? 'pending';

        return [
            'provider_execution_id' => $providerExecutionId,
            'status'                => $internalStatus,
            'raw'                   => $data,
        ];
    }

    /**
     * Get settlement status — extract payout transaction hash from order data.
     *
     * When status is DONE, data.to.tx.id contains the payout txid.
     */
    public function getSettlementStatus(string $providerExecutionId): array
    {
        $data      = $this->fetchOrder($providerExecutionId);
        $rawStatus = strtoupper($data['status'] ?? 'NEW');
        $txid      = $data['to']['tx']['id'] ?? null;

        $status = match ($rawStatus) {
            'DONE'      => 'completed',
            'EXPIRED'   => 'failed',
            'EMERGENCY' => 'pending',
            'WITHDRAW'  => 'pending',
            default     => 'pending',
        };

        return [
            'settlement_txid' => $txid,
            'status'          => $status,
            'raw'             => $data,
        ];
    }

    /**
     * FixedFloat does not provide a public cancellation API.
     * EMERGENCY orders can choose EXCHANGE or REFUND via /emergency endpoint,
     * but general cancellation is not supported.
     */
    public function cancelExecution(string $providerExecutionId): array
    {
        Log::warning(
            "FixedFloatProvider: cancelExecution called for {$providerExecutionId}. " .
            'FixedFloat does not support API cancellation. Use the EMERGENCY flow for refunds.'
        );

        return [
            'cancelled' => false,
            'raw'       => ['note' => 'FixedFloat does not support API cancellation.'],
        ];
    }

    public function isAvailable(): bool
    {
        return (bool) config('providers.fixedfloat.enabled', false);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Fetch order details from FixedFloat.
     *
     * @param  string  $providerExecutionId  Format: "{order_id}:{token}"
     */
    private function fetchOrder(string $providerExecutionId): array
    {
        [$orderId, $token] = $this->splitExecutionId($providerExecutionId);

        $response = $this->post('/order', [
            'id'    => $orderId,
            'token' => $token,
        ]);

        $data = $response->json('data');

        if (! is_array($data)) {
            throw new ProviderException(
                "FixedFloat: order {$orderId} not found or invalid response.",
                self::IDENTIFIER,
                ['raw' => $data],
            );
        }

        return $data;
    }

    /**
     * Split "{order_id}:{token}" back into [$orderId, $token].
     *
     * @throws ProviderFatalException when format is invalid.
     */
    private function splitExecutionId(string $providerExecutionId): array
    {
        $parts = explode(':', $providerExecutionId, 2);

        if (count($parts) !== 2 || empty($parts[0]) || empty($parts[1])) {
            throw new ProviderFatalException(
                "FixedFloat: invalid provider_execution_id format '{$providerExecutionId}'. " .
                "Expected '{order_id}:{token}'.",
                self::IDENTIFIER,
            );
        }

        return $parts;
    }

    /**
     * POST a signed request to the FixedFloat API.
     *
     * All requests use POST, even those with no parameters.
     * The request body must be a JSON string; the HMAC-SHA256 signature
     * is computed over that exact string.
     *
     * @throws ProviderException       on recoverable errors (5xx, 429, network)
     * @throws ProviderFatalException  on non-retryable errors (4xx, API error codes)
     */
    private function post(string $path, array $params): Response
    {
        $body = empty($params) ? '{}' : json_encode($params);

        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json; charset=UTF-8',
                'Accept'       => 'application/json',
                'X-API-KEY'    => $this->apiKey(),
                'X-API-SIGN'   => $this->sign($body),
            ])
            ->timeout((int) config('providers.fixedfloat.timeout_ms', 10000) / 1000)
            ->withBody($body, 'application/json')
            ->post(self::BASE_URL . $path);

        } catch (ConnectionException $e) {
            throw new ProviderException(
                "FixedFloat connection error: {$e->getMessage()}",
                self::IDENTIFIER,
                null, 0, $e,
            );
        }

        $this->assertSuccess($response, $path);

        return $response;
    }

    /**
     * Assert the HTTP response is successful and the API code is 0.
     *
     * FixedFloat wraps every response in:
     *   { "code": 0, "msg": "", "data": ... }
     *
     * Non-zero code = application-level error. HTTP 4xx = fatal.
     */
    private function assertSuccess(Response $response, string $path): void
    {
        // HTTP-level errors
        if ($response->status() === 429 || $response->serverError()) {
            throw new ProviderException(
                "FixedFloat HTTP {$response->status()} on {$path}.",
                self::IDENTIFIER,
                $response->json(),
            );
        }

        if ($response->clientError()) {
            $msg = $response->json('msg') ?? "HTTP {$response->status()} from FixedFloat ({$path})";
            throw new ProviderFatalException($msg, self::IDENTIFIER, $response->json());
        }

        // Application-level error codes
        $code = $response->json('code');
        if ($code !== 0) {
            $msg = $response->json('msg') ?? "FixedFloat API error code {$code} on {$path}";

            // Code 1xx = input/param errors — fatal (wrong pair, bad address, etc.)
            // Code 2xx = server/rate errors — recoverable
            if (is_int($code) && $code >= 200) {
                throw new ProviderException($msg, self::IDENTIFIER, $response->json());
            }

            throw new ProviderFatalException($msg, self::IDENTIFIER, $response->json());
        }
    }

    /**
     * Compute the HMAC-SHA256 signature.
     *
     * Signature = hex( HMAC-SHA256( secret, body_string ) )
     */
    private function sign(string $body): string
    {
        $secret = $this->apiSecret();

        return hash_hmac('sha256', $body, $secret);
    }

    private function apiKey(): string
    {
        $key = config('providers.fixedfloat.api_key', '');

        if (empty($key)) {
            throw new ProviderFatalException(
                'FixedFloat API key is not configured. Set FIXEDFLOAT_API_KEY in .env.',
                self::IDENTIFIER,
            );
        }

        return $key;
    }

    private function apiSecret(): string
    {
        $secret = config('providers.fixedfloat.api_secret', '');

        if (empty($secret)) {
            throw new ProviderFatalException(
                'FixedFloat API secret is not configured. Set FIXEDFLOAT_API_SECRET in .env.',
                self::IDENTIFIER,
            );
        }

        return $secret;
    }

    /**
     * The rate type to use for quotes and order creation.
     * "float" = market rate at execution (lower fee, 0.5%)
     * "fixed" = rate locked at quote time (higher fee, 1.0%)
     */
    private function rateType(): string
    {
        return config('providers.fixedfloat.fixed_rate', false) ? 'fixed' : 'float';
    }

    /**
     * Resolve an internal currency code + network to a FixedFloat currency code.
     *
     * FixedFloat encodes asset + network in a single code:
     *   BTC          → "BTC"
     *   USDT + TRC20 → "USDTTRC"
     *   USDT + ERC20 → "USDTERC20" (check /ccies for exact codes)
     *   ETH  + BSC   → "ETHBSC"
     *
     * The mapping below covers the most common pairs. For unlisted combinations
     * we fall back to uppercase(asset) which works for native-network assets.
     */
    private function resolveCode(string $assetCode, string $networkIdentifier): string
    {
        // Strip suffix if already embedded in the code (e.g. "USDT-TRC20" → "USDT", "TRC20")
        $parts      = explode('-', $assetCode, 2);
        $baseAsset  = strtoupper($parts[0]);
        $netSuffix  = strtoupper($networkIdentifier ?: ($parts[1] ?? ''));

        // Explicit mapping: our internal ASSET+NETWORK → FixedFloat code
        $map = [
            'USDT_TRC20'   => 'USDTTRC',
            'USDT_ERC20'   => 'USDTERC20',
            'USDT_BEP20'   => 'USDTBSC',
            'USDT_SOL'     => 'USDTSOL',
            'USDT_MATIC'   => 'USDTMATIC',
            'USDT_ARB'     => 'USDTARB',
            'USDT_OP'      => 'USDTOP',
            'USDT_AVAXC'   => 'USDTAVAX',
            'USDC_ERC20'   => 'USDCERC20',
            'USDC_TRC20'   => 'USDCTRC',
            'USDC_BEP20'   => 'USDCBSC',
            'USDC_SOL'     => 'USDCSOL',
            'USDC_MATIC'   => 'USDCMATIC',
            'USDC_ARB'     => 'USDCARB',
            'USDC_OP'      => 'USDCOP',
            'ETH_ERC20'    => 'ETH',
            'ETH_BSC'      => 'ETHBSC',
            'ETH_ARB'      => 'ETHARB',
            'ETH_OP'       => 'ETHOP',
            'BNB_BEP20'    => 'BNB',
            'MATIC_MATIC'  => 'MATIC',
            'SOL_SOL'      => 'SOL',
            'BTC_BTC'      => 'BTC',
            'LTC_LTC'      => 'LTC',
            'XRP_XRP'      => 'XRP',
            'TON_TON'      => 'TON',
            'DOGE_DOGE'    => 'DOGE',
            'TRX_TRC20'    => 'TRX',
        ];

        $key = $baseAsset . '_' . $netSuffix;

        if (isset($map[$key])) {
            return $map[$key];
        }

        // Fallback: if no network, use bare asset code (works for native assets)
        if (empty($netSuffix)) {
            return $baseAsset;
        }

        // Best-effort: concatenate asset + simplified network
        // e.g. AVAX + AVAXC → "AVAXAVAXC" — callers should rely on /ccies for correct codes
        Log::debug("FixedFloatProvider: no explicit mapping for {$key} — using {$baseAsset}.");

        return $baseAsset;
    }

    // ── FE-M06: client reference lookup ──────────────────────────────────────

    /**
     * Whether FixedFloat supports lookup by our client reference.
     * Defaults to false until confirmed via FIXEDFLOAT_LOOKUP_BY_CLIENT_REF=true.
     */
    public function supportsClientReferenceLookup(): bool
    {
        return (bool) config('providers.fixedfloat.capabilities.lookup_by_client_reference', false);
    }

    /**
     * Look up a FixedFloat order by our client reference UUID.
     *
     * When enabled: calls POST /v2/order with the client reference as the token.
     * FixedFloat requires both id and token for order lookup; the client reference
     * is treated as the token here.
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
            // FixedFloat requires both id and token; use client reference as the token
            // The combined execution id format is "id:token". If the reference is a UUID
            // used as the token, we cannot split it — treat as not_found in that case.
            if (! str_contains($clientReference, ':')) {
                $duration = (int) $start->diffInMilliseconds(now());
                return ProviderResponse::failure(
                    provider:    self::IDENTIFIER,
                    operation:   'findByClientReference',
                    data:        ['status' => 'not_found', 'reason' => 'token_format_unsupported'],
                    rawResponse: [],
                    httpStatus:  0,
                    durationMs:  $duration,
                );
            }

            $data     = $this->fetchOrder($clientReference);
            $duration = (int) $start->diffInMilliseconds(now());

            $rawStatus = strtoupper($data['status'] ?? 'NEW');
            $normalizedStatus = self::PROVIDER_STATUS_MAP[$rawStatus] ?? 'reconciliation_required';

            return ProviderResponse::success(
                provider:    self::IDENTIFIER,
                operation:   'findByClientReference',
                data:        [
                    'status'                => 'found',
                    'provider_execution_id' => $clientReference,
                    'normalized_status'     => $normalizedStatus,
                    'raw_status'            => $rawStatus,
                    'client_reference'      => $clientReference,
                ],
                rawResponse: $data,
                httpStatus:  200,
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
