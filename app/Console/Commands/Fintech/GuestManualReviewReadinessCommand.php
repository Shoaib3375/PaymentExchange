<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Domain\GuestReview\GuestReviewReadiness;
use Illuminate\Console\Command;

/**
 * fintech:guest-manual-review-readiness
 *
 * Read-only checklist (PASS / FAIL / NEEDS_OWNER). Exit 1 while any item is not PASS. Never enables the flag.
 */
class GuestManualReviewReadinessCommand extends Command
{
    protected $signature = 'fintech:guest-manual-review-readiness';

    protected $description = 'Read-only readiness checklist for enabling guest manual review (exit 1 until every item is PASS).';

    public function handle(GuestReviewReadiness $readiness): int
    {
        $checks = $readiness->checks();
        $this->table(['Item', 'Status', 'Detail'], array_map(fn (array $c) => [$c['key'], $c['status'], $c['detail']], $checks));

        $notPass = array_filter($checks, fn (array $c) => $c['status'] !== GuestReviewReadiness::PASS);
        if ($notPass !== []) {
            $this->warn(count($notPass).' item(s) not PASS. Keep GUEST_MANUAL_REVIEW_ENABLED=false until all are PASS.');

            return self::FAILURE;
        }

        $this->info('All readiness items PASS. Enabling the flag remains the owner\'s decision.');

        return self::SUCCESS;
    }
}
