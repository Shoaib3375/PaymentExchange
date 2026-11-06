<?php

namespace App\Services\Blockchain;

use App\Contracts\Blockchain\BlockchainScannerInterface;
use App\Contracts\Blockchain\NormalizedTransaction;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * TatumBlockchainScanner — Tatum v4 implementation of BlockchainScannerInterface.
 *
 * Supported networks (M18 initial release):
 *   BTC     — Bitcoin (native only)
 *   ETH     — Ethereum + ERC-20 (USDT, USDC)
 *   TRON    — Tron + TRC-20 (USDT, USDC)
 *   BSC     — BNB Smart Chain + BEP-20 (USDT, USDC, BUSD)
 *   POLYGON — Polygon PoS + ERC-20-compatible (USDT, USDC); native = POL
 *   SOLANA  — Solana + SPL (USDT, USDC)
 *
 * Network config and token registry live in config/tatum.php → networks[].
 * To add a network: add an entry to config/tatum.php only — no code change needed.
 *
 * Design rules:
 *   - Never throw — log and return safe defaults on API errors.
 *   - Token contract/mint validation uses config, not hardcoded constants.
 *   - Solana-specific normalization handles SPL token accounts, lamports, slots.
 *   - Both new-format (data{}) and legacy flat webhook payloads are handled.
 */
class TatumBlockchainScanner implements BlockchainScannerInterface
{
    private const BASE_URL = 'https://api.tatum.io';

    /**
     * Maps our canonical network IDs to Tatum chain codes.
     * Source of truth is config/tatum.php → networks[X][chain].
     * This map provides a fast lookup without booting the config system.
     */
    private const CHAIN_MAP = [
        // Canonical identifiers
        'BTC'     => 'BTC',
        'ETH'     => 'ETH',
        'TRON'    => 'TRON',
        'BSC'     => 'BSC',
        'POLYGON' => 'POLYGON',
        'SOLANA'  => 'SOL',

        // Legacy / alias identifiers (kept for backward compat with existing orders)
        'TRC20'    => 'TRON',
        'TRX'      => 'TRON',
        'BEP20'    => 'BSC',
        'MATIC'    => 'POLYGON',
        'SOL'      => 'SOL',
        'BASE'     => 'BASE',
        'ARBITRUM' => 'ARBITRUM-ONE',
    ];

    public function __construct(
        private readonly string $apiKey,
        private readonly int    $timeoutSeconds = 10,
    ) {}

    public function name(): string
    {
        return 'Tatum';
    }

    // ── Subscriptions ─────────────────────────────────────────────────────────

    /**
     * Subscribe an address for real-time webhooks.
     * Registers both INCOMING_NATIVE_TX and INCOMING_FUNGIBLE_TX per network config.
     * Returns the canonical (fungible) subscription ID, or null on failure.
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

        $subTypes = $this->networkConfig($networkIdentifier)['tatum_sub_types']
            ?? ['INCOMING_NATIVE_TX', 'INCOMING_FUNGIBLE_TX'];

        $ids = [];
        foreach ($subTypes as $type) {
            $id = $this->createSubscription($address, $chain, $webhookUrl, $type);
            if ($id) {
                $ids[$type] = $id;
            }
        }

        if (empty($ids)) {
            return null;
        }

        $canonical = $ids['INCOMING_FUNGIBLE_TX'] ?? reset($ids);
        Log::info("[Tatum] subscribeAddress: {$address} on {$chain}", ['ids' => $ids]);
        return $canonical;
    }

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

    // ── Transaction history ───────────────────────────────────────────────────

    /**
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
                'chain'                => $chain,
                'address'              => $address,
                'transactionDirection' => 'incoming',
                'pageSize'             => min($limit, 50),
                'sort'                 => 'DESC',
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
            foreach ($items as $index => $item) {
                $tx = $this->normalizeHistoryItem($item, $networkIdentifier, $address, $index);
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

    // ── Webhook normalization ─────────────────────────────────────────────────

    /**
     * Normalize a raw Tatum webhook payload.
     *
     * Tatum v4 delivers in two shapes:
     *   NEW  (accounts created after Mar 19 2026): { "data": { ... } }
     *   LEGACY (before Mar 19 2026): flat { "txId": ..., "address": ... }
     */
    public function normalizeWebhookPayload(array $payload, string $networkIdentifier): ?NormalizedTransaction
    {
        if (isset($payload['data']) && is_array($payload['data'])) {
            return $this->normalizeNewFormat($payload['data'], $networkIdentifier);
        }
        return $this->normalizeLegacyFormat($payload, $networkIdentifier);
    }

