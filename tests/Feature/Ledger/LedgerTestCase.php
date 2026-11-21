<?php

namespace Tests\Feature\Ledger;

use App\Domain\Ledger\AccountingPeriodService;
use App\Domain\Ledger\ChartOfAccounts;
use App\Domain\Ledger\CorrectionRequest;
use App\Domain\Ledger\JournalDraft;
use App\Domain\Ledger\JournalLine;
use App\Domain\Ledger\LedgerAssetResolver;
use App\Domain\Ledger\LedgerPostingService;
use App\Domain\Ledger\TrialBalance;
use App\Domain\Money\Money;
use App\Models\AccountingPeriod;
use App\Models\Currency;
use App\Models\LedgerAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Shared fixtures for the FE-M02 Part 2 posting tests. Each test runs inside the usual rolled-back
 * transaction (DatabaseTransactions): the types are approved and enabled for the test only.
 */
abstract class LedgerTestCase extends TestCase
{
    protected LedgerPostingService $ledger;
    protected AccountingPeriod $period;
    protected Currency $bdt;
    protected Currency $usdt;
    protected int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'fintech.ledger.enabled'          => true,
            'fintech.ledger.authoritative'    => false,
            'fintech.ledger.require_approver' => true,
            'fintech.ledger.allow_manual_kinds' => false,
            'fintech.ledger.amount_scale'     => 8,
        ]);
        DB::table('ledger_account_types')->update([
            'status' => 'APPROVED', 'enabled' => true, 'approved_by' => 'test', 'approved_at' => now(),
        ]);
        $this->ledger = new LedgerPostingService();
        $this->bdt = $this->fiat('BDT', 2);
        $this->usdt = $this->fiat('USD', 6);
        $this->period = $this->openPeriod();
    }

    protected function fiat(string $suffix, int $decimals): Currency
    {
        $currency = Currency::factory()->create(['decimal_places' => $decimals, 'type' => 'fiat']);
        $currency->forceFill(['asset_key' => 'fiat:T' . $suffix . $currency->id])->save();

        return $currency->refresh();
    }

    protected function openPeriod(?CarbonImmutable $from = null, ?CarbonImmutable $to = null): AccountingPeriod
    {
        return (new AccountingPeriodService())->open(
            'T' . random_int(100000, 999999),
            $from ?? CarbonImmutable::now()->subDay(),
            $to ?? CarbonImmutable::now()->addDays(30),
        );
    }

    protected function money(Currency $currency, string $amount): Money
    {
        return Money::of((new LedgerAssetResolver())->assetIdFor($currency), $amount);
    }

    protected function account(string $type, string $ownerType, ?int $ownerId, Currency $currency, ?string $purpose = null): LedgerAccount
    {
        return (new ChartOfAccounts())->createOrGetAccount($ownerType, $ownerId, $currency->id, $type, $purpose);
    }

    /** Customer liability (credit normal, never negative) for a fresh user. */
    protected function customer(Currency $currency, ?int $userId = null): LedgerAccount
    {
        $userId ??= $this->makeUser()->id;

        return $this->account('USER_LIABILITY', 'user', $userId, $currency);
    }

    protected function custody(Currency $currency): LedgerAccount
    {
        return $this->account('CUSTODY', 'platform', null, $currency);
    }

    protected function key(string $prefix = 'k'): string
    {
        return $prefix . ':' . bin2hex(random_bytes(6)) . ':' . (++$this->seq);
    }

    /** Deposit-like journal: debit custody, credit customer. */
    protected function depositDraft(LedgerAccount $customer, LedgerAccount $custody, Currency $currency, string $amount, ?string $key = null, array $changes = []): JournalDraft
    {
        $draft = new JournalDraft(
            idempotencyKey: $key ?? $this->key('dep'),
            entryKind: 'standard',
            referenceType: 'adjustment',
            referenceId: random_int(1, 1000000),
            description: 'test deposit',
            lines: [
                new JournalLine($custody->id, $this->money($currency, $amount), 'D'),
                new JournalLine($customer->id, $this->money($currency, $amount), 'C'),
            ],
        );

        return $changes === [] ? $draft : $draft->with($changes);
    }

    protected function request(?string $key = null, string $reason = 'test correction'): CorrectionRequest
    {
        return new CorrectionRequest($key ?? $this->key('req'), $reason, 'admin', 1001, 'admin', 1002);
    }

    protected function balanceOf(LedgerAccount $account): string
    {
        return (new \App\Domain\Ledger\LedgerBalanceReader())->balance($account->refresh())->toString();
    }

    /** Invariants asserted after each operation test. */
    protected function assertLedgerInvariants(): void
    {
        $trial = new TrialBalance();
        foreach ($trial->totalsPerAsset('v2') as $total) {
            $this->assertTrue($total['balanced'], "Asset {$total['asset_key']} is not balanced: {$total['difference']}");
        }
        foreach ($trial->integrityFindings('v2') as $name => $finding) {
            $this->assertSame(0, $finding['count'], "Integrity finding {$name}: " . implode(',', $finding['ids']));
        }
    }

    protected function rateSnapshot(): int
    {
        return (int) DB::table('rate_snapshots')->insertGetId([
            'base_asset_key' => 'fiat:A', 'base_decimals' => 2, 'quote_asset_key' => 'fiat:B', 'quote_decimals' => 6,
            'direction' => 'SELL', 'bid' => '1', 'ask' => '1', 'mid' => '1', 'customer_rate' => '1', 'spread_bps' => '0',
            'base_amount' => '1', 'quote_amount' => '1', 'exact_quote_amount' => '1', 'fee_amount' => '0',
            'rounding_mode' => 'FLOOR', 'rounding_operation' => 'test', 'source' => 'test',
            'source_observed_at' => now(), 'quoted_at' => now(), 'expires_at' => now()->addMinute(),
            'pricing_version' => 'test',
        ]);
    }

    /** Run a statement that must be rejected, inside a savepoint so the test transaction survives. */
    protected function assertRejected(callable $work, ?string $exception = null): void
    {
        try {
            DB::transaction($work);
        } catch (\Throwable $e) {
            if ($exception !== null) {
                $this->assertInstanceOf($exception, $e, get_class($e) . ': ' . $e->getMessage());
            }
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Expected the operation to be rejected.');
    }
}
