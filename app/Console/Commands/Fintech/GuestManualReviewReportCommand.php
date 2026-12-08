<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Domain\GuestReview\GuestReviewSlaService;
use App\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * fintech:guest-manual-review-report
 *
 * Read-only list of guest orders flagged for manual review (no usable deposit address).
 * Writes nothing. Output has no PII (no email, no addresses): order reference, status, reason, provider, age.
 */
class GuestManualReviewReportCommand extends Command
{
    protected $signature = 'fintech:guest-manual-review-report
                            {--all : Include orders that left awaiting_deposit (cancelled, failed, ...)}';

    protected $description = 'Read-only report of guest orders in manual review (no deposit address).';

    public function handle(): int
    {
        $query = Order::query()
            ->with('quote')
            ->whereNull('user_id')
            ->whereNotNull('manual_review_reason')
            ->orderBy('manual_review_at');

        if (! $this->option('all')) {
            $query->where('status', 'awaiting_deposit');
        }

        $orders = $query->get();

        $rows = $orders->map(fn (Order $o) => [
            $o->uuid,
            $o->status,
            $o->manual_review_reason,
            $o->quote?->selected_provider_identifier ?? ($o->provider_id ? "provider#{$o->provider_id}" : '-'),
            $o->manual_review_at?->toIso8601String() ?? '-',
            $o->manual_review_at ? (string) $o->manual_review_at->diffInMinutes(now(), true).' min' : '-',
        ])->all();

        if ($rows === []) {
            $this->info('No guest orders in manual review.');
        } else {
            $this->table(['Order reference', 'Status', 'Reason', 'Provider', 'Flagged at', 'Age'], $rows);
            $this->line(count($rows).' order(s).');
        }

        $this->slaSection();

        return self::SUCCESS;
    }

    /** Operator-case SLA section (sign-off B). Printed only when operator cases exist, so output is unchanged otherwise. */
    private function slaSection(): void
    {
        if (! Schema::hasTable('guest_review_cases') || ! DB::table('guest_review_cases')->exists()) {
            return;
        }
        $flagged = collect(app(GuestReviewSlaService::class)->flagged())->map(fn (array $f) => [
            $f['case']->order_uuid, $f['case']->state, $f['sla_type'], $f['status'], $f['due_at']->toIso8601String(),
        ])->all();

        if ($flagged === []) {
            $this->line('Operator case SLA: no case at risk or past SLA.');

            return;
        }
        $this->line('Operator case SLA (fintech:guest-manual-review-sla):');
        $this->table(['Order reference', 'State', 'SLA', 'Status', 'Due at'], $flagged);
    }
}
