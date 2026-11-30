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
use Illuminate\Support\Str;

/**
 * ChangellyProvider — adapter for the Changelly Exchange API v2.
 *
 * Official docs: https://docs.changelly.com/
 *
 * Authentication (RSA-SHA256):
 *   - Every request body is signed with the private key (PKCS8 DER, hex-encoded).
 *   - X-Api-Key  = base64(SHA256(public key DER bytes))
 *   - X-Api-Signature = base64(RSA-SHA256 signature of the JSON body)
 *
 * All requests use JSON-RPC 2.0 over POST https://api.changelly.com/v2
 *
 * Key flow used:
 *   getExchangeAmount → getQuote()
 *   createTransaction → createExecution() + getDepositInstructions()
 *   getStatus         → getExecutionStatus()
 *   getTransactions   → getSettlementStatus()
 *
 * Security rules:
 *   - Private key lives in .env / secrets manager only. Never logged.
 *   - Public key (API key header) is the SHA256 hash of the public key DER.
 *   - Credentials never passed to adapters via constructor args.
 */
class ChangellyProvider implements LiquidityProviderInterface
{
    public const IDENTIFIER = 'changelly';

    private const BASE_URL  = 'https://api.changelly.com/v2';
    private const RPC_ID    = 'paymentexchange';

    /**
     * Maps our internal network identifiers to Changelly currency tickers.
     * Changelly encodes both asset and network in a single ticker string.
     *
     * Format: ASSET_NETWORK => changelly_ticker
     */
    private const TICKER_MAP = [
        // USDT variants
        'USDT_TRC20'    => 'usdttrx',
        'USDT_ERC20'    => 'usdterc20',
        'USDT_BEP20'    => 'usdtbsc',
        'USDT_SOL'      => 'usdtsol',
        'USDT_MATIC'    => 'usdtpolygon',
        'USDT_ARB'      => 'usdtarb',
        'USDT_OP'       => 'usdtop',
        // USDC variants
        'USDC_ERC20'    => 'usdcerc20',
        'USDC_TRC20'    => 'usdctrx',
        'USDC_BEP20'    => 'usdcbsc',
        'USDC_SOL'      => 'usdcsol',
        'USDC_MATIC'    => 'usdcpolygon',
        'USDC_ARB'      => 'usdcarb',
        'USDC_OP'       => 'usdcop',
        // Native assets (no network suffix needed)
        'BTC_'          => 'btc',
        'ETH_'          => 'eth',
        'ETH_ERC20'     => 'eth',
        'BNB_BEP20'     => 'bnbbsc',
        'LTC_'          => 'ltc',
        'XRP_'          => 'xrp',
        'SOL_'          => 'sol',
        'MATIC_MATIC'   => 'matic',
        'AVAX_AVAX'     => 'avax',
    ];

    // ── LiquidityProviderInterface ────────────────────────────────────────────

    public function identifier(): string
    {
        return self::IDENTIFIER;
    }

    /**
     * Get an estimated exchange amount from Changelly.
     *
     * Uses getExchangeAmount (float/standard rate).
     * Returns fields conforming to LiquidityProviderInterface shape.
     */
    public function getQuote(array $request): array
    {
        $fromTicker = $this->resolveTicker($request['sell_asset'], $request['sell_network'] ?? '');
        $toTicker   = $this->resolveTicker($request['buy_asset'],  $request['buy_network']  ?? '');

        $response = $this->rpc('getExchangeAmount', [
            'from'       => $fromTicker,
            'to'         => $toTicker,
            'amountFrom' => (string) $request['sell_amount'],
        ]);

        $data = $response->json('result');

        // getExchangeAmount returns an array; take first element
        if (is_array($data) && isset($data[0])) {
            $data = $data[0];
        }

        if (empty($data) || ! isset($data['amountTo'])) {
            throw new ProviderException(
                'Changelly did not return an exchange amount.',
                self::IDENTIFIER,
                $data,
            );
        }

        $buyAmount   = (string) $data['amountTo'];
        $networkFee  = (string) ($data['networkFee'] ?? '0');
        $rate        = (string) ($data['rate'] ?? $this->safeRate($request['sell_amount'], $buyAmount));

        // Synthetic quote ID — Changelly float-rate has no server-side quote ID
        $ttl = (int) config('providers.changelly.quote_ttl_seconds', 30);
        $providerQuoteId = hash('sha256', json_encode([
            'from'   => $fromTicker,
            'to'     => $toTicker,
            'amount' => $request['sell_amount'],
            'time'   => time(),
        ]));

        return [
            'provider_quote_id' => $providerQuoteId,
            'sell_amount'       => (string) $request['sell_amount'],
            'buy_amount'        => $buyAmount,
            'provider_fee'      => (string) ($data['fee'] ?? '0'),
            'network_cost'      => $networkFee,
            'rate'              => $rate,
            'expires_at'        => now()->addSeconds($ttl),
            'raw'               => $data,
        ];
    }

