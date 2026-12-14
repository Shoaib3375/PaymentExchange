<?php

/**
 * Phase 2B-1 step 4: throwaway demo for the migration refusal path on the NEW storage (balance_holds).
 * Run ONLY against paymentexchange_test (APP_ENV=testing, DB_DATABASE=paymentexchange_test):
 *   php .agents/tasks/fintech-m00/phase2b1-runs/migration-demo.php counts|fingerprint|create|cleanup|purge
 *
 * Flags are switched on only inside this process through config(); no .env is read or written for them.
 * create/cleanup go through the application (HTTP kernel -> controllers -> coordinator -> HoldService).
 * purge is TEST-DB ONLY: it removes the demo's drained (RELEASED) hold row with session_replication_role=replica,
 * the same test-only bypass StagingRollbackDrillTest uses. It is not an operational procedure.
 */

use App\Models\Currency;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletHold;
use App\Models\WithdrawRequest;
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;

require __DIR__.'/../../../../vendor/autoload.php';
$app = require __DIR__.'/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (DB::connection()->getDatabaseName() !== 'paymentexchange_test' || ! app()->environment('testing')) {
    fwrite(STDERR, 'REFUSING: this demo runs only on paymentexchange_test with APP_ENV=testing (got '.DB::connection()->getDatabaseName().' / '.app()->environment().")\n");
    exit(3);
}

config([
    'fintech.wallet.holds_enabled' => true,
    'fintech.wallet.withdrawal_holds.enabled' => true,
    'fintech.ledger.enabled' => false,
]);

$step = $argv[1] ?? '';
$stateFile = __DIR__.'/migration-demo-state.json';

