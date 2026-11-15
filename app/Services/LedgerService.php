<?php

namespace App\Services;

use App\Models\BalanceHold;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\LedgerPosting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * LedgerService — the single authoritative entry point for all double-entry
 * accounting operations.
 *
 * Rules (06_ledger.md / 18_agent_instructions.md):
 *   - sum(debits) MUST equal sum(credits) for every journal entry.
 *   - All postings are immutable — never updated or deleted.
 *   - Negative balances are prohibited except for explicitly approved account types.
 *   - All financial mutations must be idempotent (callers pass reference_type/id).
 *   - Never calculate customer balances from business tables (orders, etc.) alone.
 *
 * Usage pattern:
 *   $ledger->post(
 *     referenceType: 'order',
 *     referenceId: $order->id,
 *     description: 'Customer deposit received',
 *     actorType: 'system',
 *     actorId: null,
 *     lines: [
 *       ['account' => $customerAsset,   'debit'  => '1000.00000000'],
 *       ['account' => $platformTreasury,'credit' => '1000.00000000'],
 *     ]
 *   );
 */
class LedgerService
{
    // ── Core posting ──────────────────────────────────────────────────────────

    /**
     * Create a balanced journal entry with one or more posting lines.
     *
     * @param  array<int, array{account: LedgerAccount, debit?: string, credit?: string, description?: string}>  $lines
     *
     * @throws \LogicException when the entry does not balance.
     */
    public function post(
        string $referenceType,
        int $referenceId,
        string $description,
        string $actorType,
        ?int $actorId,
        array $lines,
        string $status = 'posted',
    ): JournalEntry {
        $this->assertBalanced($lines);

        return DB::transaction(function () use (
            $referenceType, $referenceId, $description,
            $actorType, $actorId, $lines, $status,
        ): JournalEntry {
            $entry = JournalEntry::create([
                'reference_type' => $referenceType,
                'reference_id'   => $referenceId,
                'description'    => $description,
                'status'         => $status,
                'actor_type'     => $actorType,
                'actor_id'       => $actorId,
            ]);

            foreach ($lines as $line) {
                /** @var LedgerAccount $account */
                $account = $line['account'];
                $debit   = isset($line['debit'])  ? $this->normalize($line['debit'])  : '0.00000000';
                $credit  = isset($line['credit']) ? $this->normalize($line['credit']) : '0.00000000';

                // Balance check: disallow negative for non-liability accounts
                if (! $account->allow_negative) {
                    $balance = $account->computeBalance();
                    $newBalance = bcadd(bcsub($credit, $debit, 8), $balance, 8);

                    if (bccomp($newBalance, '0', 8) < 0) {
                        throw new \InvalidArgumentException(
                            "Posting would make account [{$account->code}] negative. " .
                            "Current balance: {$balance}, change: " . bcsub($credit, $debit, 8)
                        );
                    }
                }

                LedgerPosting::create([
                    'journal_entry_id'  => $entry->id,
                    'ledger_account_id' => $account->id,
                    'debit'             => $debit,
                    'credit'            => $credit,
                    'currency_id'       => $account->currency_id,
                    'description'       => $line['description'] ?? null,
                    'created_at'        => now(),
                ]);
            }

            return $entry;
        });
    }

    /**
     * Create a reversal entry that offsets a previously posted entry.
     * The original entry is marked 'reversed'.
     * Per 06_ledger.md: never edit a completed entry; always create a reversal.
     */
    public function reverse(
        JournalEntry $original,
        string $reason,
        string $actorType,
        ?int $actorId,
    ): JournalEntry {
        if ($original->isReversed()) {
            throw new LogicException("Journal entry {$original->uuid} has already been reversed.");
        }

        return DB::transaction(function () use ($original, $reason, $actorType, $actorId): JournalEntry {
            // Build mirror lines (swap debit ↔ credit)
            $reversalLines = $original->postings->map(function (LedgerPosting $p) {
                return [
                    'account'     => $p->ledgerAccount,
                    'debit'       => (string) $p->credit,
                    'credit'      => (string) $p->debit,
                    'description' => 'Reversal: ' . $p->description,
                ];
            })->all();

            $reversal = $this->post(
                referenceType: $original->reference_type,
                referenceId:   $original->reference_id,
                description:   "REVERSAL of [{$original->uuid}]: {$reason}",
                actorType:     $actorType,
                actorId:       $actorId,
                lines:         $reversalLines,
            );

            // Mark the reversal link and status
            $reversal->update(['reversal_of' => $original->id]);
            $original->update(['status' => 'reversed']);

            return $reversal;
        });
    }

