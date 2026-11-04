<?php

namespace App\Services\Blockchain;

use App\Contracts\Blockchain\BlockchainScannerInterface;
use App\Contracts\Blockchain\NormalizedTransaction;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * TatumBlockchainScanner — BlockchainScannerInterface implementation using the Tatum API.
 *
 * Supported networks (initial release):
 *   BTC   — Bitcoin
 *   ETH   — Ethereum mainnet + ERC-20 tokens
 *   TRC20 — Tron mainnet + TRC-20 tokens (maps to Tatum chain "TRON")
 *   BSC   — BNB Smart Chain + BEP-20 tokens
 *
 * Tatum docs:
 *   Subscriptions : POST /v4/subscription
 *   History       : GET  /v4/data/transactions?chain=X&address=Y
 *   Delete sub    : DELETE /v4/subscription/{id}
 *
 * Design rules:
 *   - Never throw — log and return safe defaults on API errors.
 *   - All HTTP calls use a short timeout (config tatum.timeout_seconds).
 *   - Rate-limit awareness: Tatum free tier = 3 RPS. Use withRateLimit().
 *   - Token contract address validation is performed during normalization.
 */
class TatumBlockchainScanner implements BlockchainScannerInterface
{
    private const BASE_URL = 'https://api.tatum.io';

    /**
     * Map from our internal network identifiers to Tatum chain codes.
     * @see https://docs.tatum.io/docs/supported-blockchains
     */
    private const CHAIN_MAP = [
        'BTC'   => 'BTC',
        'ETH'   => 'ETH',
        'TRC20' => 'TRON',
        'TRX'   => 'TRON',
        'BSC'   => 'BSC',
        'BEP20' => 'BSC',
        // Future networks — add here without changing other code
        'MATIC'    => 'MATIC',
        'SOL'      => 'SOL',
        'BASE'     => 'BASE',
        'ARBITRUM' => 'ARBITRUM-ONE',
    ];

    /**
     * Well-known token contracts we accept. Keyed by chain => [symbol => contract].
     * Used to validate token transfers during normalization.
     */
    private const TOKEN_CONTRACTS = [
        'ETH' => [
            'USDT' => '0xdAC17F958D2ee523a2206206994597C13D831ec7',
            'USDC' => '0xA0b86991c6218b36c1d19D4a2e9Eb0cE3606eB48',
        ],
        'TRON' => [
            'USDT' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
            'USDC' => 'TEkxiTehnzSmSe2XqrBj4w32RUN966rdz8',
        ],
        'BSC' => [
            'USDT' => '0x55d398326f99059fF775485246999027B3197955',
            'USDC' => '0x8AC76a51cc950d9822D68b83fE1Ad97B32Cd580d',
            'BUSD' => '0xe9e7CEA3DedcA5984780Bafc599bD69ADd087D56',
        ],
    ];

    public function __construct(
        private readonly string $apiKey,
        private readonly int    $timeoutSeconds = 10,
    ) {}

    // ── Public interface ──────────────────────────────────────────────────────

    public function name(): string
    {
        return 'Tatum';
    }

    /**
     * Subscribe an address for real-time Tatum webhook notifications.
     *
     * Tatum v4 uses separate subscription types per asset class:
     *   INCOMING_NATIVE_TX   — native asset deposits (BTC, ETH, TRX, BNB)
     *   INCOMING_FUNGIBLE_TX — token deposits (USDT, USDC, BEP-20, TRC-20)
     *
     * We subscribe to both so one subscription catches everything.
     * @see https://docs.tatum.io/reference/createsubscriptionv4
     */
    public function subscribeAddress(
        string $address,
        string $networkIdentifier,
        string $webhookUrl,
    ): ?string {
        $chain = $this->resolveChain($networkIdentifier);
        if (! $chain) {
            Log::warning("[Tatum] subscribeAddress: unsupported network '{$networkIdentifier}'");
            return null;
        }

        // Subscribe to native + fungible incoming transfers.
        // We run both and return the fungible subscription ID as the canonical one
        // (most AGIO deposits are token transfers — USDT, USDC).
        $nativeId   = $this->createSubscription($address, $chain, $webhookUrl, 'INCOMING_NATIVE_TX');
        $fungibleId = $this->createSubscription($address, $chain, $webhookUrl, 'INCOMING_FUNGIBLE_TX');

        if ($fungibleId || $nativeId) {
            $id = $fungibleId ?? $nativeId;
            Log::info("[Tatum] subscribeAddress: subscribed {$address} on {$chain} (native={$nativeId} fungible={$fungibleId})");
            return $id;
        }

        return null;
    }

