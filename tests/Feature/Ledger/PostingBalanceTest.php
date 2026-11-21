<?php

namespace Tests\Feature\Ledger;

use App\Domain\Ledger\Exceptions\GuestFlowNotPostableException;
use App\Domain\Ledger\Exceptions\InsufficientBalanceException;
use App\Domain\Ledger\Exceptions\InvalidAccountException;
use App\Domain\Ledger\Exceptions\InvalidJournalException;
use App\Domain\Ledger\Exceptions\InvalidReferenceException;
use App\Domain\Ledger\Exceptions\NoOpenPeriodException;
use App\Domain\Ledger\Exceptions\UnbalancedJournalException;
use App\Domain\Ledger\JournalLine;
use App\Models\JournalEntry;
use App\Models\LedgerPosting;
use Illuminate\Support\Facades\DB;

/** AT-M02-01: balanced journals, unbalanced rejection, per-asset balance, validations. */
class PostingBalanceTest extends LedgerTestCase
{
    public function test_balanced_journal_is_posted_and_returns_a_reference(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);

        $result = $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '100.50'));

        $this->assertStringStartsWith('LJ-', $result->postingReference);
        $this->assertFalse($result->replayed);
        $journal = JournalEntry::query()->findOrFail($result->journalId);
        $this->assertSame('posted', $journal->status);
        $this->assertSame('v2', $journal->engine);
        $this->assertNotNull($journal->booked_at);
        $this->assertNotNull($journal->value_date);
        $this->assertSame($this->period->id, (int) $journal->accounting_period_id);
        $this->assertSame('100.50', $this->balanceOf($customer));
        $this->assertSame('100.50', $this->balanceOf($custody)); // asset account, debit normal
        $this->assertLedgerInvariants();
    }

    public function test_unbalanced_journal_is_rejected_and_nothing_is_written(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $draft = $this->depositDraft($customer, $custody, $this->bdt, '100.00')->with(['lines' => [
            new JournalLine($custody->id, $this->money($this->bdt, '100.00'), 'D'),
            new JournalLine($customer->id, $this->money($this->bdt, '99.99'), 'C'),
        ]]);
        $before = [JournalEntry::query()->count(), LedgerPosting::query()->count(), DB::table('outbox_events')->count()];

        $this->assertRejected(fn () => $this->ledger->post($draft), UnbalancedJournalException::class);

        $this->assertSame($before, [JournalEntry::query()->count(), LedgerPosting::query()->count(), DB::table('outbox_events')->count()]);
        $this->assertLedgerInvariants();
    }

    public function test_one_sided_journal_and_single_line_are_rejected(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $oneSided = $this->depositDraft($customer, $custody, $this->bdt, '10.00')->with(['lines' => [
            new JournalLine($custody->id, $this->money($this->bdt, '5.00'), 'D'),
            new JournalLine($customer->id, $this->money($this->bdt, '5.00'), 'D'),
        ]]);
        $this->assertRejected(fn () => $this->ledger->post($oneSided), UnbalancedJournalException::class);

        $single = $this->depositDraft($customer, $custody, $this->bdt, '10.00')->with(['lines' => [
            new JournalLine($custody->id, $this->money($this->bdt, '5.00'), 'D'),
        ]]);
        $this->assertRejected(fn () => $this->ledger->post($single), InvalidJournalException::class);
    }

    public function test_zero_amount_and_over_precision_are_rejected(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $zero = $this->depositDraft($customer, $custody, $this->bdt, '10.00')->with(['lines' => [
            new JournalLine($custody->id, $this->money($this->bdt, '0.00'), 'D'),
            new JournalLine($customer->id, $this->money($this->bdt, '0.00'), 'C'),
        ]]);
        $this->assertRejected(fn () => $this->ledger->post($zero), InvalidJournalException::class);

        // 6-decimal asset with amount_scale 3: a 4th decimal is refused.
        config(['fintech.ledger.amount_scale' => 3]);
        $c = $this->customer($this->usdt);
        $k = $this->custody($this->usdt);
        $this->assertRejected(fn () => $this->ledger->post($this->depositDraft($c, $k, $this->usdt, '1.000100')), InvalidJournalException::class);
        $this->ledger->post($this->depositDraft($c, $k, $this->usdt, '1.001000'));
    }

    public function test_every_asset_group_must_balance_on_its_own(): void
    {
        // Totals look equal (110 = 110) but asset BDT is 100 vs 90 and USD is 10 vs 20.
        $snapshot = $this->rateSnapshot();
        $bdtClear = $this->account('FX_CLEARING', 'platform', null, $this->bdt);
        $usdClear = $this->account('FX_CLEARING', 'platform', null, $this->usdt);
        $customerBdt = $this->customer($this->bdt);
        $customerUsd = $this->customer($this->usdt);
        $draft = $this->depositDraft($customerBdt, $bdtClear, $this->bdt, '1.00', null, [
            'entryKind' => 'fx_conversion', 'rateSnapshotId' => $snapshot,
            'lines' => [
                new JournalLine($customerBdt->id, $this->money($this->bdt, '100.00'), 'D'),
                new JournalLine($bdtClear->id, $this->money($this->bdt, '90.00'), 'C'),
                new JournalLine($usdClear->id, $this->money($this->usdt, '10.000000'), 'D'),
                new JournalLine($customerUsd->id, $this->money($this->usdt, '20.000000'), 'C'),
            ],
        ]);
        $this->assertRejected(fn () => $this->ledger->post($draft), UnbalancedJournalException::class);
    }

    public function test_fx_conversion_balances_per_asset_through_fx_clearing_accounts(): void
    {
        $snapshot = $this->rateSnapshot();
        $bdtClear = $this->account('FX_CLEARING', 'platform', null, $this->bdt);
        $usdClear = $this->account('FX_CLEARING', 'platform', null, $this->usdt);
        $customer = $this->makeUser();
        $customerBdt = $this->customer($this->bdt, $customer->id);
        $customerUsd = $this->customer($this->usdt, $customer->id);
        // Fund the customer's USD side first so the debit does not overdraw.
        $this->ledger->post($this->depositDraft($customerUsd, $this->custody($this->usdt), $this->usdt, '100.000000'));

        $draft = $this->depositDraft($customerBdt, $bdtClear, $this->bdt, '1.00', null, [
            'entryKind' => 'fx_conversion', 'rateSnapshotId' => $snapshot,
            'lines' => [
                new JournalLine($customerUsd->id, $this->money($this->usdt, '100.000000'), 'D'),
                new JournalLine($usdClear->id, $this->money($this->usdt, '100.000000'), 'C'),
                new JournalLine($bdtClear->id, $this->money($this->bdt, '10000.00'), 'D'),
                new JournalLine($customerBdt->id, $this->money($this->bdt, '10000.00'), 'C'),
            ],
        ]);
        $this->ledger->post($draft);

        $this->assertSame('10000.00', $this->balanceOf($customerBdt));
        $this->assertSame('0.000000', $this->balanceOf($customerUsd));
        $this->assertLedgerInvariants();
    }

    public function test_multi_asset_standard_journal_and_missing_clearing_are_rejected(): void
    {
        $a = $this->customer($this->bdt);
        $b = $this->customer($this->usdt);
        $ka = $this->custody($this->bdt);
        $kb = $this->custody($this->usdt);
        $draft = $this->depositDraft($a, $ka, $this->bdt, '1.00')->with(['lines' => [
            new JournalLine($ka->id, $this->money($this->bdt, '5.00'), 'D'),
            new JournalLine($a->id, $this->money($this->bdt, '5.00'), 'C'),
            new JournalLine($kb->id, $this->money($this->usdt, '5.000000'), 'D'),
            new JournalLine($b->id, $this->money($this->usdt, '5.000000'), 'C'),
        ]]);
        $this->assertRejected(fn () => $this->ledger->post($draft), InvalidJournalException::class);

        $noClearing = $draft->with(['entryKind' => 'fx_conversion', 'rateSnapshotId' => $this->rateSnapshot()]);
        $this->assertRejected(fn () => $this->ledger->post($noClearing), InvalidJournalException::class);
    }

    public function test_line_asset_must_match_the_account_asset(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $draft = $this->depositDraft($customer, $custody, $this->bdt, '1.00')->with(['lines' => [
            new JournalLine($custody->id, $this->money($this->usdt, '5.000000'), 'D'),
            new JournalLine($customer->id, $this->money($this->usdt, '5.000000'), 'C'),
        ]]);
        $this->assertRejected(fn () => $this->ledger->post($draft), InvalidJournalException::class);
    }

    public function test_account_validation(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);

        $this->assertRejected(fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00')->with(['lines' => [
            new JournalLine(999999999, $this->money($this->bdt, '1.00'), 'D'),
            new JournalLine($customer->id, $this->money($this->bdt, '1.00'), 'C'),
        ]])), InvalidAccountException::class);

        DB::table('ledger_accounts')->where('id', $custody->id)->update(['active' => false]);
        $this->assertRejected(fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00')), InvalidAccountException::class);
        DB::table('ledger_accounts')->where('id', $custody->id)->update(['active' => true]);

        DB::table('ledger_account_types')->where('code', 'CUSTODY')->update(['enabled' => false]);
        $this->assertRejected(fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00')), InvalidAccountException::class);
    }

    public function test_non_negative_account_cannot_be_overdrawn(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '50.00'));

        $withdraw = $this->depositDraft($customer, $custody, $this->bdt, '1.00')->with(['lines' => [
            new JournalLine($customer->id, $this->money($this->bdt, '50.01'), 'D'),
            new JournalLine($custody->id, $this->money($this->bdt, '50.01'), 'C'),
        ]]);
        $this->assertRejected(fn () => $this->ledger->post($withdraw), InsufficientBalanceException::class);

        $ok = $withdraw->with(['idempotencyKey' => $this->key('w'), 'lines' => [
            new JournalLine($customer->id, $this->money($this->bdt, '50.00'), 'D'),
            new JournalLine($custody->id, $this->money($this->bdt, '50.00'), 'C'),
        ]]);
        $this->ledger->post($ok);
        $this->assertSame('0.00', $this->balanceOf($customer));
        $this->assertLedgerInvariants();
    }

    public function test_source_reference_is_validated_and_guest_orders_are_refused(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);

        $this->assertRejected(fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00', null, ['referenceType' => 'made_up'])), InvalidReferenceException::class);
        $this->assertRejected(fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00', null, ['referenceType' => 'order', 'referenceId' => 987654321])), InvalidReferenceException::class);
        $this->assertRejected(fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00', null, ['referenceType' => 'guest_order'])), GuestFlowNotPostableException::class);
        $this->assertRejected(fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00', null, ['referenceId' => 0])), InvalidReferenceException::class);
    }

    public function test_no_open_period_fails_closed(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        DB::table('accounting_periods')->where('id', $this->period->id)->update(['status' => 'closed', 'closed_at' => now(), 'closed_by_type' => 'admin', 'trial_balance_hash' => str_repeat('a', 64)]);
        $this->assertRejected(fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00')), NoOpenPeriodException::class);
    }

    public function test_value_date_window(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $this->assertRejected(fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00', null, ['valueDate' => \Carbon\CarbonImmutable::now()->addDays(2)])), InvalidJournalException::class);
        $this->assertRejected(fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00', null, ['valueDate' => \Carbon\CarbonImmutable::now()->subDays(40)])), InvalidJournalException::class);
        $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00', null, ['valueDate' => \Carbon\CarbonImmutable::now()->subDays(3)]));
        $this->assertLedgerInvariants();
    }
}