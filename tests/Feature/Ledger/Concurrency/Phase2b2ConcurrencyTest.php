<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger\Concurrency;

use App\Models\Currency;
use App\Services\LedgerService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Phase 2B-2 (O2): REAL parallel-process tests of the available-balance guard (separate OS processes,
 * separate DB connections, shared start barrier). Commits real data and cleans it up in tearDown.
 * Run by path, sequentially:
 *
 *   docker exec payment-exchange-app php artisan test tests/Feature/Ledger/Concurrency/Phase2b2ConcurrencyTest.php
 *
 * Wallet 100.00 throughout. Flags are set per worker process; nothing is enabled globally.
 */
#[Group('ledger-concurrency')]
#[Group('phase2b2')]
class Phase2b2ConcurrencyTest extends TestCase
{
    use WithdrawalHoldsConcurrencyHarness {
        setUp as protected harnessSetUp;
        tearDown as protected harnessTearDown;
    }

    private const GUARD_MESSAGE = 'Insufficient available balance: part of the balance is reserved by pending operations.';

    private Currency $toCurrency;

    protected function setUp(): void
    {
        $this->harnessSetUp();
        $this->toCurrency = Currency::factory()->create([
            'code' => 'X'.strtoupper($this->tag), 'type' => 'stablecoin', 'status' => 'active',
            'available_for_sell' => true, 'min_sell' => '1.00000000', 'max_sell' => '100000.00000000',
        ]);
    }

    protected function tearDown(): void
    {
        DB::statement('SET session_replication_role = replica');
        if (isset($this->wallet)) {
            DB::table('reconciliation_cases')->where('case_type', 'wallet_ledger_drift')->where('internal_ref', 'wallet:'.$this->wallet->id)->delete();
            DB::table('outbox_events')->where('event_type', 'wallet.ledger_drift_detected')
                ->whereRaw("payload->'entity'->>'id' = ?", [(string) $this->wallet->id])->delete();
        }
        DB::table('exchange_requests')->where('user_id', $this->user->id ?? 0)->delete();
        $accountIds = DB::table('ledger_accounts')->where('currency_id', $this->toCurrency->id ?? 0)->pluck('id')->all();
        $journalIds = DB::table('ledger_postings')->whereIn('ledger_account_id', $accountIds)->pluck('journal_entry_id')->all();
        DB::table('ledger_postings')->whereIn('journal_entry_id', $journalIds)->delete();
        DB::table('journal_entries')->whereIn('id', $journalIds)->delete();
        DB::table('ledger_accounts')->whereIn('id', $accountIds)->delete();
        DB::table('wallets')->where('currency_id', $this->toCurrency->id ?? 0)->delete();
        DB::table('currencies')->where('id', $this->toCurrency->id ?? 0)->delete();
        DB::statement('SET session_replication_role = origin');

        $this->harnessTearDown();
    }

    /**
     * Same barrier technique as the harness race(), with the Phase 2B-2 worker.
     *
     * @param  list<array<string,mixed>>  $jobs
     * @return list<array<string,mixed>>
     */
    private function race2b2(array $jobs): array
    {
        $startAt = microtime(true) + 5.0;
        $script = base_path('tests/Support/phase2b2_worker.php');
        $running = [];
        foreach ($jobs as $job) {
            $job += ['admin_id' => $this->admin->id, 'start_at' => $startAt, 'config' => self::FLAGS_ON];
            $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $cmd = 'php '.escapeshellarg($script).' '.escapeshellarg(base_path('vendor/autoload.php')).' '.escapeshellarg(json_encode($job));
            $running[] = [proc_open($cmd, $spec, $pipes), $pipes];
        }
        $out = [];
        foreach ($running as [$proc, $pipes]) {
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
            $decoded = json_decode($stdout, true);
            $this->assertIsArray($decoded, "worker produced no JSON. stdout={$stdout} stderr={$stderr}");
            $out[] = $decoded;
        }

        return $out;
    }

    private function adjustJob(string $amount): array
    {
        return ['action' => 'adjust', 'wallet_id' => $this->wallet->id, 'amount' => $amount];
    }

