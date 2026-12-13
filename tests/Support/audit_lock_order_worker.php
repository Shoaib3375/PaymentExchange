<?php

/**
 * Phase 2B-3 review R1 worker (test-only). Booted by tests/Feature/Ledger/Concurrency/AuditStreamLockOrderTest
 * via proc_open; one OS process and one DB connection per job. Audit is ON in this process (job config).
 * Prints {"status": <code>, "elapsed_ms": <int>, "started_at": <float>, "finished_at": <float>, ...} (absolute
 * microtime after the barrier and delay). The parent test owns the data and cleans it up.
 *
 * Jobs (all wait for the shared start_at barrier, then, if "wait_for" is set, for that file to exist, then for delay_ms):
 *   {"action":"two_wallet_credit","first_wallet_id":1,"second_wallet_id":2,"amount":"10","pause_ms":8000,"signal_file":"/tmp/x"}
 *        ONE transaction: WalletLedgerService::credit(first), write signal_file, sleep pause_ms, credit(second). Same lock sequence
 *        as DepositRequestController::bulkAction (several wallets in one transaction) and ExchangeService::complete
 *        for a buy (credit toWallet, then debit fromWallet).
 *   {"action":"adjust","wallet_id":2,"amount":"-5","admin_id":3}       HTTP POST admin/wallets/{id}/adjust
 *   {"action":"credit","wallet_id":3,"amount":"1"}                    WalletLedgerService::credit, own transaction
 */

use App\Models\User;
use App\Models\Wallet;
use App\Services\WalletLedgerService;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

require_once $argv[1] ?? (__DIR__.'/../../vendor/autoload.php');

$app = require_once __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(ConsoleKernel::class);
$kernel->bootstrap();

config([
    'database.connections.pgsql.sticky' => true,
    // Same test default as tests/TestCase.php (no activation flag is on here anyway).
    'fintech.audit.required_for_activation' => false,
]);

$job = json_decode($argv[2] ?? '', true);
if (! is_array($job)) {
    fwrite(STDERR, "invalid job\n");
    exit(2);
}

foreach (($job['config'] ?? []) as $configKey => $configValue) {
    config([$configKey => $configValue]);
}

/** @return array<string,mixed> */
$describe = function (Throwable $e): array {
    $root = $e;
    while ($root->getPrevious() !== null && ! $root instanceof QueryException) {
        $root = $root->getPrevious();
    }

    return [
        'exception' => get_class($e),
        'code' => method_exists($e, 'getCode') ? (string) $e->getCode() : null,
        'sqlstate' => $root instanceof QueryException ? (string) ($root->errorInfo[0] ?? $root->getCode()) : null,
        'message' => mb_substr($e->getMessage(), 0, 300),
    ];
};

try {
    $ledger = $app->make(WalletLedgerService::class);
    $http = $app->make(HttpKernel::class);
    // Warm-up before the barrier (connection, models, HTTP kernel) so the timed section measures lock waits,
    // not process cold start.
    DB::select('select 1');
    Wallet::query()->whereKey(array_filter([$job['first_wallet_id'] ?? null, $job['second_wallet_id'] ?? null, $job['wallet_id'] ?? null]))->get();
    $http->bootstrap();
    if ($job['action'] === 'adjust') {
        Sanctum::actingAs(User::findOrFail((int) $job['admin_id']), ['*']);
    }

    while (microtime(true) < (float) $job['start_at']) {
        usleep(200);
    }
    // Ordering by signal, not by a fixed delay: wait until the multi-wallet transaction holds its first wallet.
    if (isset($job['wait_for'])) {
        $deadline = microtime(true) + 60.0;
        while (! file_exists((string) $job['wait_for'])) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('timed out waiting for '.$job['wait_for']);
            }
            usleep(10_000);
        }
    }
    usleep((int) ($job['delay_ms'] ?? 0) * 1000);
    $t0 = microtime(true);
    // Absolute times (same host clock for every worker) so the test can order events across processes.
    $times = fn () => ['elapsed_ms' => (int) round((microtime(true) - $t0) * 1000), 'started_at' => $t0, 'finished_at' => microtime(true)];

    if ($job['action'] === 'two_wallet_credit') {
        try {
            $firstDone = null;
            DB::transaction(function () use ($ledger, $job, &$firstDone) {
                $ledger->credit(Wallet::findOrFail((int) $job['first_wallet_id']), (string) $job['amount'], 'deposit', null, null, 'r1 lock order');
                $firstDone = microtime(true);
                if (isset($job['signal_file'])) {
                    file_put_contents((string) $job['signal_file'], (string) $firstDone);
                }
                usleep((int) $job['pause_ms'] * 1000);
                $ledger->credit(Wallet::findOrFail((int) $job['second_wallet_id']), (string) $job['amount'], 'deposit', null, null, 'r1 lock order');
            });
            echo json_encode(['status' => 200] + $times() + ['first_done_at' => $firstDone]);
        } catch (Throwable $e) {
            echo json_encode(['status' => 500] + $times() + ['first_done_at' => $firstDone] + $describe($e));
        }
        exit(0);
    }

    if ($job['action'] === 'credit') {
        try {
            $ledger->credit(Wallet::findOrFail((int) $job['wallet_id']), (string) $job['amount'], 'deposit', null, null, 'r1 unrelated');
            echo json_encode(['status' => 200] + $times());
        } catch (Throwable $e) {
            echo json_encode(['status' => 500] + $times() + $describe($e));
        }
        exit(0);
    }

    if ($job['action'] === 'adjust') {
        $res = $http->handle(Request::create(
            "/api/v1/admin/wallets/{$job['wallet_id']}/adjust",
            'POST',
            ['amount' => (string) $job['amount'], 'note' => 'r1 lock order'],
            [], [],
            ['HTTP_ACCEPT' => 'application/json']
        ));
        echo json_encode(['status' => $res->getStatusCode()] + $times() + ['body' => json_decode($res->getContent(), true)]);
        exit(0);
    }

    throw new RuntimeException('unknown action '.$job['action']);
} catch (Throwable $e) {
    echo json_encode(['status' => 0] + $describe($e));
    exit(1);
}
