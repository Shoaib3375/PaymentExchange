<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger\Concurrency;

use App\Models\Currency;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WithdrawRequest;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Owner decision 3: genuinely parallel BULK approve of withdrawals (separate OS processes, separate
 * DB connections). Commits real data, cleans it up in tearDown. Excluded from the default suite;
 * run by path:
 *
 *   docker exec payment-exchange-app php artisan test tests/Feature/Ledger/Concurrency/BulkWithdrawalApprovalConcurrencyTest.php
 *
 */
#[Group('ledger-concurrency')]
#[Group('bulk-approval')]
class BulkWithdrawalApprovalConcurrencyTest extends TestCase
{
    private string $tag;

    private User $user;

    private User $admin;

    private Currency $currency;

    private Wallet $wallet;

    /** @var list<int> */
    private array $withdrawalIds = [];

    private $startedAt;

    /** This class commits data so worker processes can see it. */
    public function beginDatabaseTransaction(): void {}

    protected function setUp(): void
    {
        parent::setUp();
        $this->startedAt = now();
        $this->tag = bin2hex(random_bytes(4));

        $this->admin = $this->makeAdmin(['email' => "bconc-admin-{$this->tag}@example.test"]);
        $this->user = User::factory()->create([
            'email' => "bconc-user-{$this->tag}@example.test",
            'status' => 'active', 'kyc_status' => 'approved', 'country' => 'US',
        ]);
        $this->currency = Currency::factory()->create([
            'code' => 'B'.strtoupper($this->tag), 'type' => 'stablecoin', 'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        DB::statement('SET session_replication_role = replica');
        $refs = WithdrawRequest::whereIn('id', $this->withdrawalIds)->pluck('reference')->all();
        $walletIds = Wallet::where('user_id', $this->user->id ?? 0)->pluck('id')->all();
        DB::table('wallet_transactions')->whereIn('wallet_id', $walletIds)->delete();
        foreach ($refs as $ref) {
            DB::table('outbox_events')->whereRaw('payload::text like ?', ['%'.$ref.'%'])->delete();
        }
        DB::table('activity_log')->where('subject_type', WithdrawRequest::class)
            ->whereIn('subject_id', $this->withdrawalIds)->delete();
        DB::table('wallets')->whereIn('id', $walletIds)->delete();
        DB::table('withdraw_requests')->whereIn('id', $this->withdrawalIds)->delete();
        foreach ([$this->user->id ?? null, $this->admin->id ?? null] as $uid) {
            if ($uid) {
                DB::table('activity_log')->where('subject_type', User::class)->where('subject_id', $uid)->delete();
                DB::table('activity_log')->where('causer_type', User::class)->where('causer_id', $uid)->delete();
                DB::table('model_has_roles')->where('model_id', $uid)->delete();
                DB::table('model_has_permissions')->where('model_id', $uid)->delete();
                DB::table('users')->where('id', $uid)->delete();
            }
        }
        // WalletLedgerService auto-provisions ledger accounts (and may post journals) for the test
        // currency. Replica mode skips the FK cascade, so remove them explicitly.
        $accountIds = DB::table('ledger_accounts')->where('currency_id', $this->currency->id ?? 0)->pluck('id')->all();
        $journalIds = DB::table('ledger_postings')->whereIn('ledger_account_id', $accountIds)->pluck('journal_entry_id')->all();
        DB::table('ledger_postings')->whereIn('journal_entry_id', $journalIds)->delete();
        DB::table('journal_entries')->whereIn('id', $journalIds)->delete();
        DB::table('ledger_accounts')->whereIn('id', $accountIds)->delete();
        DB::table('currencies')->where('id', $this->currency->id ?? 0)->delete();
        DB::statement('SET session_replication_role = origin');

        parent::tearDown();
    }

    private function fund(string $balance): void
    {
        $this->wallet = Wallet::create([
            'user_id' => $this->user->id, 'currency_id' => $this->currency->id,
            'balance' => $balance, 'status' => 'active',
        ]);
    }

    private function withdrawal(string $amount): WithdrawRequest
    {
        $w = WithdrawRequest::create([
            'reference' => 'WD-BCONC-'.$this->tag.'-'.count($this->withdrawalIds),
            'user_id' => $this->user->id, 'currency_id' => $this->currency->id,
            'amount' => $amount, 'fee_amount' => '0', 'net_amount' => $amount,
            'withdrawal_address' => 'TConcAddr'.$this->tag.count($this->withdrawalIds),
            'status' => 'pending',
        ]);
        $this->withdrawalIds[] = $w->id;

        return $w;
    }

    /**
     * Start all jobs, then collect. Every worker spins until the same start_at instant.
     *
     * @param  list<array{action:string,withdrawal_id:int}>  $jobs
     * @return list<array<string,mixed>>
     */
    private function race(array $jobs): array
    {
        $startAt = microtime(true) + 4.0;
        $script = base_path('tests/Support/withdrawal_governance_worker.php');
        $running = [];
        foreach ($jobs as $job) {
            $job += ['admin_id' => $this->admin->id, 'start_at' => $startAt];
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

    private function balance(): string
    {
        return (string) DB::table('wallets')->where('id', $this->wallet->id)->value('balance');
    }

    private function debits(): int
    {
        return DB::table('wallet_transactions')->where('wallet_id', $this->wallet->id)->where('type', 'withdrawal')->count();
    }

    private function outbox(WithdrawRequest $w, string $type): int
    {
        return DB::table('outbox_events')->where('event_type', $type)->whereRaw('payload::text like ?', ['%'.$w->reference.'%'])->count();
    }

    private function audits(WithdrawRequest $w): int
    {
        return DB::table('activity_log')->where('subject_type', WithdrawRequest::class)->where('subject_id', $w->id)->count();
    }

    /** @return list<int> */
    private function bulkWithdrawals(string ...$amounts): array
    {
        return array_map(fn (string $a) => $this->withdrawal($a)->id, $amounts);
    }

    public function test_two_bulk_requests_for_same_withdrawals_debit_each_exactly_once(): void
    {
        $this->fund('10000.00000000');
        $ids = $this->bulkWithdrawals('100.00000000', '200.00000000', '300.00000000');
        $results = $this->race([
            ['action' => 'bulk_approve', 'withdrawal_ids' => $ids],
            ['action' => 'bulk_approve', 'withdrawal_ids' => array_reverse($ids)],
        ]);
        $this->assertSame([200, 200], array_column($results, 'status'), json_encode($results));
        $approved = array_sum(array_map(fn ($r) => $r['body']['counts']['approved'], $results));
        $already = array_sum(array_map(fn ($r) => $r['body']['counts']['already_approved'], $results));
        $this->assertSame(3, $approved, json_encode($results));
        $this->assertSame(3, $already, json_encode($results));
        $this->assertSame(0, bccomp($this->balance(), '9400', 8), 'balance '.$this->balance());
        $this->assertSame(3, $this->debits());
        foreach ($ids as $id) {
            $w = WithdrawRequest::find($id);
            $this->assertSame('approved', $w->status);
            $this->assertSame(1, $this->outbox($w, 'withdrawal.approved'));
            $this->assertSame(1, $this->audits($w) - 1, 'one status-transition audit row besides creation');
        }
    }

    public function test_bulk_and_single_approve_of_same_withdrawal_debit_exactly_once(): void
    {
        $this->fund('5000.00000000');
        $w = $this->withdrawal('400.00000000');
        $results = $this->race([
            ['action' => 'bulk_approve', 'withdrawal_ids' => [$w->id]],
            ['action' => 'approve', 'withdrawal_id' => $w->id],
        ]);
        $this->assertSame([200, 200], array_column($results, 'status'), json_encode($results));
        $this->assertSame(0, bccomp($this->balance(), '4600', 8), 'balance '.$this->balance());
        $this->assertSame(1, $this->debits());
        $this->assertSame(1, $this->outbox($w, 'withdrawal.approved'));
        $this->assertSame('approved', $w->fresh()->status);
    }

    public function test_overlapping_bulk_requests_exceeding_balance_never_go_negative(): void
    {
        $this->fund('1500.00000000');
        $ids = $this->bulkWithdrawals('1000.00000000', '1000.00000000', '1000.00000000');
        $results = $this->race([
            ['action' => 'bulk_approve', 'withdrawal_ids' => $ids],
            ['action' => 'bulk_approve', 'withdrawal_ids' => array_reverse($ids)],
        ]);
        foreach ($results as $r) {
            $this->assertContains($r['status'], [200, 422], json_encode($r));
        }
        $this->assertSame(0, bccomp($this->balance(), '500', 8), 'balance '.$this->balance());
        $this->assertSame(1, $this->debits());
        $this->assertSame(1, DB::table('withdraw_requests')->whereIn('id', $ids)->where('status', 'approved')->count());
        $this->assertSame(2, DB::table('withdraw_requests')->whereIn('id', $ids)->where('status', 'pending')->count());
        $this->assertGreaterThanOrEqual(0, bccomp($this->balance(), '0', 8));
    }
}