    // ── Holds ─────────────────────────────────────────────────────────────────

    /**
     * Place a hold on a ledger account (e.g. pending settlement).
     * Does not affect the posting history.
     */
    public function placeHold(
        LedgerAccount $account,
        string $amount,
        string $reason,
        string $referenceType,
        int $referenceId,
    ): BalanceHold {
        $available = $account->computeAvailableBalance();

        if (bccomp($amount, $available, 8) > 0) {
            throw new \InvalidArgumentException(
                "Insufficient available balance to place hold of {$amount} on account [{$account->code}]. " .
                "Available: {$available}"
            );
        }

        return BalanceHold::create([
            'ledger_account_id' => $account->id,
            'amount'            => $this->normalize($amount),
            'reason'            => $reason,
            'reference_type'    => $referenceType,
            'reference_id'      => $referenceId,
            'status'            => 'active',
        ]);
    }

    /**
     * Release a hold (e.g. order cancelled before execution).
     */
    public function releaseHold(BalanceHold $hold): void
    {
        $hold->release();
    }

    /**
     * Consume a hold (e.g. after settlement; the funds have actually moved).
     */
    public function consumeHold(BalanceHold $hold): void
    {
        $hold->consume();
    }

    // ── Account resolution helpers ────────────────────────────────────────────

    /**
     * Get (or create) the customer asset account for a given user + currency.
     */
    public function customerAssetAccount(int $userId, int $currencyId): LedgerAccount
    {
        return LedgerAccount::findOrCreateFor('user', $userId, $currencyId, 'customer_asset');
    }

    /**
     * Get (or create) the customer liability account for a given user + currency.
     */
    public function customerLiabilityAccount(int $userId, int $currencyId): LedgerAccount
    {
        return LedgerAccount::findOrCreateFor('user', $userId, $currencyId, 'customer_liability');
    }

    /**
     * Get (or create) the platform treasury account for a currency.
     */
    public function platformTreasuryAccount(int $currencyId): LedgerAccount
    {
        return LedgerAccount::findOrCreateFor('platform', null, $currencyId, 'platform_treasury');
    }

    /**
     * Get (or create) the fee revenue account for a currency.
     */
    public function feeRevenueAccount(int $currencyId): LedgerAccount
    {
        return LedgerAccount::findOrCreateFor('platform', null, $currencyId, 'fee_revenue');
    }

    /**
     * Get (or create) the provider receivable account.
     */
    public function providerReceivableAccount(int $providerId, int $currencyId): LedgerAccount
    {
        return LedgerAccount::findOrCreateFor('provider', $providerId, $currencyId, 'provider_receivable');
    }

    /**
     * Get (or create) the provider expense account for a currency.
     */
    public function providerExpenseAccount(int $currencyId): LedgerAccount
    {
        return LedgerAccount::findOrCreateFor('platform', null, $currencyId, 'provider_expense');
    }

    /**
     * Get (or create) the network expense account for a currency.
     */
    public function networkExpenseAccount(int $currencyId): LedgerAccount
    {
        return LedgerAccount::findOrCreateFor('platform', null, $currencyId, 'network_expense');
    }

