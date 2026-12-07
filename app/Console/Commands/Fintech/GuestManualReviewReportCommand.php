<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Models\Order;
use Illuminate\Console\Command;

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

            return self::SUCCESS;
        }

        $this->table(['Order reference', 'Status', 'Reason', 'Provider', 'Flagged at', 'Age'], $rows);
        $this->line(count($rows).' order(s).');

        return self::SUCCESS;
    }
}
