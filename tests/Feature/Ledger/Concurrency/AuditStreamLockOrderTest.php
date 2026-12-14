<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger\Concurrency;

use App\Models\Currency;
use App\Models\User;
use App\Models\Wallet;
use App\Services\WalletLedgerService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Phase 2B-3 review R1: with audit ON, the wallet audit stream must not add a lock-order cycle to
 * multi-wallet transactions. REAL parallel processes (tests/Support/audit_lock_order_worker.php), separate
 * DB connections, committed data removed in tearDown. Run by path:
 *
 *   docker exec payment-exchange-app php artisan test tests/Feature/Ledger/Concurrency/AuditStreamLockOrderTest.php
 *
 * With one month-wide stream (wallet:YYYY-MM) the first test deadlocks: the multi-wallet transaction holds the
 * stream lock and waits for wallet B's row, the adjust holds wallet B's row and waits for the stream lock.
 * The second test then waits for the other transaction's commit. With one stream per wallet both pass.
 * Audit is on only in the worker processes; this process writes its fixtures with audit off.
 */
#[Group('ledger-concurrency')]
#[Group('phase2b3-audit')]
class AuditStreamLockOrderTest extends TestCase
{
    /** This class commits data so worker processes can see it. */
    public function beginDatabaseTransaction(): void {}

    private const WORKER_CONFIG = [
        'fintech.audit.enabled' => true,
        'fintech.wallet.holds_enabled' => false,
        'fintech.wallet.withdrawal_holds.enabled' => false,
        'fintech.governance.enforce' => false,
        'fintech.ledger.enabled' => false,
    ];

    private string $tag;

    /** T1 writes it once it holds its first wallet; T2 waits for it (ordering by signal, not by timing). */
    private string $signalFile;

    private User $admin;

    private User $user;

    /** @var list<Currency> */
    private array $currencies = [];