    /**
     * Get (or create) the refund liability account for a currency.
     */
    public function refundLiabilityAccount(int $userId, int $currencyId): LedgerAccount
    {
        return LedgerAccount::findOrCreateFor('user', $userId, $currencyId, 'refund_liability');
    }

    /**
     * Get (or create) the suspense/exception account for a currency.
     */
    public function suspenseAccount(int $currencyId): LedgerAccount
    {
        return LedgerAccount::findOrCreateFor('platform', null, $currencyId, 'suspense');
    }

    // ── Pre-built posting patterns ────────────────────────────────────────────

    /**
     * DR  customer_asset   (customer's holdings go up)
     * CR  platform_treasury (platform received the funds)
     */
    public function recordDeposit(
        int $userId,
        int $currencyId,
        string $amount,
        string $referenceType,
        int $referenceId,
        string $actorType = 'system',
        ?int $actorId = null,
    ): JournalEntry {
        // For a deposit: platform treasury receives funds (debit = increase in asset)
        // and customer asset account is credited (their balance grows)
        // Standard accounting: DR asset account = increase; CR liability = what platform owes customer
        // Using a simplified model: DR customer_asset (they have more), CR platform_treasury (we owe them)
        // This means: customer_asset gets a CREDIT (credit increases a liability/equity account)
        // and platform_treasury gets a DEBIT (debit increases an asset account)
        // For our ledger: balance = SUM(credit) - SUM(debit) per account
        // So for customer_asset to show a positive balance after deposit,
        // we CREDIT it (credit = +, debit = -)
        return $this->post(
            referenceType: $referenceType,
            referenceId:   $referenceId,
            description:   "Deposit {$amount} for user {$userId}",
            actorType:     $actorType,
            actorId:       $actorId,
            lines: [
                ['account' => $this->platformTreasuryAccount($currencyId),           'debit'  => $amount, 'description' => 'Funds received by platform'],
                ['account' => $this->customerAssetAccount($userId, $currencyId),    'credit' => $amount, 'description' => 'Customer deposit'],
            ],
        );
    }

    /**
     * Record a conversion order:
     *
     * DR  customer_asset (sell)    — customer sends sell asset
     * CR  fee_revenue (sell)       — platform earns fee
     * DR  provider_receivable      — funds sent to provider
     * CR  customer_asset (sell)    — net after fee leaves customer
     *   ... then on settlement:
     * DR  platform_treasury (buy)  — platform receives buy asset from provider
     * CR  customer_asset (buy)     — customer receives buy asset
     */
    public function recordOrderSellLeg(
        int $userId,
        int $sellCurrencyId,
        string $sellAmount,
        string $feeAmount,
        int $providerId,
        string $referenceType,
        int $referenceId,
        ?int $actorId = null,
    ): JournalEntry {
        $netToProvider = bcsub($sellAmount, $feeAmount, 8);

        return $this->post(
            referenceType: $referenceType,
            referenceId:   $referenceId,
            description:   "Order sell leg — user {$userId} sends {$sellAmount}",
            actorType:     'system',
            actorId:       $actorId,
            lines: [
                // Customer spends sell_amount: DR customer_asset (balance decreases)
                ['account' => $this->customerAssetAccount($userId, $sellCurrencyId),          'debit'  => $sellAmount,    'description' => 'Customer sell'],
                // Platform earns fee: CR fee_revenue (balance increases)
                ['account' => $this->feeRevenueAccount($sellCurrencyId),                      'credit' => $feeAmount,     'description' => 'Platform fee earned'],
                // Net flows to provider — we now have a receivable from them: CR provider_receivable
                ['account' => $this->providerReceivableAccount($providerId, $sellCurrencyId), 'credit' => $netToProvider, 'description' => 'Net sent to provider'],
            ],
        );
    }

