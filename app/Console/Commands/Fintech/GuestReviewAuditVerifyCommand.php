<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Domain\GuestReview\GuestReviewAuditVerifier;
use Illuminate\Console\Command;

/**
 * fintech:guest-review-audit-verify
 *
 * Read-only hash-chain check of guest_review_audit_entries. Exit 1 when the chain is broken.
 */
class GuestReviewAuditVerifyCommand extends Command
{
    protected $signature = 'fintech:guest-review-audit-verify';

    protected $description = 'Read-only: verify the guest manual-review audit hash chain (exit 1 if broken).';

    public function handle(GuestReviewAuditVerifier $verifier): int
    {
        $r = $verifier->verify();
        $this->line("Streams: {$r['streams']}, entries checked: {$r['entries']}");

        if (! $r['ok']) {
            foreach ($r['errors'] as $e) {
                $this->error($e);
            }
            $this->error('Guest review audit chain is BROKEN.');

            return self::FAILURE;
        }

        $this->info('Guest review audit chain verified.');

        return self::SUCCESS;
    }
}