    // ── Private: new-format normalization ─────────────────────────────────────

    private function normalizeNewFormat(array $data, string $networkIdentifier): ?NormalizedTransaction
    {
        $txHash = $data['txId'] ?? null;
        if (empty($txHash)) {
            Log::warning('[Tatum] normalizeNewFormat: missing txId', ['network' => $networkIdentifier]);
            return null;
        }

        $chain       = strtoupper($this->resolveChain($networkIdentifier) ?? '');
        $isSolana    = ($chain === 'SOL');
        $toAddr      = $data['to']   ?? '';
        $fromAddr    = $data['from'] ?? '';
        $rawValue    = (string) ($data['value'] ?? '0');
        $contract    = $data['contractAddress'] ?? null;
        $decimals    = (int) ($data['tokenMetadata']['decimals'] ?? ($isSolana ? 9 : 18));
        $symbol      = strtoupper($data['tokenMetadata']['symbol'] ?? $data['currency'] ?? '');
        $blockNum    = (int) ($data['blockNumber'] ?? 0);
        $blockHash   = $data['blockHash'] ?? null;
        $timestamp   = isset($data['blockTimestamp']) ? (int) $data['blockTimestamp'] : null;
        $isSuccess   = ($data['status'] ?? 'success') !== 'failed';

        if ($rawValue === '0' || $rawValue === '') {
            return null;
        }

        // Solana: toAddress is a token account — owner wallet is what we stored as deposit_address
        // Tatum v4 may provide ownerAddress separately; fall back to toAddress
        if ($isSolana) {
            $toAddr = $data['ownerAddress'] ?? $data['destinationOwner'] ?? $toAddr;
        }

        $amount      = $this->rawToDecimal($rawValue, $decimals);
        $txType      = $contract ? 'token' : 'native';

        // Validate token contract / SPL mint
        $canonicalNet = $this->canonicalNetwork($networkIdentifier);
        if ($contract && ! $this->isValidTokenContract($contract, $canonicalNet, $symbol)) {
            Log::warning('[Tatum] normalizeNewFormat: unknown token contract/mint', [
                'contract' => $contract, 'symbol' => $symbol, 'network' => $canonicalNet,
            ]);
            return null;
        }

        return new NormalizedTransaction(
            network:            $canonicalNet,
            txHash:             $txHash,
            transferIndex:      0,
            fromAddress:        $fromAddr,
            toAddress:          $toAddr,
            amount:             $amount,
            assetSymbol:        $symbol,
            tokenContractOrMint: $contract,
            tokenDecimals:      $contract ? $decimals : null,
            transactionType:    $txType,
            isSuccessful:       $isSuccess,
            blockNumberOrSlot:  $blockNum,
            blockHash:          $blockHash,
            confirmations:      (int) ($data['confirmations'] ?? 0),
            timestamp:          $timestamp,
            rawData:            $data,
        );
    }

    // ── Private: legacy-format normalization ──────────────────────────────────

