<?php

namespace App\Services;

use App\Domain\Audit\AuditContext;
use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditWriter;
use App\Models\Currency;
use App\Models\ExchangeRateHistory;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\Fintech\AvailableBalanceGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * WalletLedgerService
 *
 * Manages per-user wallet balances (existing behaviour, unchanged).
 * When a LedgerService is injected it also emits a balanced journal entry
 * for every credit/debit so the double-entry ledger stays in sync.
 *
 * Backward compatibility: callers that do not inject LedgerService continue
 * to work exactly as before — the double-entry path is additive only.
 */
class WalletLedgerService
{
    public function __construct(
        private readonly ?LedgerService $ledger = null,
    ) {}

    public function getOrCreateWallet(User $user, Currency $currency): Wallet
    {
        return Wallet::firstOrCreate(
            ['user_id' => $user->id, 'currency_id' => $currency->id],
            ['balance' => 0, 'frozen_balance' => 0, 'pending_balance' => 0, 'status' => 'active']
        );
    }

    /**
     * @param  array{type: string, amount: string, reference_type?: string, reference_id?: int, note?: string, created_by?: int, consumes_hold_id?: int}  $data
     */
    public function record(Wallet $wallet, array $data): WalletTransaction
    {
        return DB::transaction(function () use ($wallet, $data) {
            /** @var Wallet $locked */
            $locked = Wallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();

            $amount = $data['amount'];
            $balanceBefore = (string) $locked->balance;
            $newBalance = bcadd($balanceBefore, $amount, 8);

            if (bccomp($newBalance, '0', 8) < 0) {
                throw new InvalidArgumentException('Insufficient wallet balance.');
            }

            if ($locked->status === 'frozen' && bccomp($amount, '0', 8) < 0) {
                throw new InvalidArgumentException('Wallet is frozen.');
            }

            // Phase 2B-2 (O2): a debit may not spend funds reserved by active wallet holds
            // (no-op while fintech.wallet.holds_enabled is false). Runs on the locked row.
            if (bccomp($amount, '0', 8) < 0) {
                app(AvailableBalanceGuard::class)->assertCanDebit(
                    $locked,
                    $amount,
                    isset($data['consumes_hold_id']) ? (int) $data['consumes_hold_id'] : null,
                    (string) $data['type'],
                );
            }

            $locked->update(['balance' => $newBalance]);

            $tx = WalletTransaction::create([
                'wallet_id'      => $locked->id,
                'type'           => $data['type'],
                'amount'         => $amount,
                'balance_after'  => $newBalance,
                'reference_type' => $data['reference_type'] ?? null,
                'reference_id'   => $data['reference_id'] ?? null,
                'note'           => $data['note'] ?? null,
                'created_by'     => $data['created_by'] ?? null,
                'created_at'     => now(),
            ]);

            // Phase 2B-3 (O6): one financial audit row per wallets.balance movement, in THIS transaction.
            // Audit off: nothing is written (identical to before). Audit on: a failed audit write throws
            // AuditUnavailableException and rolls the balance change back (fail-closed).
            $this->auditMovement($locked, $data, $amount, $balanceBefore, $newBalance, $tx);

            // ── Double-entry bridge ──────────────────────────────────────────
            // Emit a balanced journal entry when LedgerService is available.
            // Failures here are logged but do NOT roll back the wallet operation
            // (the wallet balance is the source of truth for existing flows;
            //  the ledger is additive and will be reconciled daily).
            if ($this->ledger !== null) {
                $this->emitJournalEntry($locked, $data, $amount, $tx);
            }

            return $tx;
        });
    }

    public function credit(Wallet $wallet, string $amount, string $type, ?string $refType = null, ?int $refId = null, ?string $note = null, ?int $createdBy = null): WalletTransaction
    {
        return $this->record($wallet, [
            'type'           => $type,
            'amount'         => $amount,
            'reference_type' => $refType,
            'reference_id'   => $refId,
            'note'           => $note,
            'created_by'     => $createdBy,
        ]);
    }

    public function debit(Wallet $wallet, string $amount, string $type, ?string $refType = null, ?int $refId = null, ?string $note = null, ?int $createdBy = null): WalletTransaction
    {
        $negative = bcsub('0', $this->normalize($amount), 8);

        return $this->record($wallet, [
            'type'           => $type,
            'amount'         => $negative,
            'reference_type' => $refType,
            'reference_id'   => $refId,
            'note'           => $note,
            'created_by'     => $createdBy,
        ]);
    }

