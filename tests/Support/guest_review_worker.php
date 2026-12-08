<?php

/**
 * Guest manual-review concurrency worker. Booted by tests/Feature/Ledger/Concurrency/GuestManualReviewConcurrencyTest
 * via proc_open. Sends one real HTTP-kernel request (an operator action) as the given user and prints
 * {"status": <http>, "body": <json>}. Test-only; the parent test owns the data and cleans it up.
 *
 * Job: {"slug":"approve-refund","case_uuid":"...","user_id":2,"body":{...},"start_at":1700000000.5}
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

config(['database.connections.pgsql.sticky' => true]);
config(['fintech.guest.manual_review.enabled' => true]);

$job = json_decode($argv[2] ?? '', true);
if (! is_array($job)) {
    fwrite(STDERR, "invalid job\n");
    exit(2);
}

try {
    Sanctum::actingAs(User::findOrFail((int) $job['user_id']), ['*']);

    // Barrier: all workers boot first, then fire at the same instant.
    while (microtime(true) < (float) $job['start_at']) {
        usleep(200);
    }

    $req = Request::create(
        "/api/v1/admin/guest-manual-review/cases/{$job['case_uuid']}/{$job['slug']}",
        'POST',
        $job['body'] ?? [],
        [], [],
        ['HTTP_ACCEPT' => 'application/json']
    );
    $res = $app->make(HttpKernel::class)->handle($req);
    echo json_encode(['status' => $res->getStatusCode(), 'body' => json_decode($res->getContent(), true)]);
    exit(0);
} catch (Throwable $e) {
    echo json_encode(['status' => 0, 'exception' => get_class($e), 'message' => $e->getMessage()]);
    exit(1);
}