function call(string $method, string $uri, array $body, User $as): array
{
    Sanctum::actingAs($as, ['*']);
    $request = Request::create($uri, $method, $body, [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($body));
    $response = app()->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);

    return ['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)];
}

if ($step === 'counts') {
    $out = ['db' => DB::connection()->getDatabaseName(), 'env' => app()->environment()];
    foreach (['users', 'currencies', 'wallets', 'wallet_holds', 'balance_holds', 'withdraw_requests', 'approval_requests', 'reconciliation_cases', 'outbox_events', 'wallet_transactions'] as $t) {
        $out[$t] = Schema::hasTable($t) ? DB::table($t)->count() : 'missing';
    }
    if (Schema::hasColumn('balance_holds', 'hold_kind')) {
        $out['balance_holds_wallet_kind'] = DB::table('balance_holds')->where('hold_kind', 'wallet')->count();
        $out['balance_holds_wallet_active'] = DB::table('balance_holds')->where('hold_kind', 'wallet')->whereIn('state', ['PENDING', 'RESERVED', 'PARTIALLY_SETTLED', 'DISPUTED'])->count();
    }
    $out['funds_reserved_at_column'] = Schema::hasColumn('withdraw_requests', 'funds_reserved_at');
    echo json_encode($out)."\n";
    exit(0);
}

if ($step === 'fingerprint') {
    $cols = DB::select("SELECT column_name, data_type, numeric_precision, numeric_scale, is_nullable FROM information_schema.columns WHERE table_name = 'balance_holds' ORDER BY column_name");
    $cons = DB::select("SELECT conname FROM pg_constraint WHERE conrelid IN ('balance_holds'::regclass, 'approval_requests'::regclass, 'reconciliation_cases'::regclass) ORDER BY conname");
    $idx = DB::select("SELECT indexname FROM pg_indexes WHERE tablename IN ('balance_holds','reconciliation_cases') ORDER BY indexname");
    $trg = DB::select("SELECT tgname FROM pg_trigger WHERE tgrelid = 'balance_holds'::regclass AND NOT tgisinternal ORDER BY tgname");
    $opCheck = DB::scalar("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = 'approval_requests_operation_type_check'");
    $caseCheck = DB::scalar("SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = 'reconciliation_cases_case_type_check'");
    $mig = DB::table('migrations')->where('migration', '>=', '2027_06_01')->orderBy('id')->pluck('migration')->all();
    $payload = ['balance_holds_columns' => $cols, 'constraints' => $cons, 'indexes' => $idx, 'triggers' => $trg];
    echo 'balance_holds columns='.count($cols).' constraints(3 tables)='.count($cons).' indexes='.count($idx).' triggers='.count($trg)."\n";
    echo 'operation_type allows HOLD_REPAIR='.(str_contains((string) $opCheck, 'HOLD_REPAIR') ? 'yes' : 'no').' MANUAL_HOLD_RELEASE='.(str_contains((string) $opCheck, 'MANUAL_HOLD_RELEASE') ? 'yes' : 'no')."\n";
    echo 'case_type allows hold_repair_ambiguous='.(str_contains((string) $caseCheck, 'hold_repair_ambiguous') ? 'yes' : 'no')."\n";
    echo 'withdraw_requests.funds_reserved_at='.(Schema::hasColumn('withdraw_requests', 'funds_reserved_at') ? 'yes' : 'no')."\n";
    echo 'migrations >= 2027_06_01: '.implode(', ', $mig)."\n";
    echo 'schema fingerprint sha256='.hash('sha256', json_encode($payload).$opCheck.$caseCheck)."\n";
    exit(0);
}

if ($step === 'create') {
    $tag = 'D2B'.strtoupper(Str::random(4));
    $currency = Currency::factory()->create([
        'code' => $tag, 'type' => 'stablecoin', 'status' => 'active', 'available_for_sell' => true,
        'min_sell' => '1.00000000', 'max_sell' => '100000.00000000',
        'sell_fixed_charge' => '0.00000000', 'sell_percent_charge' => 0.0,
    ]);
    $user = User::factory()->create(['status' => 'active', 'kyc_status' => 'approved', 'country' => 'US', 'name' => 'phase2b1 migration demo user']);
    $wallet = Wallet::create(['user_id' => $user->id, 'currency_id' => $currency->id, 'balance' => '100.00000000', 'status' => 'active']);
    $admin = User::factory()->create(['status' => 'active', 'is_admin' => true, 'name' => 'phase2b1 migration demo admin']);

    $res = call('POST', '/api/v1/withdrawal/withdraw', [
        'currency_id' => $currency->id, 'amount' => '10.00000000', 'withdrawal_address' => 'TDemoPhase2b1'.Str::random(10),
    ], $user);
    echo 'submit http='.$res['status'].' hold_reserved='.json_encode($res['body']['hold_reserved'] ?? null)."\n";
    $w = WithdrawRequest::where('reference', $res['body']['withdraw_request']['reference'] ?? '')->firstOrFail();
    $hold = WalletHold::query()->reference('withdraw_request', (string) $w->id)->firstOrFail();
    file_put_contents($stateFile, json_encode(['withdrawal_id' => $w->id, 'hold_id' => $hold->id, 'user_id' => $user->id, 'admin_id' => $admin->id, 'wallet_id' => $wallet->id, 'currency_id' => $currency->id]));
    $row = DB::table('balance_holds')->where('id', $hold->id)->first(['hold_kind', 'state', 'status', 'attempt', 'amount', 'ledger_account_id']);
    echo "demo withdrawal id={$w->id} status={$w->status} funds_reserved_at=".($w->funds_reserved_at ? 'set' : 'null')." hold id={$hold->id} table=balance_holds hold_kind={$row->hold_kind} state={$row->state} legacy_status={$row->status} attempt={$row->attempt} amount={$row->amount} ledger_account_id=".json_encode($row->ledger_account_id)."\n";
    exit(0);
}

/** Every demo withdrawal (all runs), identified by the demo user name. */
function demoWithdrawals(): Illuminate\Support\Collection
{
    $users = User::where('name', 'phase2b1 migration demo user')->pluck('id');

    return WithdrawRequest::whereIn('user_id', $users)->orderBy('id')->get();
}

if ($step === 'cleanup') {
    $admin = User::where('name', 'phase2b1 migration demo admin')->orderBy('id')->firstOrFail();
    foreach (demoWithdrawals() as $w) {
        if ($w->status === 'pending') {
            $res = call('POST', '/api/v1/admin/withdraw-requests/'.$w->id.'/reject', ['admin_notes' => 'phase2b1 migration demo cleanup'], $admin);
            echo "withdrawal {$w->id}: reject http=".$res['status']."\n";
        }
        $w->refresh();
        $hold = WalletHold::query()->reference('withdraw_request', (string) $w->id)->orderByDesc('attempt')->first();
        $wallet = Wallet::where('user_id', $w->user_id)->first();
        echo "withdrawal {$w->id} status={$w->status} hold id={$hold?->id} state={$hold?->state} wallet balance={$wallet?->balance}\n";
    }
    exit(0);
}

if ($step === 'purge') {
    foreach (demoWithdrawals() as $w) {
        $hold = DB::table('balance_holds')->where('hold_kind', 'wallet')->where('reference_type', 'withdraw_request')->where('reference_key', (string) $w->id)->first(['id', 'state']);
        if ($hold === null) {
            continue;
        }
        if (! in_array($hold->state, ['RELEASED', 'SETTLED', 'EXPIRED'], true)) {
            fwrite(STDERR, "REFUSING: demo hold {$hold->id} is not terminal (state={$hold->state}); drain it first.\n");
            exit(4);
        }
        try {
            DB::table('balance_holds')->where('id', $hold->id)->delete();
            echo "UNEXPECTED: trigger allowed a normal delete of hold {$hold->id}\n";
        } catch (Throwable $e) {
            echo "hold {$hold->id}: normal delete refused by trigger: ".strtok($e->getMessage(), "\n")."\n";
        }
        DB::transaction(function () use ($hold) {
            DB::statement('SET LOCAL session_replication_role = replica');
            DB::table('balance_holds')->where('id', $hold->id)->delete();
        });
        echo "test-only bypass: demo hold {$hold->id} deleted (session_replication_role=replica, test DB)\n";
    }
    exit(0);
}

if ($step === 'seed-wallet-holds') {
    // Historical (terminal) rows in the deprecated table, to exercise fintech:holds-migrate-storage with real counts.
    $w = demoWithdrawals()->first();
    $wallet = Wallet::where('user_id', $w->user_id)->firstOrFail();
    $rows = [
        ['SETTLED', '10.000000000000000000', '10.000000000000000000'],
        ['RELEASED', '25.500000000000000000', '0'],
        ['EXPIRED', '7.123456789012345678', '0'],
        ['RELEASED', '1.000000000000000001', '0'],
    ];
    foreach ($rows as $i => [$state, $amount, $settled]) {
        DB::table('wallet_holds')->insert([
            'wallet_id' => $wallet->id, 'user_id' => $w->user_id, 'asset_id' => $wallet->currency_id,
            'amount' => $amount, 'settled_amount' => $settled, 'purpose' => 'WITHDRAWAL',
            'reference_type' => 'withdraw_request', 'reference_id' => 'legacy-demo-'.$i, 'state' => $state,
            'settled_at' => $state === 'SETTLED' ? now() : null,
            'released_at' => in_array($state, ['RELEASED', 'EXPIRED'], true) ? now() : null,
            'metadata' => json_encode(['demo' => 'phase2b1 step4']), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    echo 'seeded wallet_holds rows='.count($rows).' total wallet_holds='.DB::table('wallet_holds')->count()."\n";
    exit(0);
}

fwrite(STDERR, "usage: counts|fingerprint|create|cleanup|purge|seed-wallet-holds\n");
exit(2);
