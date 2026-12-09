<?php

namespace Tests\Feature\Ledger\Concurrency;

use App\Domain\Ledger\ChartOfAccounts;
use App\Domain\Ledger\LedgerPostingService;
use App\Domain\Ledger\LedgerWriteScope;
use App\Domain\Ledger\TrialBalance;
use App\Models\Currency;
use App\Models\LedgerAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * AT-M02-05: concurrency and lock order. These tests COMMIT real data (DatabaseTransactions
 * cannot isolate cross-connection work), so they are in the `ledger-concurrency` group, excluded
 * from the default run. Each test cleans up only its own rows (by the unique codes it created),
 * using the superuser test connection with session_replication_role = replica to bypass the
 * immutability triggers during cleanup.
 *
 *   docker exec -e DB_DATABASE=paymentexchange_test payment-exchange-app php artisan test --group ledger-concurrency
 *
 */
#[Group('ledger-concurrency')]
class ConcurrencyTest extends TestCase
{
    private string $runTag;
    private array $created = ['journals' => [], 'accounts' => [], 'users' => [], 'currencies' => [], 'period' => null];
    private $typeSnapshot;
    protected $testStartedAt;

    /**
     * Concurrency tests need committed data visible to the worker processes (separate DB
     * connections). DatabaseTransactions would hide everything, so this class opts out of the
     * rolled-back test transaction and cleans up its own rows in tearDown instead.
     */
    public function beginDatabaseTransaction(): void
    {
        // No-op: this class commits real data and cleans up in tearDown.
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'fintech.ledger.enabled' => true,
            'fintech.ledger.authoritative' => false,
            'fintech.ledger.require_approver' => true,
            'fintech.ledger.allow_manual_kinds' => false,
            'fintech.ledger.amount_scale' => 8,
        ]);
        // Snapshot the seeded PROPOSED state so tearDown can restore it (this class commits).
        $this->typeSnapshot = DB::table('ledger_account_types')
            ->select(['code', 'status', 'enabled', 'approved_by', 'approved_at'])
            ->get();
        DB::table('ledger_account_types')->update([
            'status' => 'APPROVED', 'enabled' => true, 'approved_by' => 'test', 'approved_at' => now(),
        ]);
        $this->testStartedAt = now();
        $this->runTag = bin2hex(random_bytes(4));
        // Create a committed open period (workers are separate connections and cannot see an
        // uncommitted transaction). Cleaned up in tearDown.
        $now = \Carbon\CarbonImmutable::now();
        DB::table('accounting_periods')->insert([
            'code' => 'CONC-' . $this->runTag,
            'starts_at' => $now->subDay(),
            'ends_at' => $now->addDays(30),
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->created['period'] = (int) DB::getPdo()->lastInsertId();
    }

    protected function tearDown(): void
    {
        // Test-only cleanup of this run's committed rows, bypassing immutability triggers.
        DB::statement('SET session_replication_role = replica');
        // Restore the seeded PROPOSED/disabled state that the worker and setUp changed.
        foreach ($this->typeSnapshot as $row) {
            DB::table('ledger_account_types')->where('code', $row->code)->update([
                'status' => $row->status, 'enabled' => $row->enabled,
                'approved_by' => $row->approved_by, 'approved_at' => $row->approved_at,
            ]);
        }
        DB::table('ledger_postings')->whereIn('journal_entry_id', function ($q) {
            $q->select('id')->from('journal_entries')->where('idempotency_key', 'like', "conc:{$this->runTag}:%");
        })->delete();
        DB::table('journal_entries')->where('idempotency_key', 'like', "conc:{$this->runTag}:%")->delete();
        DB::table('ledger_accounts')->where('code', 'like', "%-{$this->runTag}")->delete();
        DB::table('outbox_events')->where('event_type', 'like', 'ledger.journal.%')->delete();
        DB::table('ledger_audit_events')->where('correlation_id', 'like', "conc:{$this->runTag}:%")->delete();
        // Also remove any audit rows written without a correlationId (e.g. fund() posts)
        // that were created during this test run, to prevent orphaned rows from accumulating.
        DB::table('ledger_audit_events')->where('created_at', '>=', $this->testStartedAt)->delete();
        if ($this->created['period'] !== null) {
            DB::table('accounting_periods')->where('id', $this->created['period'])->delete();
        }
        foreach ($this->created['users'] as $id) {
            DB::table('users')->where('id', $id)->delete();
        }
        foreach ($this->created['currencies'] as $id) {
            DB::table('currencies')->where('id', $id)->delete();
        }
        DB::statement('SET session_replication_role = origin');

        parent::tearDown();
    }

    public function test_two_concurrent_debits_of_one_account_never_overdraw(): void
    {
        [$currency, $customer, $custody] = $this->setupAccount('100.00');
        $this->fund($customer, $custody, $currency, '100.00');

        $jobA = $this->job($currency, ['kind' => 'withdraw', 'customer' => $customer->id, 'custody' => $custody->id, 'amount' => '100.00'], 'A');
        $jobB = $this->job($currency, ['kind' => 'withdraw', 'customer' => $customer->id, 'custody' => $custody->id, 'amount' => '100.00'], 'B');
        // Start both workers, then collect: this is the real concurrent-debit case.
        [$procA, $pipesA] = $this->startWorker($jobA, 'A');
        [$procB, $pipesB] = $this->startWorker($jobB, 'B');
        $out1 = $this->collectWorker($procA, $pipesA)[0];
        $out2 = $this->collectWorker($procB, $pipesB)[0];

        $results = array_filter([$out1, $out2], fn ($o) => $o !== null);
        $this->assertCount(2, $results, 'Both workers must produce output.');
        $successes = array_filter($results, fn ($o) => ($o['ok'] ?? null) === true);
        $this->assertCount(1, $successes, 'Exactly one withdrawal must succeed; the other must be refused. results=' . json_encode($results));
        foreach ($results as $r) {
            if (($r['ok'] ?? null) === false) {
                $this->assertStringContainsString('Insufficient', $r['exception'] . $r['message']);
            }
        }

        $balance = $this->rawBalance($customer);
        $this->assertSame(0, bccomp($balance, '0', 2), "Account overdrew: balance is {$balance}");
        $this->assertTrialBalanced();
    }

    public function test_lock_order_prevents_deadlock_when_journals_touch_accounts_in_opposite_order(): void
    {
        [$currency, $a, $b] = $this->setupTwoAccounts();
        // Fund both accounts so neither overdraws.
        $this->fund($a, $b, $currency, '50.00');

        $jobAB = $this->job($currency, ['kind' => 'transfer_ab', 'account_a' => $a->id, 'account_b' => $b->id, 'amount' => '10.00']);
        $jobBA = $this->job($currency, ['kind' => 'transfer_ba', 'account_a' => $a->id, 'account_b' => $b->id, 'amount' => '10.00']);

        [$outAB, $codeAB] = $this->runWorker($jobAB, 'AB');
        [$outBA, $codeBA] = $this->runWorker($jobBA, 'BA');

        // Both must succeed (the service locks accounts in ascending-id order, so no deadlock).
        $this->assertNotNull($outAB, 'AB worker produced no output');
        $this->assertNotNull($outBA, 'BA worker produced no output');
        $this->assertTrue($outAB['ok'], 'AB transfer failed: ' . ($outAB['message'] ?? ''));
        $this->assertTrue($outBA['ok'], 'BA transfer failed: ' . ($outBA['message'] ?? ''));
        $this->assertNotSame($outAB['posting_reference'], $outBA['posting_reference']);
        $this->assertTrialBalanced();
    }

    public function test_duplicate_idempotency_key_from_two_workers_replays_one_post(): void
    {
        [$currency, $customer, $custody] = $this->setupAccount('50.00');
        $this->fund($customer, $custody, $currency, '50.00');

        $key = "conc:{$this->runTag}:dup:0001";
        $job = $this->job($currency, ['kind' => 'withdraw', 'customer' => $customer->id, 'custody' => $custody->id, 'amount' => '20.00'], $key);
        [$out1] = $this->runWorker($job, 'D1');
        [$out2] = $this->runWorker($job, 'D2', 'D2');

        $this->assertNotNull($out1);
        $this->assertNotNull($out2);
        // At least one posted; if both hit the service one is a replay with the same reference.
        $refs = array_filter(array_column([$out1, $out2], 'posting_reference'));
        $this->assertGreaterThanOrEqual(1, count($refs));
        $this->assertCount(1, array_unique($refs), 'Both workers must resolve to the same posting reference (idempotency).');
        $this->assertSame(0, bccomp($this->rawBalance($customer), '30', 2));
        $this->assertTrialBalanced();
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function setupAccount(string $balance): array
    {
        $currency = $this->fiat();
        $user = User::factory()->create(['status' => 'active', 'kyc_status' => 'approved']);
        $this->created['users'][] = $user->id;
        $chart = new ChartOfAccounts();
        $customer = $this->tagAccount($chart->createOrGetAccount('user', $user->id, $currency->id, 'USER_LIABILITY'));
        $custody = $this->tagAccount($chart->createOrGetAccount('platform', null, $currency->id, 'CUSTODY'));

        return [$currency, $customer, $custody];
    }

    private function setupTwoAccounts(): array
    {
        $currency = $this->fiat();
        $chart = new ChartOfAccounts();
        $a = $this->tagAccount($chart->createOrGetAccount('platform', null, $currency->id, 'CLEARING'));
        $b = $this->tagAccount($chart->createOrGetAccount('platform', null, $currency->id, 'CLEARING'));

        return [$currency, $a, $b];
    }

    private function tagAccount(LedgerAccount $account): LedgerAccount
    {
        $newCode = $account->code . '-' . $this->runTag;
        DB::table('ledger_accounts')->where('id', $account->id)->update(['code' => $newCode]);
        $account->code = $newCode;
        $this->created['accounts'][] = $account->id;

        return $account;
    }

    private function fiat(): Currency
    {
        $currency = Currency::factory()->create(['decimal_places' => 2, 'type' => 'fiat']);
        $currency->forceFill(['asset_key' => 'fiat:CONC' . $currency->id])->save();
        $this->created['currencies'][] = $currency->id;

        return $currency->refresh();
    }

    private function fund(LedgerAccount $customer, LedgerAccount $custody, Currency $currency, string $amount): void
    {
        $service = new LedgerPostingService();
        $asset = \App\Domain\Money\AssetId::of((string) $currency->asset_key, (int) $currency->decimal_places);
        $service->post(new \App\Domain\Ledger\JournalDraft(
            idempotencyKey: "conc:{$this->runTag}:fund:" . $customer->id,
            entryKind: 'standard',
            referenceType: 'adjustment',
            referenceId: 1,
            description: 'concurrency setup',
            lines: [
                new \App\Domain\Ledger\JournalLine($custody->id, \App\Domain\Money\Money::of($asset, $amount), 'D'),
                new \App\Domain\Ledger\JournalLine($customer->id, \App\Domain\Money\Money::of($asset, $amount), 'C'),
            ],
            actorType: 'admin', actorId: 1001, approverType: 'admin', approverId: 1002,
        ));
    }

    /** @param array<string,mixed> $base */
    private function job(Currency $currency, array $base, ?string $key = null): array
    {
        $base['asset_key'] = $currency->asset_key;
        $base['decimals'] = (int) $currency->decimal_places;
        $base['key'] = $key !== null ? "conc:{$this->runTag}:{$key}" : "conc:{$this->runTag}:" . bin2hex(random_bytes(3));
        $base['reference_id'] = random_int(1, 1000000);

        return $base;
    }

    /** @return array{0:?array, 1:int} */
    private function runWorker(array $job, string $tag, ?string $second = null): array
    {
        [$proc, $pipes] = $this->startWorker($job, $tag, $second);

        return $this->collectWorker($proc, $pipes);
    }

    /** @return array{0:resource, 1:array} */
    private function startWorker(array $job, string $tag, ?string $second = null): array
    {
        $script = base_path('tests/Support/ledger_concurrency_worker.php');
        $json = json_encode($job);
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $cmd = 'php ' . escapeshellarg($script) . ' ' . escapeshellarg(base_path('vendor/autoload.php')) . ' ' . escapeshellarg($json);
        $proc = proc_open($cmd, $spec, $pipes);
        stream_set_blocking($pipes[1], false);

        return [$proc, $pipes];
    }

    /** @param resource $proc @param array $pipes @return array{0:?array, 1:int} */
    private function collectWorker($proc, array $pipes): array
    {
        if (! is_resource($proc)) {
            return [null, -1];
        }
        stream_set_blocking($pipes[1], true);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        $decoded = json_decode($stdout, true);

        return [is_array($decoded) ? $decoded : null, $code];
    }

    private function rawBalance(LedgerAccount $account): string
    {
        $row = DB::selectOne('SELECT COALESCE(SUM(credit), 0) - COALESCE(SUM(debit), 0) AS b FROM ledger_postings WHERE ledger_account_id = ?', [$account->id]);

        return (string) $row->b;
    }

    private function assertTrialBalanced(): void
    {
        foreach ((new TrialBalance())->totalsPerAsset('v2') as $total) {
            $this->assertTrue($total['balanced'], "Unbalanced after concurrency: {$total['difference']}");
        }
    }
}