    private function normalizeLegacyFormat(array $payload, string $networkIdentifier): ?NormalizedTransaction
    {
        $txHash = $payload['txId'] ?? $payload['hash'] ?? null;
        if (empty($txHash)) {
            Log::warning('[Tatum] normalizeLegacyFormat: missing txId', ['network' => $networkIdentifier]);
            return null;
        }

        $amount   = (string) ($payload['amount'] ?? '0');
        $symbol   = strtoupper($payload['asset'] ?? '');
        $toAddr   = $payload['address'] ?? '';
        $fromAddr = $payload['counterAddress'] ?? '';
        $contract = $payload['tokenAddress'] ?? null;

        if ($amount === '0' || $amount === '') {
            return null;
        }

        $canonicalNet = $this->canonicalNetwork($networkIdentifier);
        if ($contract && ! $this->isValidTokenContract($contract, $canonicalNet, $symbol)) {
            Log::warning('[Tatum] normalizeLegacyFormat: unknown token contract/mint', [
                'contract' => $contract, 'symbol' => $symbol, 'network' => $canonicalNet,
            ]);
            return null;
        }

        $tokenDecimals = $contract ? $this->tokenDecimalsFromConfig($canonicalNet, $symbol) : null;
        $txType        = $contract ? 'token' : 'native';

        return new NormalizedTransaction(
            network:            $canonicalNet,
            txHash:             $txHash,
            transferIndex:      0,
            fromAddress:        $fromAddr,
            toAddress:          $toAddr,
            amount:             $this->normalizeAmountStr($amount),
            assetSymbol:        $symbol,
            tokenContractOrMint: $contract,
            tokenDecimals:      $tokenDecimals,
            transactionType:    $txType,
            isSuccessful:       true,
            blockNumberOrSlot:  (int) ($payload['blockNumber'] ?? 0),
            blockHash:          $payload['blockHash'] ?? null,
            confirmations:      (int) ($payload['confirmations'] ?? 0),
            timestamp:          isset($payload['timestamp']) ? (int) $payload['timestamp'] : null,
            rawData:            $payload,
        );
    }

    // ── Private: history item normalization ───────────────────────────────────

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

        $chain    = strtoupper($this->resolveChain($networkIdentifier) ?? '');
        $isSolana = ($chain === 'SOL');

        $toAddr = $item['to'] ?? $item['address'] ?? '';

        // Solana: check owner address, not token account
        if ($isSolana) {
            $toAddr = $item['ownerAddress'] ?? $item['destinationOwner'] ?? $toAddr;
        }

        if (strtolower($toAddr) !== strtolower($expectedAddress)) {
            return null;
        }

        $rawAmount    = (string) ($item['amount'] ?? $item['value'] ?? '0');
        $symbol       = strtoupper($item['asset'] ?? $item['symbol'] ?? $item['currency'] ?? '');
        $fromAddr     = $item['from'] ?? $item['counterAddress'] ?? '';
        $confirmations = (int) ($item['confirmations'] ?? 0);
        $blockNum     = (int) ($item['blockNumber'] ?? 0);
        $blockHash    = $item['blockHash'] ?? null;
        $timestamp    = isset($item['blockTimestamp']) ? (int) $item['blockTimestamp'] : null;
        $contract     = $item['tokenAddress'] ?? $item['contractAddress'] ?? null;

        $canonicalNet = $this->canonicalNetwork($networkIdentifier);

        if ($contract && ! $this->isValidTokenContract($contract, $canonicalNet, $symbol)) {
            return null;
        }

        if ($rawAmount === '0' || $rawAmount === '') {
            return null;
        }

        // Determine decimals: from tokenMetadata if present, else config lookup
        $decimals     = (int) ($item['tokenMetadata']['decimals'] ?? 0);
        $tokenDecimals = null;
        if ($contract) {
            $tokenDecimals = $decimals ?: $this->tokenDecimalsFromConfig($canonicalNet, $symbol);
        }

        // If value looks like raw integer units (no decimal point), convert
        $amount = str_contains($rawAmount, '.') || ! $contract
            ? $this->normalizeAmountStr($rawAmount)
            : $this->rawToDecimal($rawAmount, $tokenDecimals ?? 18);

        $txType = $contract ? 'token' : 'native';