    /**
     * Changelly float-rate does not support server-side quote locking.
     * Returns same quote ID with refreshed TTL.
     */
    public function lockQuote(string $providerQuoteId): array
    {
        $ttl = (int) config('providers.changelly.quote_ttl_seconds', 30);

        return [
            'provider_quote_id' => $providerQuoteId,
            'locked_until'      => now()->addSeconds($ttl),
        ];
    }

    /**
     * Create a Changelly floating-rate transaction.
     *
     * Uses createTransaction method. Returns payinAddress as the deposit address.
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

        $fromTicker = $this->resolveTicker(
            $sellCurrency->code,
            $order->sellNetwork?->identifier ?? ''
        );
        $toTicker = $this->resolveTicker(
            $buyCurrency->code,
            $order->buyNetwork?->identifier ?? ''
        );

        $params = [
            'from'       => $fromTicker,
            'to'         => $toTicker,
            'amountFrom' => (string) $order->sell_amount,
            'address'    => $order->destination_address,
        ];

        if (! empty($order->destination_memo)) {
            $params['extraId'] = $order->destination_memo;
        }

        $response = $this->rpc('createTransaction', $params);
        $data     = $response->json('result');

        if (empty($data) || empty($data['id'])) {
            throw new ProviderException(
                'Changelly did not return a transaction ID.',
                self::IDENTIFIER,
                $data,
            );
        }

        return [
            'provider_execution_id' => (string) $data['id'],
            'status'                => 'pending',
            'raw'                   => $data,
        ];
    }

    /**
     * Get deposit instructions from the persisted Changelly transaction.
     * The payinAddress is returned in the createTransaction response and
     * stored in provider_executions.raw_response. We re-fetch via getTransactions
     * to ensure freshness.
     */
    public function getDepositInstructions(Order $order): array
    {
        if (empty($order->provider_execution_id)) {
            throw new ProviderFatalException(
                'Order has no provider_execution_id. Call createExecution first.',
                self::IDENTIFIER,
            );
        }

        $response = $this->rpc('getTransactions', ['id' => $order->provider_execution_id]);
        $txList   = $response->json('result');

        $tx = is_array($txList) ? ($txList[0] ?? null) : null;

        if (empty($tx)) {
            throw new ProviderException(
                "Changelly: transaction {$order->provider_execution_id} not found.",
                self::IDENTIFIER,
            );
        }

        return [
            'address'    => $tx['payinAddress']  ?? '',
            'memo'       => $tx['payinExtraId']  ?? null,
            'asset'      => $order->sellCurrency?->code,
            'network'    => $order->sellNetwork?->identifier,
            'expires_at' => null, // float-rate addresses don't expire
            'raw'        => $tx,
        ];
    }

    /**
     * Get execution status via Changelly's getStatus method.
     */
    public function getExecutionStatus(string $providerExecutionId): array
    {
        $response = $this->rpc('getStatus', ['id' => $providerExecutionId]);
        $status   = $response->json('result');

        if (! is_string($status)) {
            throw new ProviderException(
                'Changelly getStatus returned unexpected format.',
                self::IDENTIFIER,
                ['raw_result' => $status],
            );
        }

        return [
            'provider_execution_id' => $providerExecutionId,
            'status'                => $this->mapStatus($status),
            'raw'                   => ['changelly_status' => $status],
        ];
    }