    /** @var list<Wallet> */
    private array $wallets = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['fintech.audit.enabled' => false]);
        $this->tag = bin2hex(random_bytes(4));
        $this->signalFile = sys_get_temp_dir().'/r1-lock-order-'.$this->tag.'-'.bin2hex(random_bytes(4));
        $this->admin = $this->makeAdmin(['email' => "r1-admin-{$this->tag}@example.test"]);
        $this->user = User::factory()->create(['email' => "r1-user-{$this->tag}@example.test", 'status' => 'active']);
        foreach (['A', 'B', 'C'] as $i => $suffix) {
            $currency = Currency::factory()->create(['code' => 'R'.$suffix.strtoupper($this->tag), 'type' => 'stablecoin', 'status' => 'active']);
            $this->currencies[] = $currency;
            $this->wallets[] = Wallet::create(['user_id' => $this->user->id, 'currency_id' => $currency->id, 'balance' => '100.00000000', 'status' => 'active']);
        }
    }

    protected function tearDown(): void
    {
        @unlink($this->signalFile);
        DB::statement('SET session_replication_role = replica');
        $walletIds = array_map(fn (Wallet $w) => (int) $w->id, $this->wallets);
        $currencyIds = array_map(fn (Currency $c) => (int) $c->id, $this->currencies);
        DB::table('financial_audit_entries')->where('entity_type', 'wallet')
            ->whereIn('entity_id', array_map('strval', $walletIds) ?: ['-1'])->delete();
        DB::table('wallet_transactions')->whereIn('wallet_id', $walletIds)->delete();
        $accountIds = DB::table('ledger_accounts')->whereIn('currency_id', $currencyIds)->pluck('id')->all();
        $journalIds = DB::table('ledger_postings')->whereIn('ledger_account_id', $accountIds)->pluck('journal_entry_id')->all();
        DB::table('ledger_postings')->whereIn('journal_entry_id', $journalIds)->delete();
        DB::table('journal_entries')->whereIn('id', $journalIds)->delete();
        DB::table('ledger_accounts')->whereIn('id', $accountIds)->delete();
        DB::table('wallets')->whereIn('id', $walletIds)->delete();
        DB::table('currencies')->whereIn('id', $currencyIds)->delete();
        foreach ([$this->user->id ?? null, $this->admin->id ?? null] as $uid) {
            if ($uid) {
                DB::table('activity_log')->where('causer_type', User::class)->where('causer_id', $uid)->delete();
                DB::table('activity_log')->where('subject_type', User::class)->where('subject_id', $uid)->delete();
                DB::table('model_has_roles')->where('model_id', $uid)->delete();
                DB::table('model_has_permissions')->where('model_id', $uid)->delete();
                DB::table('users')->where('id', $uid)->delete();
            }
        }
        DB::table('activity_log')->where('subject_type', Wallet::class)->whereIn('subject_id', $walletIds)->delete();
        DB::statement('SET session_replication_role = origin');

        parent::tearDown();
    }

    /**
     * @param  list<array<string,mixed>>  $jobs
     * @return list<array<string,mixed>>
     */
    private function race(array $jobs): array
    {
        $startAt = microtime(true) + 5.0;
        $script = base_path('tests/Support/audit_lock_order_worker.php');
        $running = [];
        foreach ($jobs as $job) {
            $job += ['admin_id' => $this->admin->id, 'start_at' => $startAt, 'config' => self::WORKER_CONFIG];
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

    private function balance(int $i): string
    {
        return (string) DB::table('wallets')->where('id', $this->wallets[$i]->id)->value('balance');
    }

    /** @return list<string> */
    private function streamsOf(int $i): array
    {
        return DB::table('financial_audit_entries')->where('entity_type', 'wallet')
            ->where('entity_id', (string) $this->wallets[$i]->id)->distinct()->orderBy('stream_id')->pluck('stream_id')->all();
    }

    private function assertChainIntact(string $stream): void
    {
        $this->assertSame(0, Artisan::call('fintech:audit-verify', ['--stream' => $stream]), Artisan::output());
    }

    public function test_multi_wallet_transaction_and_an_adjust_of_its_second_wallet_do_not_deadlock_with_audit_on(): void
    {
        [$a, $b] = [$this->wallets[0], $this->wallets[1]];

        // T1 locks A and audits it, signals, sleeps 8 s, then locks B. T2 starts 0.5 s after the signal: locks B, audits it, commits.
        $results = $this->race([
            ['action' => 'two_wallet_credit', 'first_wallet_id' => $a->id, 'second_wallet_id' => $b->id, 'amount' => '10', 'pause_ms' => 8000, 'signal_file' => $this->signalFile],
            ['action' => 'adjust', 'wallet_id' => $b->id, 'amount' => '-5', 'wait_for' => $this->signalFile, 'delay_ms' => 500],
        ]);
        $this->assertLessThan($results[1]['started_at'], $results[0]['first_done_at'] ?? PHP_FLOAT_MAX, 'precondition, T1 holds A before T2 starts: '.json_encode($results));

        $this->assertSame(200, $results[0]['status'], 'multi-wallet transaction: '.json_encode($results));
        $this->assertSame(200, $results[1]['status'], 'adjust: '.json_encode($results));
        $this->assertSame('110.00000000', $this->balance(0));
        $this->assertSame('105.00000000', $this->balance(1));

        $this->assertSame([WalletLedgerService::auditStreamId((int) $a->id)], $this->streamsOf(0));
        $this->assertSame([WalletLedgerService::auditStreamId((int) $b->id)], $this->streamsOf(1));
        $this->assertSame(1, DB::table('financial_audit_entries')->where('entity_id', (string) $a->id)->where('action', 'wallet.credited')->count());
        foreach (['wallet.credited', 'wallet.debited', 'wallet.adjusted'] as $action) {
            $this->assertSame(1, DB::table('financial_audit_entries')->where('entity_type', 'wallet')->where('entity_id', (string) $b->id)->where('action', $action)->count(), $action);
        }
        $this->assertChainIntact(WalletLedgerService::auditStreamId((int) $a->id));
        $this->assertChainIntact(WalletLedgerService::auditStreamId((int) $b->id));
    }

    public function test_audit_on_movements_on_unrelated_wallets_do_not_wait_for_each_other(): void
    {
        [$a, $b, $c] = $this->wallets;

        // T1 holds A (and its audit stream) for 8 s after its signal. A credit of unrelated wallet C 0.5 s after the signal must not wait for T1's commit.
        $results = $this->race([
            ['action' => 'two_wallet_credit', 'first_wallet_id' => $a->id, 'second_wallet_id' => $b->id, 'amount' => '10', 'pause_ms' => 8000, 'signal_file' => $this->signalFile],
            ['action' => 'credit', 'wallet_id' => $c->id, 'amount' => '1', 'wait_for' => $this->signalFile, 'delay_ms' => 500],
        ]);

        $this->assertSame(200, $results[0]['status'], json_encode($results));
        $this->assertSame(200, $results[1]['status'], json_encode($results));
        $this->assertLessThan($results[1]['started_at'], $results[0]['first_done_at'] ?? PHP_FLOAT_MAX, 'precondition, T1 holds A before the credit starts: '.json_encode($results));
        // Ordering, not a fixed duration: the credit committed while T1 still held A and its stream lock.
        $this->assertLessThan($results[0]['finished_at'], $results[1]['finished_at'], 'the unrelated credit waited for the other transaction: '.json_encode($results));
        $this->assertSame('101.00000000', $this->balance(2));
        $this->assertSame([WalletLedgerService::auditStreamId((int) $c->id)], $this->streamsOf(2));
        $this->assertChainIntact(WalletLedgerService::auditStreamId((int) $c->id));
    }
}
