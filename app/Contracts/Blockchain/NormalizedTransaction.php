<?php

namespace App\Contracts\Blockchain;

/**
 * NormalizedTransaction — a provider-agnostic representation of an on-chain
 * incoming deposit transaction.
 *
 * All amounts are decimal strings (never float). Network identifiers match
 * the values stored in networks.identifier (e.g. "TRC20", "ETH", "BTC", "BSC").
 */
final class NormalizedTransaction
{
    public function __construct(
        /** Blockchain transaction hash (hex string). Unique per network. */
        public readonly string $txHash,

        /** Actual received amount as a decimal string, e.g. "1000.00000000". */
        public readonly string $amount,

        /** Currency / token code, e.g. "USDT", "BTC", "ETH". */
        public readonly string $currencyCode,

        /** Network identifier matching networks.identifier, e.g. "TRC20". */
        public readonly string $networkIdentifier,

        /** Destination address (the platform deposit address). */
        public readonly string $toAddress,

        /** Sender address. May be empty for UTXO inputs with multiple senders. */
        public readonly string $fromAddress,

        /** Confirmation count at time of detection. 0 = mempool / unconfirmed. */
        public readonly int $confirmations,

        /** Block height at time of detection. 0 if unconfirmed. */
        public readonly int $blockHeight,

        /**
         * For token transfers: the contract address of the token.
         * Null for native assets (BTC, ETH, TRX, BNB).
         */
        public readonly ?string $contractAddress,

        /**
         * For multi-output or multi-transfer transactions, the transfer index
         * disambiguates multiple deposits in the same tx.
         * Defaults to 0 for single-output transactions.
         */
        public readonly int $transferIndex,

        /** Raw provider response preserved for audit trail. */
        public readonly array $rawData,
    ) {}

    /**
     * Deduplication key: a transaction should only be recorded once per
     * (txHash, networkIdentifier, transferIndex) tuple.
     */
    public function deduplicationKey(): string
    {
        return implode(':', [
            $this->txHash,
            strtoupper($this->networkIdentifier),
            $this->transferIndex,
        ]);
    }
}
