<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger\Concurrency;

use App\Models\Currency;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletHold;
use App\Models\WithdrawRequest;
use App\Services\Fintech\WalletBalanceReader;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Harness for the Phase 2 parallel-process tests. Real OS processes with their own DB connections
 * drive the real HTTP kernel through tests/Support/withdrawal_governance_worker.php. Data is
 * committed (the test class overrides beginDatabaseTransaction) and removed in tearDown.
 */
trait WithdrawalHoldsConcurrencyHarness
{
    private string $tag;

    private User $user;

    private User $admin;

    private Currency $currency;

    private Wallet $wallet;

    /** @var list<int> */
    private array $withdrawalIds = [];

    private $startedAt;

    private int $addrSeq = 0;

    /** This class commits data so worker processes can see it. */
    public function beginDatabaseTransaction(): void {}

    private const FLAGS_ON = [
        'fintech.wallet.holds_enabled' => true,
        'fintech.wallet.withdrawal_holds.enabled' => true,
        'fintech.ledger.enabled' => false,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->startedAt = now();
        $this->tag = bin2hex(random_bytes(4));
        config(self::FLAGS_ON);

        $this->admin = $this->makeAdmin(['email' => "whc-admin-{$this->tag}@example.test"]);
        $this->user = User::factory()->create([
            'email' => "whc-user-{$this->tag}@example.test",
            'status' => 'active', 'kyc_status' => 'approved', 'country' => 'US',
        ]);
        $this->currency = Currency::factory()->create([
            'code' => 'W'.strtoupper($this->tag), 'type' => 'stablecoin', 'status' => 'active',
            'available_for_sell' => true, 'min_sell' => '1.00000000', 'max_sell' => '100000.00000000',
            'sell_fixed_charge' => '0.00000000', 'sell_percent_charge' => 0.0,
        ]);
    }

