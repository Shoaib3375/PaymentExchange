<?php

/**
 * FE-M02 concurrency test worker (AT-M02-05). Booted by tests/Feature/Ledger/Concurrency/
 * tests via proc_open. Reads a JSON job from argv, posts through LedgerPostingService, and
 * prints a JSON result. Test-only: commits real data; the parent test cleans up its own rows.
 *
 * Job shape: {"bootstrap": "/app/vendor/autoload.php", "key": "...", "kind": "withdraw",
 *  "customer": <id>, "custody": <id>, "currency": <id>, "amount": "50.00", "asset_key": "...",
 *  "decimals": 2, "approver_id": 1002}
 */

require_once $argv[1] ?? (__DIR__ . '/../../vendor/autoload.php');

$app = require_once __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

// Test-only worker: enable the shadow ledger. The parent test sets the same config in-process;
// this separate process must set it too because config defaults to OFF.
config([
    // Phase 2B-3 (D-A6): same test default as tests/TestCase.php.
    'fintech.audit.required_for_activation' => false,
    'fintech.ledger.enabled' => true,
    'fintech.ledger.authoritative' => false,
    'fintech.ledger.require_approver' => true,
    'fintech.ledger.allow_manual_kinds' => false,
    'fintech.ledger.amount_scale' => 8,
    // Force all reads to the write (primary) connection so the worker sees committed data
    // immediately, matching the test process (phpunit.xml forces read hosts empty).
    'database.connections.pgsql.read.host' => [],
    'database.connections.pgsql.sticky' => true,
]);
DB::table('ledger_account_types')->update([
    'status' => 'APPROVED', 'enabled' => true, 'approved_by' => 'test', 'approved_at' => now(),
]);

use App\Domain\Ledger\JournalDraft;
use App\Domain\Ledger\JournalLine;
use App\Domain\Ledger\LedgerPostingService;
use App\Domain\Money\AssetId;
use App\Domain\Money\Money;
use Illuminate\Support\Facades\DB;

$job = json_decode($argv[2] ?? '', true);
if (! is_array($job)) {
    fwrite(STDERR, "invalid job\n");
    exit(2);
}

try {
    $asset = AssetId::of($job['asset_key'], (int) $job['decimals']);
    $lines = match ($job['kind']) {
        'withdraw' => [
            new JournalLine((int) $job['customer'], Money::of($asset, $job['amount']), 'D'),
            new JournalLine((int) $job['custody'], Money::of($asset, $job['amount']), 'C'),
        ],
        'transfer_ab' => [
            new JournalLine((int) $job['account_a'], Money::of($asset, $job['amount']), 'D'),
            new JournalLine((int) $job['account_b'], Money::of($asset, $job['amount']), 'C'),
        ],
        'transfer_ba' => [
            new JournalLine((int) $job['account_b'], Money::of($asset, $job['amount']), 'D'),
            new JournalLine((int) $job['account_a'], Money::of($asset, $job['amount']), 'C'),
        ],
        default => throw new RuntimeException("unknown kind {$job['kind']}"),
    };
    $service = new LedgerPostingService();
    $result = $service->post(new JournalDraft(
        idempotencyKey: $job['key'],
        entryKind: 'standard',
        referenceType: 'adjustment',
        referenceId: (int) ($job['reference_id'] ?? 1),
        description: 'concurrency worker',
        lines: $lines,
        actorType: 'admin',
        actorId: (int) ($job['actor_id'] ?? 1001),
        approverType: 'admin',
        approverId: (int) ($job['approver_id'] ?? 1002),
    ));
    echo json_encode(['ok' => true, 'posting_reference' => $result->postingReference, 'replayed' => $result->replayed]);
    exit(0);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'exception' => get_class($e), 'message' => $e->getMessage()]);
    exit(1);
}
