<?php

namespace App\Contracts\Blockchain;

/**
 * NormalizedTransaction — provider-agnostic representation of an on-chain deposit.
 *
 * All amounts are decimal strings (never float).
 * Canonical network identifiers: BTC, ETH, TRON, BSC, POLYGON, SOLANA
 *
 * Deduplication identity: network + txHash + transferIndex
 */
final class NormalizedTransaction
{
    public function __construct(
        // ── Identity ─────────────────────────────────────────────────────────

        /** Canonical network identifier: BTC | ETH | TRON | BSC | POLYGON | SOLANA */
        public readonly string $network,

        /** Blockchain transaction hash or Solana base58 signature. */
        public readonly string $txHash,

        /**
         * Index disambiguating multiple transfers in the same tx.
         * EVM: log index. Solana: instruction/inner-instruction index. UTXO: output index.
         * Defaults to 0 for single-transfer transactions.
         */
        public readonly int $transferIndex,

        // ── Addresses ────────────────────────────────────────────────────────

        /** Sender address. Empty string for UTXO inputs with multiple senders. */
        public readonly string $fromAddress,

        /**
         * Destination address (the platform deposit address).
         * For Solana SPL: the owner wallet, not the token account.
         */
        public readonly string $toAddress,

        // ── Value ────────────────────────────────────────────────────────────

        /** Received amount as a decimal string, e.g. "1000.000000". Never float. */
        public readonly string $amount,

        /** Token/asset symbol, e.g. "USDT", "BTC", "SOL". */
        public readonly string $assetSymbol,

        /**
         * For token transfers: EVM contract address or Solana SPL mint address.
         * Null for native assets (BTC, ETH, TRX, BNB, POL, SOL).
         */
        public readonly ?string $tokenContractOrMint,

        /** Decimal precision of the token. Null for native assets. */
        public readonly ?int $tokenDecimals,

        // ── Type ─────────────────────────────────────────────────────────────

        /** 'native' for native asset transfers, 'token' for ERC-20/TRC-20/BEP-20/SPL. */
        public readonly string $transactionType,

        /** False for failed/reverted transactions (should not credit the deposit). */
        public readonly bool $isSuccessful,

        // ── Chain position ───────────────────────────────────────────────────

        /** Block height or Solana slot number. 0 if mempool/unconfirmed. */
        public readonly int $blockNumberOrSlot,

        /** Block hash. Null if unconfirmed or not provided by the API. */
        public readonly ?string $blockHash,

        /** Number of confirmations at time of detection. 0 = mempool. */
        public readonly int $confirmations,

        /** Unix timestamp of the block. Null if pending. */
        public readonly ?int $timestamp,

        // ── Audit ────────────────────────────────────────────────────────────

        /** Raw provider response, preserved for audit trail and debugging. */
        public readonly array $rawData,
    ) {}

    /**
     * Deduplication key: (network, txHash, transferIndex) must be globally unique.
     */
    public function deduplicationKey(): string
    {
        return implode(':', [
            strtoupper($this->network),
            $this->txHash,
            $this->transferIndex,
        ]);
    }

    // ── Backward-compat aliases ───────────────────────────────────────────────
    // Callers that existed before the M18 rename can use these property aliases.

    /** @deprecated Use $network */
    public function __get(string $name): mixed
    {
        return match ($name) {
            'networkIdentifier' => $this->network,
            'currencyCode'      => $this->assetSymbol,
            'contractAddress'   => $this->tokenContractOrMint,
            'blockHeight'       => $this->blockNumberOrSlot,
            default             => throw new \BadMethodCallException(
                "Undefined property: NormalizedTransaction::\${$name}"
            ),
        };
    }
}