    /**
     * Phase 2B-2 (O2 exemption): debit that consumes the caller's OWN active wallet hold of exactly
     * this amount (hold-backed withdrawal approval, O4 repair branch A). It is compared against the
     * total, not the available balance; the caller settles the hold in the same transaction. The hold
     * is verified under the wallet lock (wallet-kind, active, same wallet and currency, remaining ==
     * amount); anything else throws and rolls back.
     */
    public function debitConsumingHold(Wallet $wallet, string $amount, int $holdId, string $type, ?string $refType = null, ?int $refId = null, ?string $note = null, ?int $createdBy = null): WalletTransaction
    {
        $negative = bcsub('0', $this->normalize($amount), 8);

        return $this->record($wallet, [
            'type'             => $type,
            'amount'           => $negative,
            'reference_type'   => $refType,
            'reference_id'     => $refId,
            'note'             => $note,
            'created_by'       => $createdBy,
            'consumes_hold_id' => $holdId,
        ]);
    }

    public function adjust(Wallet $wallet, string $amount, int $adminId, ?string $note = null): WalletTransaction
    {
        return $this->record($wallet, [
            'type'           => 'adjustment',
            'amount'         => $amount,
            'reference_type' => 'admin_adjustment',
            'note'           => $note,
            'created_by'     => $adminId,
        ]);
    }

    /**
     * Phase 2B-3 review R1: one audit stream per wallet and month (wallet:{id}:YYYY-MM). Every writer of this
     * stream already holds the wallet's row lock, so the writer's advisory lock adds no new lock ordering:
     * a month-wide stream taken after the row lock deadlocked with multi-wallet transactions (deposit bulk
     * confirm, exchange buy completion) and serialized unrelated wallets.
     */
    public static function auditStreamId(int $walletId): string
    {
        return 'wallet:'.$walletId.':'.now()->format('Y-m');
    }

    public function freeze(Wallet $wallet, ?int $actorId = null): Wallet
    {
        return $this->setStatus($wallet, 'frozen', 'wallet.frozen', $actorId);
    }

    public function unfreeze(Wallet $wallet, ?int $actorId = null): Wallet
    {
        return $this->setStatus($wallet, 'active', 'wallet.unfrozen', $actorId);
    }

    /**
     * Phase 2B-3 (O6): the status change and its audit row commit together on the locked wallet row.
     * Audit off: the same single update as before (plus the row lock), no audit row.
     */
    private function setStatus(Wallet $wallet, string $status, string $action, ?int $actorId): Wallet
    {
        DB::transaction(function () use ($wallet, $status, $action, $actorId) {
            /** @var Wallet $locked */
            $locked = Wallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();
            $before = (string) $locked->status;
            $locked->update(['status' => $status]);

            if (config('fintech.audit.enabled', false)) {
                app(FinancialAuditWriter::class)->write(new FinancialAuditEntry(
                    action:        $action,
                    entityType:    'wallet',
                    entityId:      (string) $locked->id,
                    actorId:       $actorId,
                    actorType:     $actorId !== null ? 'admin' : 'system',
                    beforeState:   ['status' => $before],
                    afterState:    ['status' => $status, 'wallet_id' => (int) $locked->id, 'currency_id' => (int) $locked->currency_id],
                    requestId:     AuditContext::requestId(),
                    correlationId: AuditContext::correlationId(),
                    streamId:      self::auditStreamId((int) $locked->id),
                ));
            }
        });

        return $wallet->fresh();
    }

    /**
     * One audit row per balance movement (wallet.credited / wallet.debited). Ids, decimal-string
     * amounts and types only; the free-text note is never copied (it may contain personal data).
     *
     * @param  array<string,mixed>  $data
     */
    private function auditMovement(Wallet $locked, array $data, string $amount, string $before, string $after, WalletTransaction $tx): void
    {
        if (! config('fintech.audit.enabled', false)) {
            return;
        }

        $actorId = isset($data['created_by']) ? (int) $data['created_by'] : null;

        app(FinancialAuditWriter::class)->write(new FinancialAuditEntry(
            action:               bccomp($amount, '0', 8) < 0 ? 'wallet.debited' : 'wallet.credited',
            entityType:           'wallet',
            entityId:             (string) $locked->id,
            actorId:              $actorId,
            actorType:            $actorId !== null ? 'user' : 'system',
            beforeState:          ['balance' => bcadd($before, '0', 8)],
            afterState:           [
                'balance'               => bcadd($after, '0', 8),
                'amount'                => bcadd($amount, '0', 8),
                'type'                  => (string) $data['type'],
                'currency_id'           => (int) $locked->currency_id,
                'reference_type'        => $data['reference_type'] ?? null,
                'reference_id'          => isset($data['reference_id']) ? (string) $data['reference_id'] : null,
                'wallet_transaction_id' => (int) $tx->id,
                'consumes_hold_id'      => isset($data['consumes_hold_id']) ? (int) $data['consumes_hold_id'] : null,
            ],
            requestId:            AuditContext::requestId(),
            correlationId:        AuditContext::correlationId(),
            relatedTransactionId: (string) $tx->id,
            streamId:             self::auditStreamId((int) $locked->id),
        ));
    }

