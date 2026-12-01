<?php

namespace Tests\Feature\Ledger;

use App\Domain\Ledger\AccountingPeriodService;
use App\Domain\Ledger\Exceptions\InvalidJournalException;
use App\Domain\Ledger\Exceptions\NonAuthoritativeActorException;
use App\Domain\Ledger\Exceptions\PeriodException;
use App\Domain\Ledger\JournalLine;
use App\Domain\Ledger\TrialBalance;
use App\Models\JournalEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** AT-M02-07: accounting period close and compensating entries in an open period. */
class PeriodTest extends LedgerTestCase
{
    private function close(string $code, string $actor = 'admin', ?int $actorId = 1, string $reason = 'month end', ?string $approver = 'admin', ?int $approverId = 2)
    {
        return (new AccountingPeriodService())->close($code, $actor, $actorId, $reason, $approver, $approverId);
    }

    /** A closed past period holding one posted journal, then back to real time with the open period. */
    private function closedPastPeriodWithJournal(): array
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $this->travelTo(CarbonImmutable::now()->subDays(5));
        $past = $this->openPeriod(CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDays(2)->subHours(1));
        $posted = $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '100.00'));
        $closed = $this->close($past->code);
        $this->travelBack();

        return [$customer, $custody, $posted, $closed];
    }

    public function test_close_records_hash_actor_audit_and_outbox_event(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '40.00'));

        $closed = $this->close($this->period->code);

        $this->assertSame('closed', $closed->status);
        $this->assertSame(64, strlen($closed->trial_balance_hash));
        $this->assertSame((new TrialBalance())->periodHash($closed->id), $closed->trial_balance_hash);
        $this->assertSame('admin', $closed->closed_by_type);
        $this->assertSame('month end', $closed->close_reason);
        $audit = DB::table('ledger_audit_events')->where('event', 'period_closed')->first();
        $this->assertSame($closed->id, (int) $audit->accounting_period_id);
        $this->assertSame(1, DB::table('outbox_events')->where('event_type', 'ledger.period.closed')->count());
        $this->assertLedgerInvariants();
    }

    public function test_close_rules(): void
    {
        $code = $this->period->code;
        $this->assertRejected(fn () => $this->close($code, 'admin', 1, ' ', 'admin', 2), InvalidJournalException::class);
        $this->assertRejected(fn () => $this->close($code, 'admin', 1, 'x', null, null), InvalidJournalException::class);
        $this->assertRejected(fn () => $this->close($code, 'admin', 1, 'x', 'admin', 1), InvalidJournalException::class);
        $this->assertRejected(fn () => $this->close($code, 'agio', 1, 'x', 'admin', 2), NonAuthoritativeActorException::class);
        $this->assertRejected(fn () => $this->close('NOPE', 'admin', 1, 'x', 'admin', 2), PeriodException::class);

        $this->close($code);
        $this->assertRejected(fn () => $this->close($code), PeriodException::class);
    }

    public function test_close_is_refused_while_a_journal_is_pending(): void
    {
        DB::statement(
            "INSERT INTO journal_entries (uuid, reference_type, reference_id, description, status, actor_type, engine, accounting_period_id, created_at, updated_at)"
            . " VALUES (gen_random_uuid(), 'adjustment', 1, 'stuck', 'pending', 'system', 'v2', ?, now(), now())",
            [$this->period->id],
        );
        $this->assertRejected(fn () => $this->close($this->period->code), PeriodException::class);
        $this->assertSame('open', $this->period->refresh()->status);
    }

    public function test_a_closed_period_is_never_reopened_or_changed(): void
    {
        $closed = $this->close($this->period->code);

        $this->assertRejected(fn () => DB::table('accounting_periods')->where('id', $closed->id)->update(['status' => 'open']));
        $this->assertRejected(fn () => DB::table('accounting_periods')->where('id', $closed->id)->update(['close_reason' => 'edited']));
        $this->assertRejected(fn () => DB::table('accounting_periods')->where('id', $closed->id)->delete());
    }

    public function test_the_database_rejects_a_posted_transition_into_a_closed_period(): void
    {
        [$customer, $custody, , $closed] = $this->closedPastPeriodWithJournal();
        $id = (int) DB::selectOne(
            "INSERT INTO journal_entries (uuid, reference_type, reference_id, description, status, actor_type, engine, idempotency_key, content_hash,"
            . " posting_reference, entry_kind, booked_at, value_date, accounting_period_id, created_at, updated_at)"
            . " VALUES (gen_random_uuid(), 'adjustment', 1, 'late', 'pending', 'system', 'v2', 'late:entry:0001', repeat('a', 64), 'LJ-LATE-0001', 'standard',"
            . " ?, current_date, ?, now(), now()) RETURNING id",
            [$closed->starts_at->format('Y-m-d H:i:s.uP'), $closed->id],
        )->id;
        foreach ([[$custody->id, 10, 0], [$customer->id, 0, 10]] as $i => [$account, $debit, $credit]) {
            DB::table('ledger_postings')->insert([
                'journal_entry_id' => $id, 'ledger_account_id' => $account, 'debit' => $debit, 'credit' => $credit,
                'currency_id' => $this->bdt->id, 'line_no' => $i + 1, 'created_at' => now(),
            ]);
        }

        $this->assertRejected(fn () => DB::update("UPDATE journal_entries SET status = 'posted', posted_at = now() WHERE id = ?", [$id]));
    }

    public function test_a_correction_for_a_closed_period_posts_in_the_open_period_and_links_back(): void
    {
        [$customer, $custody, $posted, $closed] = $this->closedPastPeriodWithJournal();
        $this->assertSame('closed', $closed->status);

        $reversal = $this->ledger->reverse($posted->postingReference, $this->request('rev:closed:01', 'wrong deposit'));

        $this->assertSame($this->period->code, $reversal->periodCode);
        $this->assertNotSame($closed->code, $reversal->periodCode);
        $rev = JournalEntry::query()->findOrFail($reversal->journalId);
        $this->assertSame($posted->journalId, (int) $rev->reversal_of);
        $this->assertSame('0.00', $this->balanceOf($customer));
        // The closed period still hashes to the value recorded when it was closed.
        $this->assertSame($closed->trial_balance_hash, (new TrialBalance())->periodHash($closed->id));
        $this->assertLedgerInvariants();
    }

    public function test_periods_cannot_overlap(): void
    {
        $this->assertRejected(fn () => $this->openPeriod(CarbonImmutable::now(), CarbonImmutable::now()->addDay()), PeriodException::class);
    }
}