    /**
     * Get settlement status and txid via getTransactions.
     */
    public function getSettlementStatus(string $providerExecutionId): array
    {
        $response = $this->rpc('getTransactions', ['id' => $providerExecutionId]);
        $txList   = $response->json('result');
        $tx       = is_array($txList) ? ($txList[0] ?? null) : null;

        if (empty($tx)) {
            return ['settlement_txid' => null, 'status' => 'pending', 'raw' => []];
        }

        $changellyStatus = $tx['status'] ?? 'waiting';
        $ourStatus       = $this->mapStatus($changellyStatus);
        $txid            = $tx['payoutHash'] ?? null;

        return [
            'settlement_txid' => $txid,
            'status'          => $ourStatus,
            'raw'             => $tx,
        ];
    }

    /**
     * Changelly supports cancellation only by contacting support.
     * There is no public cancel API endpoint.
     */
    public function cancelExecution(string $providerExecutionId): array
    {
        Log::warning(
            "ChangellyProvider: cancelExecution called for {$providerExecutionId}. " .
            'Changelly has no public cancellation API. Contact Changelly support.'
        );

        return [
            'cancelled' => false,
            'raw'       => ['note' => 'Changelly does not support API cancellation.'],
        ];
    }

    public function isAvailable(): bool
    {
        return (bool) config('providers.changelly.enabled', false);
    }

    /**
     * Fetch all currencies supported by Changelly.
     */
    public function getCurrencies(): array
    {
        $response = $this->rpc('getCurrencies', []);
        $result   = $response->json('result');

        if (! is_array($result)) {
            throw new ProviderException(
                'Changelly getCurrencies: unexpected response format.',
                self::IDENTIFIER,
                ['raw' => $result],
            );
        }

        $normalized = [];

        foreach ($result as $c) {
            $ticker  = strtolower(trim($c['ticker'] ?? $c['name'] ?? ''));
            $name    = trim($c['fullName'] ?? $c['name'] ?? $ticker);
            $enabled = (bool) ($c['enabled'] ?? true);

            if (empty($ticker)) {
                continue;
            }

            $normalized[] = [
                'ticker'  => $ticker,
                'network' => $ticker,
                'name'    => $name,
                'enabled' => $enabled,
            ];
        }

        return $normalized;
    }

    /**
     * Fetch all supported trading pairs from Changelly.
     */
    public function getPairs(): array
    {
        $response = $this->rpc('getPairs', []);
        $result   = $response->json('result');

        if (! is_array($result)) {
            $currencies = $this->getCurrencies();
            $pairs      = [];

            foreach ($currencies as $from) {
                foreach ($currencies as $to) {
                    if ($from['ticker'] === $to['ticker']) {
                        continue;
                    }
                    $pairs[] = [
                        'from_ticker'  => $from['ticker'],
                        'from_network' => $from['ticker'],
                        'to_ticker'    => $to['ticker'],
                        'to_network'   => $to['ticker'],
                    ];
                }
            }

            return $pairs;
        }

        $normalized = [];

        foreach ($result as $pair) {
            $from = strtolower(trim($pair['from'] ?? ''));
            $to   = strtolower(trim($pair['to']   ?? ''));

            if (empty($from) || empty($to)) {
                continue;
            }

            $normalized[] = [
                'from_ticker'  => $from,
                'from_network' => $from,
                'to_ticker'    => $to,
                'to_network'   => $to,
            ];
        }

        return $normalized;
    }

    // ── FE-M06: client reference lookup ──────────────────────────────────────

    /**
     * Whether Changelly supports lookup by our client reference.
     * Defaults to false until confirmed via CHANGELLY_LOOKUP_BY_CLIENT_REF=true.
     */
    public function supportsClientReferenceLookup(): bool
    {
        return (bool) config('providers.changelly.capabilities.lookup_by_client_reference', false);
    }