    public function snapshotRate(Currency $currency, string $rate): void
    {
        ExchangeRateHistory::create([
            'currency_id' => $currency->id,
            'rate'        => $rate,
            'recorded_at' => now(),
        ]);
    }

    // ── Double-entry bridge (private) ─────────────────────────────────────────

    /**
     * Emit a balanced journal entry mirroring the wallet transaction.
     *
     * Balance convention: balance = SUM(credit) - SUM(debit)
     * To INCREASE an account balance → CREDIT it.
     * To DECREASE an account balance → DEBIT it.
     *
     * Mapping:
     *   positive amount (credit to wallet) → CR customer_asset, DR platform_treasury
     *     — customer has more (CR increases their asset), platform gave it out (DR decreases treasury)
     *   negative amount (debit from wallet) → DR customer_asset, CR platform_treasury
     *     — customer has less (DR decreases their asset), platform received it (CR increases treasury)
     */
    private function emitJournalEntry(
        Wallet $wallet,
        array $data,
        string $amount,
        WalletTransaction $tx,
    ): void {
        try {
            $currencyId = $wallet->currency_id;
            $userId     = $wallet->user_id;
            $absAmount  = ltrim($amount, '-');
            $refType    = $data['reference_type'] ?? 'wallet_transaction';
            $refId      = $data['reference_id'] ?? $tx->id;

            $isCredit = bccomp($amount, '0', 8) > 0;

            $customerAccount = $this->ledger->customerAssetAccount($userId, $currencyId);
            $treasuryAccount = $this->ledger->platformTreasuryAccount($currencyId);
            $suspenseAccount = $this->ledger->suspenseAccount($currencyId);

            // For exchange operations, route to suspense (the order flow handles
            // the proper fee/provider accounts separately via LedgerService).
            $platformAccount = in_array($data['type'], ['exchange_debit', 'exchange_credit'], true)
                ? $suspenseAccount
                : $treasuryAccount;

            // Wallet credit (funds added to customer):
            //   CR customer_asset  → balance increases (customer gains funds)
            //   DR platform_treasury → balance decreases (platform disbursed funds)
            //
            // Wallet debit (funds removed from customer):
            //   DR customer_asset  → balance decreases (customer loses funds)
            //   CR platform_treasury → balance increases (platform receives funds)
            $lines = $isCredit
                ? [
                    ['account' => $customerAccount, 'credit' => $absAmount, 'description' => $data['note'] ?? $data['type']],
                    ['account' => $platformAccount,  'debit'  => $absAmount, 'description' => $data['note'] ?? $data['type']],
                ]
                : [
                    ['account' => $customerAccount, 'debit'  => $absAmount, 'description' => $data['note'] ?? $data['type']],
                    ['account' => $platformAccount,  'credit' => $absAmount, 'description' => $data['note'] ?? $data['type']],
                ];

            $this->ledger->post(
                referenceType: $refType,
                referenceId:   $refId,
                description:   ucfirst(str_replace('_', ' ', $data['type'])) . " — wallet {$wallet->id}",
                actorType:     $data['created_by'] ? 'admin' : 'system',
                actorId:       $data['created_by'] ?? null,
                lines:         $lines,
            );
        } catch (\Throwable $e) {
            // Log but do not interrupt the wallet operation.
            // The reconciliation job will detect and flag the gap.
            Log::error("WalletLedgerService: failed to emit journal entry for wallet {$wallet->id}: {$e->getMessage()}");
        }
    }

    private function normalize(string $value): string
    {
        // Strip trailing zeros only from a fractional part. Integer zeros are significant ('100' != '1').
        if (str_contains($value, '.')) {
            $value = rtrim(rtrim($value, '0'), '.');
        }

        return $value === '' ? '0' : $value;
    }
}
