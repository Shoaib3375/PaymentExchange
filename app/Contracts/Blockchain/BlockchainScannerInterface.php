<?php

namespace App\Contracts\Blockchain;

/**
 * BlockchainScannerInterface — provider-independent contract for on-chain deposit detection.
 *
 * Implementations must be idempotent, rate-limit-aware, and never throw
 * unchecked exceptions — return empty arrays on transient failures and log.
 *
 * Designed so any blockchain indexer (Tatum, Alchemy, direct RPC, etc.) can
 * be swapped in by registering a different binding in AppServiceProvider.
 */
interface BlockchainScannerInterface
{
    /**
     * Subscribe an address for real-time webhook notifications.
     *
     * Returns the provider subscription ID, or null if the subscription
     * already exists or cannot be created.
     *
     * @param  string  $address          On-chain deposit address
     * @param  string  $networkIdentifier  e.g. "TRC20", "ETH", "BTC", "BSC"
     * @param  string  $webhookUrl       The URL Tatum should POST events to
     * @return string|null               Provider subscription ID
     */
    public function subscribeAddress(
        string $address,
        string $networkIdentifier,
        string $webhookUrl,
    ): ?string;

    /**
     * Cancel a subscription previously created by subscribeAddress().
     */
    public function unsubscribeAddress(string $subscriptionId, string $networkIdentifier): bool;

    /**
     * Fetch recent incoming transactions for an address from transaction history.
     *
     * Used for:
     *   (a) bootstrap polling before subscription is confirmed active
     *   (b) periodic reconciliation to catch any webhooks that were missed
     *
     * Returns an array of NormalizedTransaction DTOs, newest first.
     * Returns [] on API error (caller handles retry / logging).
     *
     * @param  string  $address
     * @param  string  $networkIdentifier
     * @param  int     $limit              Max transactions to return (default 20)
     * @return NormalizedTransaction[]
     */
    public function getIncomingTransactions(
        string $address,
        string $networkIdentifier,
        int    $limit = 20,
    ): array;

    /**
     * Normalize a raw webhook payload into a NormalizedTransaction.
     *
     * Returns null when the payload cannot be parsed or is not a relevant
     * incoming transfer (e.g. outgoing tx, unrelated contract event).
     *
     * @param  array   $payload           Raw decoded webhook JSON body
     * @param  string  $networkIdentifier  Provided by the route / request header
     * @return NormalizedTransaction|null
     */
    public function normalizeWebhookPayload(array $payload, string $networkIdentifier): ?NormalizedTransaction;

    /**
     * Return the human-readable name of this scanner (for logs / admin UI).
     */
    public function name(): string;
}