        return new NormalizedTransaction(
            network:            $canonicalNet,
            txHash:             $txHash,
            transferIndex:      $index,
            fromAddress:        $fromAddr,
            toAddress:          $toAddr,
            amount:             $amount,
            assetSymbol:        $symbol,
            tokenContractOrMint: $contract,
            tokenDecimals:      $tokenDecimals,
            transactionType:    $txType,
            isSuccessful:       ($item['status'] ?? 'success') !== 'failed',
            blockNumberOrSlot:  $blockNum,
            blockHash:          $blockHash,
            confirmations:      $confirmations,
            timestamp:          $timestamp,
            rawData:            $item,
        );
    }

    // ── Private: helpers ──────────────────────────────────────────────────────

    private function createSubscription(
        string $address,
        string $chain,
        string $webhookUrl,
        string $type,
    ): ?string {
        try {
            $response = $this->http()->post('/v4/subscription', [
                'type' => $type,
                'attr' => ['chain' => $chain, 'address' => $address, 'url' => $webhookUrl],
            ]);

            if (! $response->successful()) {
                Log::error("[Tatum] createSubscription({$type}) failed", [
                    'chain'   => $chain,
                    'address' => $address,
                    'status'  => $response->status(),
                    'body'    => $response->body(),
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
     * Resolve any network identifier string to a Tatum chain code.
     * Returns null for unsupported networks.
     */
    private function resolveChain(string $networkIdentifier): ?string
    {
        return self::CHAIN_MAP[strtoupper($networkIdentifier)] ?? null;
    }

    /**
     * Map any alias or canonical identifier to the canonical M18 network ID.
     * e.g. "TRC20" → "TRON", "MATIC" → "POLYGON", "SOL" → "SOLANA"
     */
    private function canonicalNetwork(string $networkIdentifier): string
    {
        return match (strtoupper($networkIdentifier)) {
            'TRC20', 'TRX', 'TRON' => 'TRON',
            'BEP20', 'BSC'         => 'BSC',
            'MATIC', 'POLYGON'     => 'POLYGON',
            'SOL', 'SOLANA'        => 'SOLANA',
            default                => strtoupper($networkIdentifier),
        };
    }

    /**
     * Load the config block for a given canonical network.
     */
    private function networkConfig(string $networkIdentifier): array
    {
        $canonical = $this->canonicalNetwork($networkIdentifier);
        return config("tatum.networks.{$canonical}", []);
    }

    /**
     * Validate a token contract address or SPL mint against the registry.
     * Returns true when:
     *   - the network is not in our registry (unknown network — accept)
     *   - the asset symbol is not in our token list (unknown token — accept)
     *   - the contract/mint matches exactly (EVM: case-insensitive, Tron/Solana: exact)
     */
    private function isValidTokenContract(string $contractOrMint, string $canonicalNetwork, string $symbol): bool
    {
        $cfg = config("tatum.networks.{$canonicalNetwork}.tokens", null);

        // Network not in our registry — accept
        if ($cfg === null) {
            return true;
        }

        $symbol = strtoupper($symbol);

        // Token not in our whitelist for this network — accept (don't block unknown tokens)
        if (! isset($cfg[$symbol])) {
            return true;
        }

        // Token IS whitelisted — contract/mint must match
        $entry    = $cfg[$symbol];
        $expected = $entry['contract'] ?? $entry['mint'] ?? '';

        if (empty($expected)) {
            return true;
        }

        // EVM hex addresses: case-insensitive comparison
        if (str_starts_with($expected, '0x')) {
            return strtolower($contractOrMint) === strtolower($expected);
        }

        // Tron base58 and Solana base58: exact match
        return $contractOrMint === $expected;
    }

    /**
     * Look up token decimals from config for a given network + symbol.
     */
    private function tokenDecimalsFromConfig(string $canonicalNetwork, string $symbol): ?int
    {
        $entry = config("tatum.networks.{$canonicalNetwork}.tokens." . strtoupper($symbol));
        return isset($entry['decimals']) ? (int) $entry['decimals'] : null;
    }

    /**
     * Convert raw integer token units → decimal string using bcmath.
     * e.g. rawToDecimal("1000000", 6) → "1.000000"
     *      rawToDecimal("1000000000", 9) → "1.000000000"  (1 SOL)
     */
    private function rawToDecimal(string $rawValue, int $decimals): string
    {
        if ($decimals === 0) {
            return $rawValue;
        }
        $divisor = bcpow('10', (string) $decimals, 0);
        return bcdiv($rawValue, $divisor, $decimals);
    }

    /**
     * Normalize an already-decimal amount string.
     * Strips scientific notation, ensures a decimal point exists.
     */
    private function normalizeAmountStr(string $amount): string
    {
        if (str_contains(strtolower($amount), 'e')) {
            $amount = number_format((float) $amount, 8, '.', '');
        }
        if (! str_contains($amount, '.')) {
            $amount .= '.00000000';
        }
        return $amount;
    }

    private function http(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::baseUrl(self::BASE_URL)
            ->withHeaders(['x-api-key' => $this->apiKey])
            ->timeout($this->timeoutSeconds)
            ->acceptJson();
    }
}