    private function sellJob(string $amount): array
    {
        return [
            'action' => 'exchange_sell', 'user_id' => $this->user->id,
            'from_currency_id' => $this->currency->id, 'to_currency_id' => $this->toCurrency->id, 'amount' => $amount,
        ];
    }

    private function txOfType(string $type): int
    {
        return DB::table('wallet_transactions')->where('wallet_id', $this->wallet->id)->where('type', $type)->count();
    }

    /** @param array<string,mixed> $r */
    private function isGuardRefusal(array $r): bool
    {
        return $r['status'] === 422 && ($r['body']['message'] ?? null) === self::GUARD_MESSAGE;
    }

    public function test_two_debits_racing_on_reserved_funds_never_both_pass(): void
    {
        $this->fund('100.00000000');
        $this->submitHoldBacked('60.00000000'); // reserved 60, available 40

        // Three debits of 30 against available 40: exactly one fits.
        $results = $this->race2b2([$this->adjustJob('-30'), $this->adjustJob('-30'), $this->sellJob('30')]);

        $ok = array_values(array_filter($results, fn ($r) => in_array($r['status'], [200, 201], true)));
        $refused = array_values(array_filter($results, fn ($r) => $this->isGuardRefusal($r)));
        $this->assertCount(1, $ok, json_encode($results));
        $this->assertCount(2, $refused, json_encode($results));
        foreach ([$results[0], $results[1]] as $adjust) {
            if ($adjust['status'] === 422) {
                $this->assertSame('INSUFFICIENT_AVAILABLE_BALANCE', $adjust['body']['code']);
            }
        }
        $this->assertSame('70.00000000', $this->walletBalance());
        $this->assertSame(1, DB::table('wallet_transactions')->where('wallet_id', $this->wallet->id)->count(), 'exactly one debit row');
        $this->assertSame($results[2]['status'] === 201 ? 1 : 0, DB::table('exchange_requests')->where('user_id', $this->user->id)->count());
        $b = $this->reader();
        $this->assertSame(0, bccomp($b['reserved'], '60', 8), 'the reservation is untouched');
        $this->assertSame(0, bccomp($b['available'], '10', 8));
        $this->assertConsistent('two debits vs reserved funds');
    }

    public function test_admin_adjust_racing_withdrawal_submit_has_exactly_one_winner(): void
    {
        $this->fund('100.00000000');

        $results = $this->race2b2([
            $this->adjustJob('-60'),
            ['action' => 'submit', 'user_id' => $this->user->id, 'currency_id' => $this->currency->id, 'amount' => '60.00000000', 'address' => 'TP2b2'.$this->tag],
        ]);
        [$adjust, $submit] = $results;

        $this->adoptWithdrawals();
        if ($adjust['status'] === 200) {
            // Adjust committed first: the submit saw total 40 and was refused at submit.
            $this->assertSame(422, $submit['status'], json_encode($results));
            $this->assertSame('Insufficient balance', $submit['body']['errors']['amount'][0] ?? null);
            $this->assertSame('40.00000000', $this->walletBalance());
            $this->assertCount(0, $this->withdrawalIds);
        } else {
            // Submit committed first: the adjust met reserved 60 and was refused by the guard.
            $this->assertSame(201, $submit['status'], json_encode($results));
            $this->assertTrue($this->isGuardRefusal($adjust), json_encode($results));
            $this->assertSame('INSUFFICIENT_AVAILABLE_BALANCE', $adjust['body']['code']);
            $this->assertSame('100.00000000', $this->walletBalance());
            $this->assertCount(1, $this->withdrawalIds);
            $this->assertSame(0, bccomp($this->reader()['reserved'], '60', 8));
        }
        $this->assertSame(0, bccomp($this->reader()['available'], '40', 8), 'either way 40.00 stays spendable, never negative');
        $this->assertConsistent('adjust vs submit');
    }

