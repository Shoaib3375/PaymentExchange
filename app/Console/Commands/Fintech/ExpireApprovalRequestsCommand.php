<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Services\ApprovalRequestService;
use Illuminate\Console\Command;

/**
 * fintech:expire-approval-requests — FE-M09b
 *
 * Transitions all PENDING approval_requests whose expires_at is in the past
 * to EXPIRED status and writes one audit + outbox event per record.
 *
 * Schedule: every 5 minutes (registered in routes/console.php).
 */
class ExpireApprovalRequestsCommand extends Command
{
    protected $signature = 'fintech:expire-approval-requests';

    protected $description = 'Expire pending approval requests that have passed their expiry timestamp (FE-M09b).';

    public function __construct(private readonly ApprovalRequestService $service)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $count = $this->service->expireStale();

        $this->info("Expired {$count} approval request(s).");

        return 0;
    }
}
