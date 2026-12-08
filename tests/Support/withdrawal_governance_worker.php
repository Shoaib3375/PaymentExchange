<?php

/**
 * Phase 1b D4 concurrency worker. Booted by tests/Feature/Ledger/Concurrency/WithdrawalApprovalConcurrencyTest
 * via proc_open. Sends one real HTTP-kernel request (approve/reject) as an admin and prints
 * {"status": <http>, "body": <json>}. Test-only; the parent test owns the data and cleans it up.
 *
 * Job: {"action":"approve|reject","withdrawal_id":1,"admin_id":2,"start_at":1700000000.5}
 */

use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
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

try {
    $admin = User::findOrFail((int) $job['admin_id']);
    Sanctum::actingAs($admin, ['*']);

    // Barrier: all workers boot first, then fire at the same instant.
    while (microtime(true) < (float) $job['start_at']) {
        usleep(200);
    }

    $http = $app->make(HttpKernel::class);
    if ($job['action'] === 'bulk_approve') {
        // {"action":"bulk_approve","withdrawal_ids":[1,2],...}: one bulk-action request.
        $req = Request::create(
            '/api/v1/admin/withdraw-requests/bulk-action',
            'POST',
            ['action' => 'approve', 'withdrawal_ids' => $job['withdrawal_ids'], 'admin_notes' => 'concurrency bulk'],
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