    public function test_exchange_debit_racing_withdrawal_settle_both_fit_and_settle_exactly_once(): void
    {
        $this->fund('100.00000000');
        $w = $this->submitHoldBacked('60.00000000'); // reserved 60, available 40

        $results = $this->race2b2([
            ['action' => 'approve', 'withdrawal_id' => $w->id],
            $this->sellJob('40'),
        ]);

        $this->assertSame(200, $results[0]['status'], json_encode($results));
        $this->assertSame(201, $results[1]['status'], json_encode($results));
        $this->assertSame('0.00000000', $this->walletBalance());
        $this->assertSame(1, $this->debits(), 'one withdrawal debit');
        $this->assertSame(1, $this->txOfType('exchange_debit'), 'one exchange debit');
        $this->assertSame('SETTLED', $this->holdFor($w->id)->state);
        $this->assertSame(1, $this->holdEvents('hold.settled', (int) $this->holdFor($w->id)->id));
        $b = $this->reader();
        $this->assertSame(0, bccomp($b['reserved'], '0', 8));
        $this->assertSame(0, bccomp($b['available'], '0', 8));
        $this->assertConsistent('exchange debit vs settle (fits)');
    }

    /** Phase 2B-2 (O5): two parallel compare runs on one drifting wallet open exactly ONE drift case and ONE event. */
    public function test_parallel_ledger_compare_runs_open_exactly_one_drift_case(): void
    {
        $this->fund('100.00000000');
        // Legacy customer account with no postings: ledger 0, operational 100 -> DRIFT 100.
        app(LedgerService::class)->customerAssetAccount((int) $this->user->id, (int) $this->currency->id);
        $before = DB::table('wallets')->where('id', $this->wallet->id)->value('balance');

        $job = ['action' => 'compare', 'wallet_id' => $this->wallet->id, 'config' => array_merge(self::FLAGS_ON, ['fintech.ledger.enabled' => true])];
        $results = $this->race2b2([$job, $job, $job]);

        $caseIds = [];
        $created = 0;
        foreach ($results as $r) {
            $this->assertSame(1, $r['status'], 'every run reports DRIFT: '.json_encode($results));
            $this->assertSame('failed', $r['body']['outcome']);
            $this->assertSame('DRIFT', $r['body']['results'][0]['status']);
            $this->assertSame('100', $r['body']['results'][0]['difference']);
            $caseIds[] = $r['body']['results'][0]['case_id'];
            $created += $r['body']['cases_opened'];
        }
        $this->assertCount(1, array_unique($caseIds), 'all runs report the same case');
        $this->assertSame(1, $created, 'exactly one run created it');
        $this->assertSame(1, DB::table('reconciliation_cases')->where('case_type', 'wallet_ledger_drift')->where('internal_ref', 'wallet:'.$this->wallet->id)->count());
        $this->assertSame(1, DB::table('outbox_events')->where('event_type', 'wallet.ledger_drift_detected')
            ->whereRaw("payload->'entity'->>'id' = ?", [(string) $this->wallet->id])->count());
        $this->assertSame($before, DB::table('wallets')->where('id', $this->wallet->id)->value('balance'), 'never corrected');
    }

    public function test_exchange_debit_racing_withdrawal_settle_cannot_spend_the_settling_reservation(): void
    {
        $this->fund('100.00000000');
        $w = $this->submitHoldBacked('60.00000000'); // reserved 60, available 40

        $results = $this->race2b2([
            ['action' => 'approve', 'withdrawal_id' => $w->id],
            $this->sellJob('41'),
        ]);

        $this->assertSame(200, $results[0]['status'], 'the settle always succeeds: '.json_encode($results));
        $this->assertSame(422, $results[1]['status'], json_encode($results));
        // Before the settle commits the guard refuses (41 > available 40); after it, the total check does (41 > 40).
        $this->assertContains($results[1]['body']['message'], [self::GUARD_MESSAGE, 'Insufficient wallet balance.']);
        $this->assertSame('40.00000000', $this->walletBalance());
        $this->assertSame(0, $this->txOfType('exchange_debit'));
        $this->assertSame(0, DB::table('exchange_requests')->where('user_id', $this->user->id)->count());
        $this->assertSame('SETTLED', $this->holdFor($w->id)->state);
        $this->assertConsistent('exchange debit vs settle (does not fit)');
    }
}