    /**
     * Look up a Changelly transaction by our client reference UUID.
     *
     * When enabled: calls getTransactions RPC with the client reference as
     * the external id field. Returns 'found' or 'not_found' ProviderResponse.
     *
     * @throws ProviderLookupNotSupportedException when capability is not enabled.
     * @throws ProviderException on transient failures.
     */
    public function findExecutionByClientReference(string $clientReference): ProviderResponse
    {
        if (! $this->supportsClientReferenceLookup()) {
            throw new ProviderLookupNotSupportedException(self::IDENTIFIER);
        }

        $start    = now();
        $response = $this->rpc('getTransactions', ['externalId' => $clientReference]);
        $txList   = $response->json('result');
        $duration = (int) $start->diffInMilliseconds(now());

        $tx = is_array($txList) ? ($txList[0] ?? null) : null;

        if (empty($tx)) {
            return ProviderResponse::failure(
                provider:    self::IDENTIFIER,
                operation:   'findByClientReference',
                data:        ['status' => 'not_found'],
                rawResponse: [],
                httpStatus:  $response->status(),
                durationMs:  $duration,
            );
        }

        $rawStatus        = $tx['status'] ?? 'waiting';
        $normalizedStatus = self::PROVIDER_STATUS_MAP[strtolower($rawStatus)] ?? 'reconciliation_required';

        return ProviderResponse::success(
            provider:    self::IDENTIFIER,
            operation:   'findByClientReference',
            data:        [
                'status'                => 'found',
                'provider_execution_id' => $tx['id'] ?? null,
                'normalized_status'     => $normalizedStatus,
                'raw_status'            => $rawStatus,
                'client_reference'      => $clientReference,
            ],
            rawResponse: $tx,
            httpStatus:  $response->status(),
            durationMs:  $duration,
        );
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Execute a JSON-RPC 2.0 request against the Changelly API.
     *
     * @throws ProviderException on recoverable errors (5xx, 429, connection)
     * @throws ProviderFatalException on non-retryable errors (4xx, JSON-RPC error codes)
     */
    private function rpc(string $method, array $params = []): Response
    {
        $body = json_encode([
            'jsonrpc' => '2.0',
            'id'      => self::RPC_ID,
            'method'  => $method,
            'params'  => $params,
        ]);

        try {
            $response = Http::withHeaders([
                'Content-Type'      => 'application/json',
                'X-Api-Key'         => $this->apiKeyHeader(),
                'X-Api-Signature'   => $this->sign($body),
            ])
            ->timeout((int) config('providers.changelly.timeout_ms', 10000) / 1000)
            ->withBody($body, 'application/json')
            ->post(self::BASE_URL);

        } catch (ConnectionException $e) {
            throw new ProviderException(
                "Changelly connection error: {$e->getMessage()}",
                self::IDENTIFIER,
                null, 0, $e,
            );
        }

        // HTTP-level errors
        if ($response->status() === 429) {
            throw new ProviderException(
                "Changelly rate limit exceeded.",
                self::IDENTIFIER,
                $response->json(),
            );
        }

        if ($response->serverError()) {
            throw new ProviderException(
                "Changelly server error: HTTP {$response->status()}",
                self::IDENTIFIER,
                $response->json(),
            );
        }

        if ($response->clientError()) {
            $msg = $response->json('error.message') ?? "HTTP {$response->status()}";
            throw new ProviderFatalException($msg, self::IDENTIFIER, $response->json());
        }

        // JSON-RPC application-level errors
        $error = $response->json('error');
        if ($error) {
            $code    = (int)    ($error['code']    ?? 0);
            $message = (string) ($error['message'] ?? 'Unknown Changelly error');

            // -32603 = internal/rate-limit — recoverable
            if ($code === -32603) {
                throw new ProviderException("Changelly: {$message}", self::IDENTIFIER, $error);
            }

            // -32602 = invalid params / unsupported pair — fatal
            throw new ProviderFatalException("Changelly: {$message}", self::IDENTIFIER, $error);
        }

        return $response;
    }

    /**
     * Build the X-Api-Key header: base64(SHA256(public key DER bytes)).
     */
    private function apiKeyHeader(): string
    {
        $privateKeyHex = config('providers.changelly.private_key', '');

        if (empty($privateKeyHex)) {
            throw new ProviderFatalException(
                'Changelly private key is not configured. Set CHANGELLY_PRIVATE_KEY in .env.',
                self::IDENTIFIER,
            );
        }

        try {
            $pem = "-----BEGIN PRIVATE KEY-----\n"
                . chunk_split(base64_encode(hex2bin($privateKeyHex)), 64, "\n")
                . "-----END PRIVATE KEY-----\n";

            $privateKeyResource = openssl_pkey_get_private($pem);

            if (! $privateKeyResource) {
                throw new \RuntimeException('Failed to parse Changelly private key. Ensure CHANGELLY_PRIVATE_KEY is a valid PKCS#8 DER hex.');
            }

            $publicDer = $this->publicKeyToDer($privateKeyResource);
            $apiKey    = base64_encode(hash('sha256', $publicDer, true));

            return $apiKey;

        } catch (\Throwable $e) {
            throw new ProviderFatalException(
                "Changelly key error: {$e->getMessage()}",
                self::IDENTIFIER,
            );
        }
    }

    /**
     * Sign the request body with RSA-SHA256 using the private key.
     * Returns base64-encoded signature.
     */
    private function sign(string $body): string
    {
        $privateKeyHex = config('providers.changelly.private_key', '');

        if (empty($privateKeyHex)) {
            throw new ProviderFatalException(
                'Changelly private key is not configured.',
                self::IDENTIFIER,
            );
        }

        try {
            $pem = "-----BEGIN PRIVATE KEY-----\n"
                . chunk_split(base64_encode(hex2bin($privateKeyHex)), 64, "\n")
                . "-----END PRIVATE KEY-----\n";

            $privateKey = openssl_pkey_get_private($pem);

            if (! $privateKey) {
                throw new \RuntimeException('Cannot load Changelly private key for signing.');
            }

            $signature = '';
            $success   = openssl_sign($body, $signature, $privateKey, OPENSSL_ALGO_SHA256);

            if (! $success) {
                throw new \RuntimeException('openssl_sign failed for Changelly request.');
            }

            return base64_encode($signature);

        } catch (\Throwable $e) {
            throw new ProviderFatalException(
                "Changelly signing error: {$e->getMessage()}",
                self::IDENTIFIER,
            );
        }
    }

    /**
     * Export the public key portion of the private key as DER bytes.
     */
    private function publicKeyToDer($privateKeyResource): string
    {
        $publicKey = openssl_pkey_get_details($privateKeyResource);
        $pubPem    = $publicKey['key'];  // PEM-encoded public key

        // Strip PEM headers and decode
        $pubPem  = preg_replace('/-----[^-]+-----/', '', $pubPem);
        $pubPem  = str_replace(["\n", "\r", ' '], '', $pubPem);
        $der     = base64_decode($pubPem);

        return $der;
    }

    /**
     * Resolve an asset+network pair to a Changelly ticker.
     */
    private function resolveTicker(string $assetCode, string $networkIdentifier): string
    {
        $key = strtoupper($assetCode) . '_' . strtoupper($networkIdentifier);

        if (isset(self::TICKER_MAP[$key])) {
            return self::TICKER_MAP[$key];
        }

        $keyNoNetwork = strtoupper($assetCode) . '_';
        if (isset(self::TICKER_MAP[$keyNoNetwork])) {
            return self::TICKER_MAP[$keyNoNetwork];
        }

        return strtolower($assetCode);
    }

    /**
     * Map Changelly status strings to our internal vocabulary.
     *
     * PUBLIC so LiquidityRouter::normalizeProviderStatus() can access it.
     */
    public const PROVIDER_STATUS_MAP = [
        'new'        => 'pending',
        'waiting'    => 'pending',
        'confirming' => 'pending',
        'exchanging' => 'pending',
        'hold'       => 'provider_hold',
        'sending'    => 'settlement_pending',
        'finished'   => 'completed',
        'failed'     => 'failed',
        'refunded'   => 'failed',
        'overdue'    => 'failed',
        'expired'    => 'failed',
    ];

    private function mapStatus(string $changellyStatus): string
    {
        return self::PROVIDER_STATUS_MAP[strtolower($changellyStatus)] ?? 'pending';
    }

    private function safeRate(string $sellAmount, string $buyAmount): string
    {
        if (bccomp($sellAmount, '0', 8) === 0) return '0.00000000';
        return bcdiv($buyAmount, $sellAmount, 8);
    }
}
