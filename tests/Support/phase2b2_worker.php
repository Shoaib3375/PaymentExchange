<?php

/**
 * Phase 2B-2 concurrency worker (test-only). Booted by tests/Feature/Ledger/Concurrency/Phase2b2ConcurrencyTest
 * via proc_open; one OS process and one DB connection per job. Prints {"status": <code>, "body": <json>}.
 * The parent test owns the data and cleans it up.
 *
 * Jobs (all wait for the shared start_at barrier):
 *   {"action":"adjust","wallet_id":1,"amount":"-30","admin_id":2}                       HTTP POST admin/wallets/{id}/adjust
 *   {"action":"submit","user_id":3,"currency_id":4,"amount":"60.00000000","address":"T.."} HTTP POST withdrawal/withdraw
 *   {"action":"approve","withdrawal_id":5,"admin_id":2}                                  HTTP POST admin/withdraw-requests/{id}/approve
 *   {"action":"exchange_sell","user_id":3,"from_currency_id":4,"to_currency_id":6,"amount":"40"}
 *        service level (ExchangeService::createForUser, the code behind POST exchange-requests, without the
 *        proof upload so no file is left behind); InvalidArgumentException -> 422 like the controller.
 *   {"action":"compare","wallet_id":1,"config":{"fintech.ledger.enabled":true}}
 *        fintech:wallet-ledger-compare --wallet=<id> --json; "status" is the command exit code.
 */

use App\Models\User;
use App\Services\ExchangeService;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

require_once $argv[1] ?? (__DIR__.'/../../vendor/autoload.php');

$app = require_once __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(ConsoleKernel::class);
$kernel->bootstrap();

config(['database.connections.pgsql.sticky' => true]);
// Phase 2B-3 (D-A6): same test default as tests/TestCase.php; a job may override it via 'config'.
config(['fintech.audit.required_for_activation' => false]);

$job = json_decode($argv[2] ?? '', true);
if (! is_array($job)) {
    fwrite(STDERR, "invalid job\n");
    exit(2);
}

// Test-only config overrides for this worker process (the hold flags). Never read in production code.
foreach (($job['config'] ?? []) as $configKey => $configValue) {
    config([$configKey => $configValue]);
}

try {
    $asUser = in_array($job['action'], ['submit', 'exchange_sell'], true);
    $actor = User::findOrFail((int) ($asUser ? $job['user_id'] : $job['admin_id']));
    Sanctum::actingAs($actor, ['*']);

    while (microtime(true) < (float) $job['start_at']) {
        usleep(200);
    }

    if ($job['action'] === 'compare') {
        $exit = Artisan::call('fintech:wallet-ledger-compare', ['--wallet' => (string) $job['wallet_id'], '--json' => true]);
        echo json_encode(['status' => $exit, 'body' => json_decode(Artisan::output(), true)]);
        exit(0);
    }

    if ($job['action'] === 'exchange_sell') {
        try {
            $exchange = $app->make(ExchangeService::class)->createForUser($actor, [
                'type' => 'sell',
                'from_currency_id' => (int) $job['from_currency_id'],
                'to_currency_id' => (int) $job['to_currency_id'],
                'amount' => (string) $job['amount'],
            ]);
            echo json_encode(['status' => 201, 'body' => ['id' => $exchange->id, 'status' => $exchange->status]]);
        } catch (InvalidArgumentException $e) {
            echo json_encode(['status' => 422, 'body' => ['message' => $e->getMessage()]]);
        }
        exit(0);
    }

    $http = $app->make(HttpKernel::class);
    $req = match ($job['action']) {
        'adjust' => Request::create(
            "/api/v1/admin/wallets/{$job['wallet_id']}/adjust",
            'POST',
            ['amount' => (string) $job['amount'], 'note' => 'phase2b2 concurrency'],
            [], [],
            ['HTTP_ACCEPT' => 'application/json']
        ),
        'submit' => Request::create(
            '/api/v1/withdrawal/withdraw',
            'POST',
            ['currency_id' => $job['currency_id'], 'amount' => $job['amount'], 'withdrawal_address' => $job['address']],
            [], [],
            ['HTTP_ACCEPT' => 'application/json']
        ),
        'approve' => Request::create(
            "/api/v1/admin/withdraw-requests/{$job['withdrawal_id']}/approve",
            'POST',
            ['admin_notes' => 'phase2b2 concurrency approve'],
            [], [],
            ['HTTP_ACCEPT' => 'application/json']
        ),
        default => throw new RuntimeException('unknown action '.$job['action']),
    };
    $res = $http->handle($req);
    echo json_encode(['status' => $res->getStatusCode(), 'body' => json_decode($res->getContent(), true)]);
    exit(0);
} catch (Throwable $e) {
    echo json_encode(['status' => 0, 'exception' => get_class($e), 'message' => $e->getMessage()]);
    exit(1);
}