    protected function tearDown(): void
    {
        DB::statement('SET session_replication_role = replica');
        $refs = WithdrawRequest::where('user_id', $this->user->id ?? 0)->pluck('reference')->all();
        $ids = WithdrawRequest::where('user_id', $this->user->id ?? 0)->pluck('id')->all();
        $walletIds = Wallet::where('user_id', $this->user->id ?? 0)->pluck('id')->all();
        $holdIds = \App\Services\Fintech\HoldStore::wallet()->whereIn('wallet_id', $walletIds)->pluck('id')->all();
        foreach ($holdIds as $hid) {
            DB::table('outbox_events')->whereRaw("payload->'entity'->>'id' = ?", [(string) $hid])->whereIn('event_type', ['hold.reserved', 'hold.settled', 'hold.released', 'hold.expired'])->delete();
        }
        \Tests\Support\HoldFixtureBypass::run(fn () => \App\Services\Fintech\HoldStore::wallet()->whereIn('wallet_id', $walletIds)->delete());
        DB::table('wallet_transactions')->whereIn('wallet_id', $walletIds)->delete();
        foreach ($refs as $ref) {
            DB::table('outbox_events')->whereRaw('payload::text like ?', ['%'.$ref.'%'])->delete();
        }
        DB::table('activity_log')->where('subject_type', WithdrawRequest::class)->whereIn('subject_id', array_merge($ids, $this->withdrawalIds))->delete();
        DB::table('wallets')->whereIn('id', $walletIds)->delete();
        DB::table('withdraw_requests')->whereIn('id', array_merge($ids, $this->withdrawalIds))->delete();
        foreach ([$this->user->id ?? null, $this->admin->id ?? null] as $uid) {
            if ($uid) {
                DB::table('activity_log')->where('subject_type', User::class)->where('subject_id', $uid)->delete();
                DB::table('activity_log')->where('causer_type', User::class)->where('causer_id', $uid)->delete();
                DB::table('model_has_roles')->where('model_id', $uid)->delete();
                DB::table('model_has_permissions')->where('model_id', $uid)->delete();
                DB::table('users')->where('id', $uid)->delete();
            }
        }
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

    /** Sequential in-process submit (flags on). */
    private function submitHoldBacked(string $amount): WithdrawRequest
    {
        $this->actingAs($this->user, 'sanctum');
        $res = $this->postJson('/api/v1/withdrawal/withdraw', [
            'currency_id' => $this->currency->id, 'amount' => $amount,
            'withdrawal_address' => 'TWhcAddr'.$this->tag.(++$this->addrSeq),
        ]);
        $res->assertStatus(201);
        $w = WithdrawRequest::where('reference', $res->json('withdraw_request.reference'))->firstOrFail();
        $this->withdrawalIds[] = $w->id;

        return $w;
    }

    /** @return array<string,mixed> */
    private function submitJob(string $amount): array
    {
        return [
            'action' => 'submit', 'user_id' => $this->user->id, 'currency_id' => $this->currency->id,
            'amount' => $amount, 'address' => 'TWhcPar'.$this->tag.(++$this->addrSeq),
        ];
    }

    /**
     * Start every job, then collect. All workers spin until the same start_at instant.
     *
     * @param  list<array<string,mixed>>  $jobs
     * @return list<array<string,mixed>> decoded worker output; a killed worker yields ['status'=>0,'killed'=>true,'exit'=>code]
     */
    private function race(array $jobs): array
    {
        $startAt = microtime(true) + 5.0;
        $script = base_path('tests/Support/withdrawal_governance_worker.php');
        $running = [];
        foreach ($jobs as $job) {
            $job += ['admin_id' => $this->admin->id, 'start_at' => $startAt, 'config' => self::FLAGS_ON];
            $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $cmd = 'php '.escapeshellarg($script).' '.escapeshellarg(base_path('vendor/autoload.php')).' '.escapeshellarg(json_encode($job));
            $running[] = [proc_open($cmd, $spec, $pipes), $pipes, $job];
        }
        $out = [];
        foreach ($running as [$proc, $pipes, $job]) {
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($proc);
            $decoded = json_decode($stdout, true);
            if (! is_array($decoded)) {
                $this->assertArrayHasKey('fault_point', $job, "worker produced no JSON. stdout={$stdout} stderr={$stderr}");
                $decoded = ['status' => 0, 'killed' => true, 'exit' => $exit];
            }
            $decoded['stderr'] = $stderr;
            $out[] = $decoded;
        }

        return $out;
    }

    /** Register withdrawals created by worker submits so tearDown and the checks see them. */
    private function adoptWithdrawals(): void
    {
        $this->withdrawalIds = WithdrawRequest::where('user_id', $this->user->id)->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    private function walletBalance(): string
    {
        return (string) DB::table('wallets')->where('id', $this->wallet->id)->value('balance');
    }

    /** @return array{total:string,reserved:string,available:string,negative:bool} */
    private function reader(): array
    {
        return app(WalletBalanceReader::class)->getBalance((int) $this->wallet->id, (int) $this->currency->id);
    }

    private function holdFor(int $withdrawalId): ?object
    {
        return \App\Services\Fintech\HoldStore::wallet()->where('reference_type', 'withdraw_request')->where('reference_key', (string) $withdrawalId)->first();
    }

    private function debits(): int
    {
        return DB::table('wallet_transactions')->where('wallet_id', $this->wallet->id)->where('type', 'withdrawal')->count();
    }

    private function holdEvents(string $type, int $holdId): int
    {
        return DB::table('outbox_events')->where('event_type', $type)->whereRaw("payload->'entity'->>'id' = ?", [(string) $holdId])->count();
    }

    /** No orphan withdrawal without hold, no hold without withdrawal, no negative available, integrity clean. */
    private function assertConsistent(string $why): void
    {
        $this->adoptWithdrawals();
        $b = $this->reader();
        $this->assertGreaterThanOrEqual(0, bccomp($b['available'], '0', 8), "{$why}: available negative ({$b['available']})");
        $this->assertGreaterThanOrEqual(0, bccomp($this->walletBalance(), '0', 8), "{$why}: balance negative");

        foreach ($this->withdrawalIds as $id) {
            $w = WithdrawRequest::find($id);
            $holds = \App\Services\Fintech\HoldStore::wallet()->where('reference_type', 'withdraw_request')->where('reference_key', (string) $id)->get();
            $this->assertNotNull($w->funds_reserved_at, "{$why}: withdrawal {$id} has no marker");
            $this->assertCount(1, $holds, "{$why}: withdrawal {$id} must have exactly one hold");
            $state = $holds[0]->state;
            match ($w->status) {
                'pending' => $this->assertSame('RESERVED', $state, "{$why}: pending withdrawal {$id} needs an active hold"),
                'rejected' => $this->assertContains($state, ['RELEASED', 'SETTLED'], "{$why}: rejected withdrawal {$id} hold {$state}"),
                'approved', 'processing', 'completed' => $this->assertSame('SETTLED', $state, "{$why}: approved withdrawal {$id} hold {$state}"),
                default => $this->fail("unexpected status {$w->status}"),
            };
        }
        $withdrawalIdStrings = array_map('strval', $this->withdrawalIds);
        $orphanHolds = \App\Services\Fintech\HoldStore::wallet()->where('wallet_id', $this->wallet->id)->whereNotIn('reference_key', $withdrawalIdStrings ?: ['-1'])->count();
        $this->assertSame(0, $orphanHolds, "{$why}: hold without withdrawal");

        // Independent reserved sum.
        $independent = '0';
        foreach (\App\Services\Fintech\HoldStore::wallet()->where('wallet_id', $this->wallet->id)->whereIn('state', WalletHold::ACTIVE_STATES)->get() as $h) {
            $independent = bcadd($independent, bcsub((string) $h->amount, (string) $h->settled_amount, 18), 18);
        }
        $this->assertSame(0, bccomp($independent, $b['reserved'], 8), "{$why}: INV-HOLD-2");

        $this->assertSame(0, Artisan::call('fintech:wallet-integrity-check'), "{$why}: integrity check: ".Artisan::output());
        Artisan::call('fintech:detect-orphan-holds');
        $this->assertStringContainsString('Found 0 suspect holds', Artisan::output(), "{$why}: orphan scan");
    }

    /** A killed worker's transaction must be aborted by PostgreSQL, leaving no idle-in-transaction backend. */
    private function assertNoIdleInTransaction(): void
    {
        $count = -1;
        for ($i = 0; $i < 20; $i++) {
            $count = (int) DB::selectOne(
                "select count(*) as n from pg_stat_activity where datname = current_database() and state like 'idle in transaction%' and pid <> pg_backend_pid()"
            )->n;
            if ($count === 0) {
                break;
            }
            usleep(500_000);
        }
        $this->assertSame(0, $count, 'a leftover idle-in-transaction backend means a killed worker kept its transaction open');
    }
}
