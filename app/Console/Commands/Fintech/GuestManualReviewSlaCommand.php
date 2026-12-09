<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Domain\GuestReview\GuestReviewSlaService;
use App\Services\OrderManualReviewService;
use Illuminate\Console\Command;

/**
 * fintech:guest-manual-review-sla
 *
 * Lists guest review cases approaching (80 percent of the window) or past an SLA. Read-only by default.
 * With --emit-breaches (flag ON only) it also emits one guest_review.sla_breached outbox event per case and SLA type.
 * It never cancels, refunds or escalates anything. SLA targets are the owner's proposed initial values.
 */
class GuestManualReviewSlaCommand extends Command
{
    protected $signature = 'fintech:guest-manual-review-sla
                            {--emit-breaches : Emit guest_review.sla_breached once per case and SLA type (flag ON only)}';

    protected $description = 'List guest manual-review cases at risk of or past SLA (read-only; optional breach events).';

    public function handle(GuestReviewSlaService $sla): int
    {
        $rows = collect($sla->flagged())->map(fn (array $f) => [
            $f['case']->order_uuid, $f['case']->state, $f['sla_type'], $f['status'], $f['due_at']->toIso8601String(),
        ])->all();

        if ($rows === []) {
            $this->info('No guest review cases at risk of or past SLA.');
        } else {
            $this->table(['Order reference', 'State', 'SLA', 'Status', 'Due at'], $rows);
        }

        if ($this->option('emit-breaches')) {
            if (! OrderManualReviewService::enabled()) {
                $this->line('Guest manual review is disabled; no events emitted.');

                return self::SUCCESS;
            }
            $this->line('Breach events emitted: '.$sla->emitBreaches());
        }

        return self::SUCCESS;
    }
}
