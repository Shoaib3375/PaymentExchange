<?php

declare(strict_types=1);

namespace App\Services\Fintech;

use Illuminate\Support\Facades\Log;

/**
 * WorkflowTypeRegistry — FE-M05 durable workflow engine.
 *
 * Static registry of all supported financial workflow types. Each entry
 * defines the ordered step list, compensation steps, retry/timeout settings
 * and financial-effect stubs (not wired to real money operations).
 *
 * PROTECTED: GuestExchange is intentionally absent from the registry. The
 * GUEST_EXCHANGE constant is provided solely so WorkflowEngine can reject
 * that type by name without a magic string.
 */
final class WorkflowTypeRegistry
{
    /**
     * Protected type name — rejected by WorkflowEngine::start().
     * GuestExchange is an existing, implemented feature that must NOT be
     * managed by the durable workflow engine.
     */
    public const GUEST_EXCHANGE = 'GuestExchange';

    /**
     * Returns the full type definition for the given workflow type key.
     *
     * @param  string  $type  Workflow type key (e.g. 'BlockchainDeposit').
     * @return array{
     *     steps: list<string>,
     *     terminal_states: list<string>,
     *     compensation_steps: list<string>,
     *     max_retries: int,
     *     timeout_minutes: int,
     *     financial_effects: array<string, \Closure>
     * }
     * @throws \InvalidArgumentException  When $type is not registered.
     */
    public static function get(string $type): array
    {
        $registry = self::registry();

        if (! isset($registry[$type])) {
            throw new \InvalidArgumentException(
                "WorkflowTypeRegistry: unknown workflow type '{$type}'."
            );
        }

        return $registry[$type];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private registry definition
    // ─────────────────────────────────────────────────────────────────────────

    /** @return array<string, array> */
    private static function registry(): array
    {
        $defaultMaxRetries = (int) config('fintech.workflows.max_retries_default', 3);

        $terminalStates = ['COMPLETED', 'FAILED', 'COMPENSATED', 'AWAITING_MANUAL_REVIEW'];

        return [
            // ── BlockchainDeposit ─────────────────────────────────────────────
            'BlockchainDeposit' => [
                'steps'              => ['detect_deposit', 'confirm_deposit', 'credit_wallet', 'emit_receipt'],
                'terminal_states'    => $terminalStates,
                'compensation_steps' => ['reverse_credit'],
                'max_retries'        => $defaultMaxRetries,
                'timeout_minutes'    => 60,
                'financial_effects'  => self::stubEffects('BlockchainDeposit', [
                    'detect_deposit', 'confirm_deposit', 'credit_wallet', 'emit_receipt',
                ]),
            ],

            // ── BlockchainWithdrawal ──────────────────────────────────────────
            'BlockchainWithdrawal' => [
                'steps'              => ['lock_funds', 'broadcast_tx', 'confirm_tx', 'release_lock_or_debit'],
                'terminal_states'    => $terminalStates,
                'compensation_steps' => ['release_lock'],
                'max_retries'        => $defaultMaxRetries,
                'timeout_minutes'    => 60,
                'financial_effects'  => self::stubEffects('BlockchainWithdrawal', [
                    'lock_funds', 'broadcast_tx', 'confirm_tx', 'release_lock_or_debit',
                ]),
            ],

            // ── FiatDeposit ───────────────────────────────────────────────────
            'FiatDeposit' => [
                'steps'              => ['receive_notification', 'verify_amount', 'credit_wallet', 'emit_receipt'],
                'terminal_states'    => $terminalStates,
                'compensation_steps' => ['reverse_credit'],
                'max_retries'        => $defaultMaxRetries,
                'timeout_minutes'    => 120,
                'financial_effects'  => self::stubEffects('FiatDeposit', [
                    'receive_notification', 'verify_amount', 'credit_wallet', 'emit_receipt',
                ]),
            ],

            // ── FiatWithdrawal ────────────────────────────────────────────────
            'FiatWithdrawal' => [
                'steps'              => ['lock_funds', 'initiate_transfer', 'confirm_transfer', 'release_debit'],
                'terminal_states'    => $terminalStates,
                'compensation_steps' => ['release_lock'],
                'max_retries'        => $defaultMaxRetries,
                'timeout_minutes'    => 120,
                'financial_effects'  => self::stubEffects('FiatWithdrawal', [
                    'lock_funds', 'initiate_transfer', 'confirm_transfer', 'release_debit',
                ]),
            ],

            // ── CryptoExchange ────────────────────────────────────────────────
            'CryptoExchange' => [
                'steps'              => ['lock_source', 'execute_swap', 'credit_target', 'release_source_debit'],
                'terminal_states'    => $terminalStates,
                'compensation_steps' => ['release_source_lock'],
                'max_retries'        => $defaultMaxRetries,
                'timeout_minutes'    => 30,
                'financial_effects'  => self::stubEffects('CryptoExchange', [
                    'lock_source', 'execute_swap', 'credit_target', 'release_source_debit',
                ]),
            ],

            // ── FiatCryptoConversion ──────────────────────────────────────────
            'FiatCryptoConversion' => [
                'steps'              => ['lock_fiat', 'execute_conversion', 'credit_crypto', 'release_fiat_debit'],
                'terminal_states'    => $terminalStates,
                'compensation_steps' => ['release_fiat_lock'],
                'max_retries'        => $defaultMaxRetries,
                'timeout_minutes'    => 60,
                'financial_effects'  => self::stubEffects('FiatCryptoConversion', [
                    'lock_fiat', 'execute_conversion', 'credit_crypto', 'release_fiat_debit',
                ]),
            ],

            // ── CryptoFiatConversion ──────────────────────────────────────────
            'CryptoFiatConversion' => [
                'steps'              => ['lock_crypto', 'execute_conversion', 'credit_fiat', 'release_crypto_debit'],
                'terminal_states'    => $terminalStates,
                'compensation_steps' => ['release_crypto_lock'],
                'max_retries'        => $defaultMaxRetries,
                'timeout_minutes'    => 60,
                'financial_effects'  => self::stubEffects('CryptoFiatConversion', [
                    'lock_crypto', 'execute_conversion', 'credit_fiat', 'release_crypto_debit',
                ]),
            ],

            // ── InternalTransfer ──────────────────────────────────────────────
            'InternalTransfer' => [
                'steps'              => ['lock_source', 'debit_source', 'credit_target', 'release_lock'],
                'terminal_states'    => $terminalStates,
                'compensation_steps' => ['reverse_debit', 'reverse_credit'],
                'max_retries'        => $defaultMaxRetries,
                'timeout_minutes'    => 10,
                'financial_effects'  => self::stubEffects('InternalTransfer', [
                    'lock_source', 'debit_source', 'credit_target', 'release_lock',
                ]),
            ],

            // ── ProviderSettlement ────────────────────────────────────────────
            'ProviderSettlement' => [
                'steps'              => ['aggregate_period', 'compute_net', 'initiate_settlement', 'confirm_settlement'],
                'terminal_states'    => $terminalStates,
                'compensation_steps' => ['reverse_settlement'],
                'max_retries'        => $defaultMaxRetries,
                'timeout_minutes'    => 240,
                'financial_effects'  => self::stubEffects('ProviderSettlement', [
                    'aggregate_period', 'compute_net', 'initiate_settlement', 'confirm_settlement',
                ]),
            ],

            // ── Refund ────────────────────────────────────────────────────────
            'Refund' => [
                'steps'              => ['lock_original', 'reverse_original', 'credit_refund_target', 'emit_receipt'],
                'terminal_states'    => $terminalStates,
                'compensation_steps' => ['reverse_refund_credit'],
                'max_retries'        => $defaultMaxRetries,
                'timeout_minutes'    => 30,
                'financial_effects'  => self::stubEffects('Refund', [
                    'lock_original', 'reverse_original', 'credit_refund_target', 'emit_receipt',
                ]),
            ],
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Stub helper
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Builds a step_name => Closure map where each closure logs a stub message
     * and returns null. Financial effects are NOT connected to real money operations.
     *
     * @param  string        $type   Workflow type key.
     * @param  list<string>  $steps  Step names.
     * @return array<string, \Closure>
     */
    private static function stubEffects(string $type, array $steps): array
    {
        $effects = [];

        foreach ($steps as $step) {
            $effects[$step] = static function () use ($type, $step): null {
                Log::debug("stub: {$type}/{$step} financial effect not yet wired");
                return null;
            };
        }

        return $effects;
    }
}
