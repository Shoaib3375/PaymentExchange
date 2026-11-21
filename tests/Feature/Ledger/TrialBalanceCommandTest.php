<?php

namespace Tests\Feature\Ledger;

use App\Domain\Ledger\AccountingPeriodService;
use App\Models\JournalEntry;
use App\Models\LedgerPosting;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Exception\InvalidOptionException;

/**
 * FE-M02 trial balance command: per-asset totals, integrity checks, exit codes, read-only.
 * Defects are seeded with session_replication_role = replica (superuser test connection, inside
 * the rolled-back test transaction), which switches the immutability triggers off.
 */
class TrialBalanceCommandTest extends LedgerTestCase
{
    private function trial(array $options = []): array
    {
        $code = Artisan::call('fintech:ledger-trial-balance', array_merge(['--scope' => 'v2', '--json' => true], $options));

        return [$code, json_decode(Artisan::output(), true)];
    }

    private function seedActivity(): array
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $posted = $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '75.00'));
        $this->ledger->post($this->depositDraft($this->customer($this->usdt), $this->custody($this->usdt), $this->usdt, '3.500000'));

        return [$customer, $custody, $posted];
    }

    public function test_reports_totals_per_asset_and_never_mixes_assets(): void
    {
        $this->seedActivity();

        [$code, $report] = $this->trial(['--fail-on-imbalance' => true, '--accounts' => true]);

        $this->assertSame(0, $code);
        $this->assertSame('OK', $report['status']);
        $this->assertSame('none', $report['writes']);
        $byAsset = [];
        foreach ($report['totals'] as $t) {
            $byAsset[$t['asset_key']] = $t;
            $this->assertTrue($t['balanced']);
            $this->assertSame('0', $t['difference']);
        }
        $this->assertSame('75', $byAsset[$this->bdt->asset_key]['debit']);
        $this->assertSame('3.5', $byAsset[$this->usdt->asset_key]['credit']);
        $this->assertCount(4, $report['accounts']);
    }

    public function test_filters_by_asset_and_period(): void
    {
        $this->seedActivity();

        [, $one] = $this->trial(['--asset' => $this->bdt->asset_key]);
        $this->assertCount(1, $one['totals']);
        [, $period] = $this->trial(['--period' => $this->period->code]);
        $this->assertCount(2, $period['totals']);
        [, $future] = $this->trial(['--as-of' => now()->subYears(5)->toIso8601String()]);
        $this->assertSame([], $future['totals']);
    }

    public function test_the_command_writes_nothing_and_has_no_fix_option(): void
    {
        $this->seedActivity();
        $before = [JournalEntry::query()->count(), LedgerPosting::query()->count(), DB::table('outbox_events')->count(), DB::table('ledger_audit_events')->count(), DB::table('journal_entries')->max('updated_at')];

        $this->trial(['--accounts' => true]);

        $this->assertSame($before, [JournalEntry::query()->count(), LedgerPosting::query()->count(), DB::table('outbox_events')->count(), DB::table('ledger_audit_events')->count(), DB::table('journal_entries')->max('updated_at')]);
        foreach (['--apply' => true, '--fix' => true] as $option => $value) {
            try {
                Artisan::call('fintech:ledger-trial-balance', [$option => $value]);
                $this->fail("Option {$option} must not exist.");
            } catch (InvalidOptionException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(2, Artisan::call('fintech:ledger-trial-balance', ['--scope' => 'bogus']));
    }

    public function test_detects_an_unbalanced_journal_and_missing_evidence(): void
    {
        $this->seedActivity();
        DB::statement('SET LOCAL session_replication_role = replica');
        $id = (int) DB::selectOne(
            "INSERT INTO journal_entries (uuid, reference_type, reference_id, description, status, actor_type, engine, idempotency_key, content_hash,"
            . " posting_reference, entry_kind, booked_at, posted_at, value_date, accounting_period_id, created_at, updated_at)"
            . " VALUES (gen_random_uuid(), 'adjustment', 1, 'seeded defect', 'posted', 'system', 'v2', 'defect:key:0001', repeat('b', 64), 'LJ-DEFECT-0001',"
            . " 'standard', now(), now(), current_date, ?, now(), now()) RETURNING id",
            [$this->period->id],
        )->id;
        DB::table('ledger_postings')->insert([
            'journal_entry_id' => $id, 'ledger_account_id' => $this->custody($this->bdt)->id, 'debit' => 10, 'credit' => 0,
            'currency_id' => $this->bdt->id, 'line_no' => 1, 'created_at' => now(),
        ]);
        DB::statement('SET LOCAL session_replication_role = origin');

        [$code, $report] = $this->trial(['--fail-on-imbalance' => true]);

        $this->assertSame(1, $code);
        $this->assertSame('ATTENTION', $report['status']);
        $this->assertContains($id, $report['findings']['v2.unbalanced_journal']['ids']);
        $this->assertContains($id, $report['findings']['v2.fewer_than_two_postings']['ids']);
        $this->assertContains($id, $report['findings']['v2.incomplete_or_missing_evidence']['ids']);
        $bdt = collect($report['totals'])->firstWhere('asset_key', $this->bdt->asset_key);
        $this->assertFalse($bdt['balanced']);
        $this->assertSame('10', $bdt['difference']);
    }

    public function test_detects_pending_journal_negative_balance_and_tampered_closed_period(): void
    {
        [$customer, , $posted] = $this->seedActivity();
        DB::statement(
            "INSERT INTO journal_entries (uuid, reference_type, reference_id, description, status, actor_type, engine, created_at, updated_at)"
            . " VALUES (gen_random_uuid(), 'adjustment', 1, 'stuck', 'pending', 'system', 'v2', now(), now())"
        );
        $closed = (new AccountingPeriodService())->close($this->period->code, 'admin', 1, 'month end', 'admin', 2);

        DB::statement('SET LOCAL session_replication_role = replica');
        DB::table('ledger_postings')->where('journal_entry_id', $posted->journalId)->where('ledger_account_id', $customer->id)->update(['credit' => 1]);
        DB::statement('SET LOCAL session_replication_role = origin');

        [$code, $report] = $this->trial(['--fail-on-imbalance' => true]);

        $this->assertSame(1, $code);
        $this->assertSame(1, $report['findings']['v2.pending_journal_committed']['count']);
        $this->assertSame([$closed->code], $report['findings']['v2.closed_period_hash_mismatch']['ids']);
        $this->assertSame(1, $report['findings']['v2.unbalanced_journal']['count']);
    }

    public function test_detects_a_reversal_pair_that_does_not_cancel(): void
    {
        [, , $posted] = $this->seedActivity();
        $reversal = $this->ledger->reverse($posted->postingReference, $this->request('rev:tb:00001'));
        $this->assertLedgerInvariants();

        DB::statement('SET LOCAL session_replication_role = replica');
        DB::table('ledger_postings')->where('journal_entry_id', $reversal->journalId)->update(['debit' => DB::raw('debit * 2'), 'credit' => DB::raw('credit * 2')]);
        DB::statement('SET LOCAL session_replication_role = origin');

        [, $report] = $this->trial();
        $this->assertSame(1, $report['findings']['v2.reversal_pair_inconsistent']['count']);
    }

    public function test_detects_a_non_negative_account_below_zero(): void
    {
        [$customer] = $this->seedActivity();
        DB::statement('SET LOCAL session_replication_role = replica');
        DB::table('ledger_postings')->where('ledger_account_id', $customer->id)->update(['credit' => 0, 'debit' => 5]);
        DB::statement('SET LOCAL session_replication_role = origin');

        [, $report] = $this->trial();
        $this->assertContains($customer->id, $report['findings']['v2.non_negative_account_is_negative']['ids']);
    }

    public function test_text_output_mentions_that_nothing_was_changed(): void
    {
        $this->seedActivity();
        Artisan::call('fintech:ledger-trial-balance', ['--scope' => 'v2']);
        $this->assertStringContainsString('Nothing was changed or corrected', Artisan::output());
    }
}
