<?php

/**
 * Phase 2 acceptance: throwaway demo for the migration refusal path.
 * Run ONLY against paymentexchange_test (APP_ENV=testing, DB_DATABASE=paymentexchange_test):
 *   php .agents/tasks/fintech-m00/phase2-acceptance/migration-demo.php create
 *   php .agents/tasks/fintech-m00/phase2-acceptance/migration-demo.php cleanup
 *
 * Flags are switched on only inside this process through config(); no .env is read or written for them.
 * Every financial write goes through the application (HTTP kernel -> controllers -> coordinator -> HoldService).
 * No raw SQL on financial tables.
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
    fwrite(STDERR, "REFUSING: this demo runs only on paymentexchange_test with APP_ENV=testing (got ".DB::connection()->getDatabaseName().' / '.app()->environment().")\n");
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
    foreach (['users', 'currencies', 'wallets', 'wallet_holds', 'withdraw_requests', 'approval_requests', 'outbox_events', 'wallet_transactions'] as $t) {
        $out[$t] = DB::table($t)->count();
    }
    $out['funds_reserved_at_column'] = Schema::hasColumn('withdraw_requests', 'funds_reserved_at');
    echo json_encode($out)."\n";
    exit(0);
}

if ($step === 'create') {
    $tag = 'DEMO'.strtoupper(Str::random(4));
    $currency = Currency::factory()->create([
        'code' => $tag, 'type' => 'stablecoin', 'status' => 'active', 'available_for_sell' => true,
        'min_sell' => '1.00000000', 'max_sell' => '100000.00000000',
        'sell_fixed_charge' => '0.00000000', 'sell_percent_charge' => 0.0,
    ]);
    $user = User::factory()->create(['status' => 'active', 'kyc_status' => 'approved', 'country' => 'US', 'name' => 'phase2 migration demo user']);
    $wallet = Wallet::create(['user_id' => $user->id, 'currency_id' => $currency->id, 'balance' => '100.00000000', 'status' => 'active']);
    $admin = User::factory()->create(['status' => 'active', 'is_admin' => true, 'name' => 'phase2 migration demo admin']);

    $res = call('POST', '/api/v1/withdrawal/withdraw', [
        'currency_id' => $currency->id, 'amount' => '10.00000000', 'withdrawal_address' => 'TDemoPhase2'.Str::random(10),
    ], $user);
    echo 'submit http='.$res['status'].' hold_reserved='.json_encode($res['body']['hold_reserved'] ?? null)."\n";
    $w = WithdrawRequest::where('reference', $res['body']['withdraw_request']['reference'] ?? '')->firstOrFail();
    $hold = WalletHold::where('reference_type', 'withdraw_request')->where('reference_id', (string) $w->id)->firstOrFail();
    file_put_contents($stateFile, json_encode(['withdrawal_id' => $w->id, 'hold_id' => $hold->id, 'user_id' => $user->id, 'admin_id' => $admin->id, 'wallet_id' => $wallet->id, 'currency_id' => $currency->id]));
    echo "demo withdrawal id={$w->id} status={$w->status} funds_reserved_at=".($w->funds_reserved_at ? 'set' : 'null')." hold id={$hold->id} state={$hold->state} amount={$hold->amount}\n";
    exit(0);
}

if ($step === 'cleanup') {
    $s = json_decode((string) file_get_contents($stateFile), true);
    $admin = User::findOrFail($s['admin_id']);
    $res = call('POST', '/api/v1/admin/withdraw-requests/'.$s['withdrawal_id'].'/reject', ['admin_notes' => 'phase2 migration demo cleanup'], $admin);
    echo 'reject http='.$res['status']."\n";
    $hold = WalletHold::findOrFail($s['hold_id']);
    $w = WithdrawRequest::findOrFail($s['withdrawal_id']);
    $wallet = Wallet::findOrFail($s['wallet_id']);
    echo "withdrawal status={$w->status} hold state={$hold->state} wallet balance={$wallet->balance}\n";
    exit(0);
}

fwrite(STDERR, "usage: create|cleanup\n");
exit(2);
