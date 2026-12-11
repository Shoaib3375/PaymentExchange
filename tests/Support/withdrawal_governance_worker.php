<?php

/**
 * Concurrency worker. Booted by tests/Feature/Ledger/Concurrency/* via proc_open. Sends one real
 * HTTP-kernel request and prints {"status": <http>, "body": <json>}. Test-only; the parent test
 * owns the data and cleans it up.
 *
 * Jobs:
 *   {"action":"approve|reject","withdrawal_id":1,"admin_id":2,"start_at":1700000000.5}
 *   {"action":"bulk_approve|bulk_reject","withdrawal_ids":[1,2],"admin_id":2,"start_at":...}
 *   {"action":"submit","user_id":3,"currency_id":4,"amount":"60.00000000","address":"T...","start_at":...}   (Phase 2)
 *
 * Fault injection (Phase 2, test worker only, never in production code). Either job fields or env:
 *   fault_point / WH_FAULT_POINT: after_withdrawal_insert | after_reserve | after_debit | after_settle | after_release
 *   fault_mode  / WH_FAULT_MODE : kill (SIGKILL self; exit(137) without posix) | throw (RuntimeException)
 * A DB::listen callback fires right after the matching statement executed, inside the open transaction.
 */

use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

require_once $argv[1] ?? (__DIR__.'/../../vendor/autoload.php');

$app = require_once __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(ConsoleKernel::class);
$kernel->bootstrap();

// Env (DB_READ_HOST_*="") is inherited from the phpunit parent, so reads already fall back to the primary.
config(['database.connections.pgsql.sticky' => true]);

$job = json_decode($argv[2] ?? '', true);
if (! is_array($job)) {
    fwrite(STDERR, "invalid job\n");
    exit(2);
}

// Test-only config overrides for this worker process (e.g. the Phase 2 hold flags). Never read in production code.
foreach (($job['config'] ?? []) as $configKey => $configValue) {
    config([$configKey => $configValue]);
}

$faultPoint = $job['fault_point'] ?? (getenv('WH_FAULT_POINT') ?: null);
$faultMode = $job['fault_mode'] ?? (getenv('WH_FAULT_MODE') ?: 'kill');
if ($faultPoint !== null) {
    $matchers = [
        'after_withdrawal_insert' => fn (string $sql) => str_starts_with($sql, 'insert into "withdraw_requests"'),
        'after_reserve' => fn (string $sql) => str_starts_with($sql, 'insert into "balance_holds"'),
        'after_debit' => fn (string $sql) => str_starts_with($sql, 'insert into "wallet_transactions"'),
        'after_settle' => fn (string $sql) => str_starts_with($sql, 'update "balance_holds"') && str_contains($sql, '"settled_at"'),
        'after_release' => fn (string $sql) => str_starts_with($sql, 'update "balance_holds"') && str_contains($sql, '"released_at"'),
    ];
    $matches = $matchers[$faultPoint] ?? null;
    if ($matches === null) {
        fwrite(STDERR, "unknown fault point\n");
        exit(2);
    }
    $fired = false;
    DB::listen(function (QueryExecuted $q) use ($matches, $faultPoint, $faultMode, &$fired) {
        if ($fired || ! $matches(ltrim($q->sql))) {
            return;
        }
        $fired = true;
        fwrite(STDERR, "FAULT_FIRED {$faultPoint} {$faultMode}\n"); // proof for the parent test that the fault point was reached
        if ($faultMode === 'kill') {
            if (function_exists('posix_kill')) {
                posix_kill(getmypid(), 9); // SIGKILL (the SIGKILL constant needs pcntl)
            }
            exit(137);
        }
        throw new RuntimeException('injected fault');
    });
}

try {
    $actor = User::findOrFail((int) ($job['action'] === 'submit' ? $job['user_id'] : $job['admin_id']));
    Sanctum::actingAs($actor, ['*']);

    // Barrier: all workers boot first, then fire at the same instant.
    while (microtime(true) < (float) $job['start_at']) {
        usleep(200);
    }

    $http = $app->make(HttpKernel::class);
    if ($job['action'] === 'submit') {
        $req = Request::create(
            '/api/v1/withdrawal/withdraw',
            'POST',
            [
                'currency_id' => $job['currency_id'],
                'amount' => $job['amount'],
                'withdrawal_address' => $job['address'],
            ],
            [], [],
            ['HTTP_ACCEPT' => 'application/json']
        );
    } elseif (in_array($job['action'], ['bulk_approve', 'bulk_reject'], true)) {
        // {"action":"bulk_approve|bulk_reject","withdrawal_ids":[1,2],...}: one bulk-action request.
        $req = Request::create(
            '/api/v1/admin/withdraw-requests/bulk-action',
            'POST',
            ['action' => $job['action'] === 'bulk_reject' ? 'reject' : 'approve', 'withdrawal_ids' => $job['withdrawal_ids'], 'admin_notes' => 'concurrency bulk'],
            [], [],
            ['HTTP_ACCEPT' => 'application/json']
        );
    } else {
        $req = Request::create(
            "/api/v1/admin/withdraw-requests/{$job['withdrawal_id']}/{$job['action']}",
            'POST',
            ['admin_notes' => 'concurrency '.$job['action']],
            [], [],
            ['HTTP_ACCEPT' => 'application/json']
        );
    }
    $res = $http->handle($req);
    echo json_encode(['status' => $res->getStatusCode(), 'body' => json_decode($res->getContent(), true)]);
    exit(0);
} catch (Throwable $e) {
    echo json_encode(['status' => 0, 'exception' => get_class($e), 'message' => $e->getMessage()]);
    exit(1);
}