    public function recordOrderBuyLeg(
        int $userId,
        int $buyCurrencyId,
        string $buyAmount,
        int $providerId,
        string $referenceType,
        int $referenceId,
        ?int $actorId = null,
    ): JournalEntry {
        return $this->post(
            referenceType: $referenceType,
            referenceId:   $referenceId,
            description:   "Order buy leg — user {$userId} receives {$buyAmount}",
            actorType:     'system',
            actorId:       $actorId,
            lines: [
                // Provider delivers buy asset — receivable is settled: DR provider_receivable (decreases)
                ['account' => $this->providerReceivableAccount($providerId, $buyCurrencyId), 'debit'  => $buyAmount, 'description' => 'Provider settlement received'],
                // Customer receives buy asset: CR customer_asset (balance increases)
                ['account' => $this->customerAssetAccount($userId, $buyCurrencyId),          'credit' => $buyAmount, 'description' => 'Customer receives buy asset'],
            ],
        );
    }

    /**
     * Record a customer withdrawal.
     *
     * DR  customer_asset  — customer's balance decreases
     * CR  platform_treasury — funds leave the platform
     */
    public function recordWithdrawal(
        int $userId,
        int $currencyId,
        string $amount,
        string $referenceType,
        int $referenceId,
        string $actorType = 'system',
        ?int $actorId = null,
    ): JournalEntry {
        return $this->post(
            referenceType: $referenceType,
            referenceId:   $referenceId,
            description:   "Withdrawal {$amount} for user {$userId}",
            actorType:     $actorType,
            actorId:       $actorId,
            lines: [
                // Customer loses the amount: DR customer_asset (balance decreases)
                ['account' => $this->customerAssetAccount($userId, $currencyId), 'debit'  => $amount, 'description' => 'Customer withdrawal'],
                // Platform disburses: CR platform_treasury (funds leave the platform pool)
                ['account' => $this->platformTreasuryAccount($currencyId),       'credit' => $amount, 'description' => 'Funds disbursed'],
            ],
        );
    }

    // ── Balance query helpers ─────────────────────────────────────────────────

    /**
     * Verify the global ledger invariant: for every currency, total debits == total credits.
     * Returns array of currency_id => ['debit' => x, 'credit' => y, 'balanced' => bool].
     */
    public function verifyGlobalBalance(): array
    {
        $rows = LedgerPosting::query()
            ->selectRaw('currency_id, SUM(debit) as total_debit, SUM(credit) as total_credit')
            ->groupBy('currency_id')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $balanced = bccomp((string) $row->total_debit, (string) $row->total_credit, 8) === 0;
            $result[$row->currency_id] = [
                'debit'    => (string) $row->total_debit,
                'credit'   => (string) $row->total_credit,
                'balanced' => $balanced,
            ];

            if (! $balanced) {
                Log::critical(
                    "LEDGER INVARIANT BROKEN for currency_id={$row->currency_id}: " .
                    "debit={$row->total_debit} credit={$row->total_credit}"
                );
            }
        }

        return $result;
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Assert that the proposed lines balance (sum debits == sum credits).
     *
     * @param  array<int, array{debit?: string, credit?: string}>  $lines
     */
    private function assertBalanced(array $lines): void
    {
        $totalDebit  = '0.00000000';
        $totalCredit = '0.00000000';

        foreach ($lines as $line) {
            $totalDebit  = bcadd($totalDebit,  $this->normalize($line['debit']  ?? '0'), 8);
            $totalCredit = bcadd($totalCredit, $this->normalize($line['credit'] ?? '0'), 8);
        }

        if (bccomp($totalDebit, $totalCredit, 8) !== 0) {
            throw new LogicException(
                "Ledger entry does not balance: debits={$totalDebit}, credits={$totalCredit}. " .
                'Every journal entry must have sum(debits) == sum(credits).'
            );
        }
    }

    private function normalize(string $value): string
    {
        if (! str_contains($value, '.')) {
            return $value . '.00000000';
        }
        $parts    = explode('.', $value);
        $decimals = strlen($parts[1] ?? '');
        if ($decimals < 8) {
            return $value . str_repeat('0', 8 - $decimals);
        }
        return $value;
    }
}