    private function createSubscription(
        string $address,
        string $chain,
        string $webhookUrl,
        string $type,
    ): ?string {
        try {
            $response = $this->http()->post('/v4/subscription', [
                'type' => $type,
                'attr' => [
                    'chain'   => $chain,
                    'address' => $address,
                    'url'     => $webhookUrl,
                ],
            ]);

            if (! $response->successful()) {
                Log::error("[Tatum] createSubscription({$type}) failed", [
                    'chain'  => $chain,
                    'address' => $address,
                    'status' => $response->status(),
                    'body'   => $response->body(),
                ]);
                return null;
            }

            return (string) ($response->json('id') ?? '');
        } catch (\Throwable $e) {
            Log::error("[Tatum] createSubscription({$type}) exception: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Cancel a Tatum address subscription.
     * @see https://docs.tatum.io/reference/deletesubscriptionv4
     */
    public function unsubscribeAddress(string $subscriptionId, string $networkIdentifier): bool
    {
        try {
            $response = $this->http()->delete("/v4/subscription/{$subscriptionId}");

            if ($response->successful()) {
                Log::info("[Tatum] unsubscribeAddress: cancelled sub {$subscriptionId}");
                return true;
            }

            Log::warning('[Tatum] unsubscribeAddress failed', [
                'subscription_id' => $subscriptionId,
                'status'          => $response->status(),
            ]);
            return false;
        } catch (\Throwable $e) {
            Log::error('[Tatum] unsubscribeAddress exception: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Fetch recent incoming transactions for an address.
     *
     * Uses Tatum Data API transaction history.
     * @see https://docs.tatum.io/reference/gettransactionhistoryv4
     *
     * @return NormalizedTransaction[]
     */
    public function getIncomingTransactions(
        string $address,
        string $networkIdentifier,
        int    $limit = 20,
    ): array {
        $chain = $this->resolveChain($networkIdentifier);
        if (! $chain) {
            return [];
        }

        try {
            $response = $this->http()->get('/v4/data/transactions', [
                'chain'          => $chain,
                'address'        => $address,
                'transactionDirection' => 'incoming',
                'pageSize'       => min($limit, 50),
                'sort'           => 'DESC',
            ]);

            if (! $response->successful()) {
                Log::warning('[Tatum] getIncomingTransactions failed', [
                    'network' => $networkIdentifier,
                    'address' => $address,
                    'status'  => $response->status(),
                ]);
                return [];
            }

            $items = $response->json() ?? [];
            if (! is_array($items)) {
                return [];
            }

            $txns = [];
            $index = 0;
            foreach ($items as $item) {
                $tx = $this->normalizeHistoryItem($item, $networkIdentifier, $address, $index++);
                if ($tx !== null) {
                    $txns[] = $tx;
                }
            }

            return $txns;
        } catch (\Throwable $e) {
            Log::error('[Tatum] getIncomingTransactions exception: ' . $e->getMessage(), [
                'network' => $networkIdentifier,
                'address' => $address,
            ]);
            return [];
        }
    }

    /**
     * Normalize a raw Tatum webhook payload into a NormalizedTransaction.
     *
     * Tatum v4 sends payloads in two shapes depending on account creation date:
     *
     * NEW format (accounts after March 19 2026 — this account):
     * {
     *   "data": {
     *     "txId": "...",
     *     "blockNumber": 12345,
     *     "blockTimestamp": 1699123456,
     *     "currency": "USDT",
     *     "from": "sender",
     *     "to":   "recipient",
     *     "value": "1000000000",          ← raw integer units
     *     "contractAddress": "...",
     *     "tokenMetadata": { "decimals": 6, "symbol": "USDT" },
     *     "subscriptionType": "INCOMING_FUNGIBLE_TX"
     *   }
     * }
     *
     * LEGACY format (accounts before March 19 2026):
     * {
     *   "txId":    "...",
     *   "address": "recipient",
     *   "counterAddress": "sender",
     *   "asset":   "USDT",
     *   "amount":  "1000.000000",         ← already decimal
     *   "blockNumber": 12345,
     *   "tokenAddress": "...",
     * }
     */
    public function normalizeWebhookPayload(array $payload, string $networkIdentifier): ?NormalizedTransaction
    {
        // Detect new-format payload (wrapped in "data" key)
        if (isset($payload['data']) && is_array($payload['data'])) {
            return $this->normalizeNewFormatPayload($payload['data'], $networkIdentifier);
        }

        // Legacy format — flat structure
        return $this->normalizeLegacyPayload($payload, $networkIdentifier);
    }

    private function normalizeNewFormatPayload(array $data, string $networkIdentifier): ?NormalizedTransaction
    {
        $txHash = $data['txId'] ?? null;
        if (empty($txHash)) {
            Log::warning('[Tatum] normalizeNewFormatPayload: missing txId', $data);
            return null;
        }

        $toAddr      = $data['to']   ?? '';
        $fromAddr    = $data['from'] ?? '';
        $rawValue    = (string) ($data['value'] ?? '0');
        $contract    = $data['contractAddress'] ?? null;
        $decimals    = (int) ($data['tokenMetadata']['decimals'] ?? 18);
        $symbol      = strtoupper($data['tokenMetadata']['symbol'] ?? $data['currency'] ?? '');
        $blockHeight = (int) ($data['blockNumber'] ?? 0);

        if (empty($rawValue) || $rawValue === '0') {
            return null;
        }

        // Convert raw integer units to decimal string using token decimals
        $amount = $this->rawToDecimal($rawValue, $decimals);

        // Validate known token contracts
        $chain = $this->resolveChain($networkIdentifier) ?? '';
        if ($contract && ! $this->isKnownTokenContract($contract, $chain, $symbol)) {
            Log::warning('[Tatum] normalizeNewFormatPayload: unknown token contract', [
                'contract' => $contract, 'symbol' => $symbol, 'chain' => $chain,
            ]);
            return null;
        }

        return new NormalizedTransaction(
            txHash:            $txHash,
            amount:            $amount,
            currencyCode:      $symbol,
            networkIdentifier: $networkIdentifier,
            toAddress:         $toAddr,
            fromAddress:       $fromAddr,
            confirmations:     0, // v4 new format doesn't include confirmations at delivery
            blockHeight:       $blockHeight,
            contractAddress:   $contract,
            transferIndex:     0,
            rawData:           $data,
        );
    }

    private function normalizeLegacyPayload(array $payload, string $networkIdentifier): ?NormalizedTransaction
    {
        $txHash = $payload['txId'] ?? $payload['hash'] ?? null;
        if (empty($txHash)) {
            Log::warning('[Tatum] normalizeLegacyPayload: missing txId', $payload);
            return null;
        }

        $amount   = (string) ($payload['amount'] ?? '0');
        $asset    = strtoupper($payload['asset'] ?? '');
        $toAddr   = $payload['address'] ?? '';
        $fromAddr = $payload['counterAddress'] ?? '';
        $contract = $payload['tokenAddress'] ?? null;

        if (empty($amount) || $amount === '0') {
            return null;
        }

        $chain = $this->resolveChain($networkIdentifier) ?? '';
        if ($contract && ! $this->isKnownTokenContract($contract, $chain, $asset)) {
            Log::warning('[Tatum] normalizeLegacyPayload: unknown token contract', [
                'contract' => $contract, 'asset' => $asset, 'chain' => $chain,
            ]);
            return null;
        }

        return new NormalizedTransaction(
            txHash:            $txHash,
            amount:            $this->normalizeAmount($amount, $asset, $contract),
            currencyCode:      $asset,
            networkIdentifier: $networkIdentifier,
            toAddress:         $toAddr,
            fromAddress:       $fromAddr,
            confirmations:     (int) ($payload['confirmations'] ?? 0),
            blockHeight:       (int) ($payload['blockNumber'] ?? 0),
            contractAddress:   $contract,
            transferIndex:     0,
            rawData:           $payload,
        );
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Normalize a single item from the Tatum transaction history API.
     */
    private function normalizeHistoryItem(
        array  $item,
        string $networkIdentifier,
        string $expectedAddress,
        int    $index,
    ): ?NormalizedTransaction {
        $txHash = $item['hash'] ?? $item['txId'] ?? null;
        if (empty($txHash)) {
            return null;
        }

        // Only include transactions where the expected address is the destination
        $toAddr = $item['to'] ?? $item['address'] ?? '';
        if (strtolower($toAddr) !== strtolower($expectedAddress)) {
            return null;
        }

        $amount       = (string) ($item['amount'] ?? $item['value'] ?? '0');
        $asset        = strtoupper($item['asset'] ?? $item['symbol'] ?? '');
        $fromAddr     = $item['from'] ?? $item['counterAddress'] ?? '';
        $confirmations = (int) ($item['confirmations'] ?? 0);
        $blockHeight  = (int) ($item['blockNumber'] ?? 0);
        $contract     = $item['tokenAddress'] ?? $item['contractAddress'] ?? null;

        $chain = $this->resolveChain($networkIdentifier) ?? '';

        if ($contract && ! $this->isKnownTokenContract($contract, $chain, $asset)) {
            return null;
        }

        if (empty($amount) || $amount === '0') {
            return null;
        }

        return new NormalizedTransaction(
            txHash:            $txHash,
            amount:            $this->normalizeAmount($amount, $asset, $contract),
            currencyCode:      $asset,
            networkIdentifier: $networkIdentifier,
            toAddress:         $toAddr,
            fromAddress:       $fromAddr,
            confirmations:     $confirmations,
            blockHeight:       $blockHeight,
            contractAddress:   $contract,
            transferIndex:     $index,
            rawData:           $item,
        );
    }

    /**
     * Resolve our internal network identifier to a Tatum chain code.
     * Returns null when unsupported.
     */
    private function resolveChain(string $networkIdentifier): ?string
    {
        return self::CHAIN_MAP[strtoupper($networkIdentifier)] ?? null;
    }

    /**
     * Validate a token contract address against our known-good list.
     * Accepts any contract when the chain+asset combo is not in our list
     * (i.e. we only reject explicitly unknown contracts for whitelisted assets).
     */
    private function isKnownTokenContract(string $contract, string $chain, string $asset): bool
    {
        $chain = strtoupper($chain);
        $asset = strtoupper($asset);

        if (! isset(self::TOKEN_CONTRACTS[$chain])) {
            // Chain not in our whitelist — accept (future networks)
            return true;
        }

        if (! isset(self::TOKEN_CONTRACTS[$chain][$asset])) {
            // Asset not in our whitelist for this chain — accept
            return true;
        }

        // Asset IS in our whitelist — contract must match exactly (case-insensitive for EVM)
        $expected = self::TOKEN_CONTRACTS[$chain][$asset];

        // EVM chains use hex addresses — compare case-insensitively
        if (str_starts_with($expected, '0x')) {
            return strtolower($contract) === strtolower($expected);
        }

        // Tron base58 addresses — case-sensitive
        return $contract === $expected;
    }

    /**
     * Convert raw integer token units to a human-readable decimal string.
     * e.g. "1000000000" with 6 decimals → "1000.000000"
     */
    private function rawToDecimal(string $rawValue, int $decimals): string
    {
        if ($decimals === 0) {
            return $rawValue;
        }
        // Use bcmath to avoid float precision loss
        $divisor = bcpow('10', (string) $decimals, 0);
        $result  = bcdiv($rawValue, $divisor, $decimals);
        return $result;
    }

    /**
     * Normalize an amount string — strip scientific notation, ensure 8dp.
     * Tatum may return amounts in scientific notation for small values.
     */
    private function normalizeAmount(string $amount, string $asset, ?string $contract): string
    {
        // Handle scientific notation (e.g. "1e-8")
        if (str_contains(strtolower($amount), 'e')) {
            $amount = number_format((float) $amount, 8, '.', '');
        }

        // Ensure minimum precision
        if (! str_contains($amount, '.')) {
            $amount .= '.00000000';
        }

        return $amount;
    }

    /** Build an authenticated HTTP client for Tatum. */
    private function http(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::baseUrl(self::BASE_URL)
            ->withHeaders(['x-api-key' => $this->apiKey])
            ->timeout($this->timeoutSeconds)
            ->acceptJson();
    }
}
