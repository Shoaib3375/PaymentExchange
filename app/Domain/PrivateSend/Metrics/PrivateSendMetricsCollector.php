<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Metrics;

use App\Domain\PrivateSend\Enums\TransferState;
use App\Domain\PrivateSend\PrivateSendCircuitBreaker;
use Illuminate\Support\Facades\DB;
use Spatie\Prometheus\Collectors\Collector;
use Spatie\Prometheus\Facades\Prometheus;

/**
 * Private Send gauges for Prometheus, scraped with the rest of the app metrics. Registered by
 * PrivateSendServiceProvider only while the flag is on, so with the flag off these series do not exist.
 * Labels are states, kinds, severities and operations only: never an address, id or amount.
 */
class PrivateSendMetricsCollector implements Collector
{
    public function register(): void
    {
        Prometheus::addGauge('Private Send transfers by state')
            ->name('private_send_transfers_by_state')
            ->label('state')
            ->helpText('Transfers grouped by state')
            ->value(fn () => DB::table('private_send_transfers')->selectRaw('state, COUNT(*) AS cnt')->groupBy('state')->get()
                ->map(fn ($r) => [(int) $r->cnt, ['state' => (string) $r->state]])->toArray());

        Prometheus::addGauge('Private Send open reconciliation cases')
            ->name('private_send_open_cases')
            ->labels(['kind', 'severity'])
            ->helpText('Open or investigating reconciliation cases')
            ->value(fn () => DB::table('private_send_reconciliation_records')->whereIn('status', ['open', 'investigating'])
                ->selectRaw('kind, severity, COUNT(*) AS cnt')->groupBy('kind', 'severity')->get()
                ->map(fn ($r) => [(int) $r->cnt, ['kind' => (string) $r->kind, 'severity' => (string) $r->severity]])->toArray());

        Prometheus::addGauge('Private Send transfers with unconfirmed create')
            ->name('private_send_create_unknown')
            ->helpText('Transfers in create_unknown: a create whose outcome is not known. Any value above 0 needs an operator.')
            ->value(fn () => DB::table('private_send_transfers')->where('state', TransferState::CreateUnknown->value)->count());

        Prometheus::addGauge('Private Send transfers flagged for review')
            ->name('private_send_needs_review')
            ->helpText('Transfers with needs_review set')
            ->value(fn () => DB::table('private_send_transfers')->where('needs_review', true)->count());

        Prometheus::addGauge('Private Send active quotes')
            ->name('private_send_active_quotes')
            ->helpText('Quotes that can still be used')
            ->value(fn () => DB::table('private_send_quotes')->where('status', 'active')->where('expires_at', '>', now())->count());

        Prometheus::addGauge('Private Send poll lag')
            ->name('private_send_poll_lag_seconds')
            ->helpText('Age in seconds of the most overdue transfer poll (0 when none is overdue)')
            ->value(function (): int {
                $pollable = array_map(fn (TransferState $s) => $s->value, array_filter(TransferState::cases(), fn (TransferState $s) => $s->isPollable()));
                $oldest = DB::table('private_send_transfers')->whereIn('state', $pollable)->whereNotNull('next_sync_at')
                    ->where('next_sync_at', '<', now())->min('next_sync_at');

                return $oldest === null ? 0 : max(0, (int) now()->diffInSeconds($oldest, true));
            });

        Prometheus::addGauge('Private Send provider calls in the last hour')
            ->name('private_send_provider_calls_1h')
            ->labels(['operation', 'outcome'])
            ->helpText('Recorded provider calls by operation and outcome (successful estimates are not recorded)')
            ->value(fn () => DB::table('private_send_provider_events')->where('created_at', '>=', now()->subHour())
                ->selectRaw('operation, outcome, COUNT(*) AS cnt')->groupBy('operation', 'outcome')->get()
                ->map(fn ($r) => [(int) $r->cnt, ['operation' => (string) $r->operation, 'outcome' => (string) $r->outcome]])->toArray());

        Prometheus::addGauge('Private Send provider circuit breaker open')
            ->name('private_send_breaker_open')
            ->helpText('1 when the provider circuit breaker is open')
            ->value(fn () => app(PrivateSendCircuitBreaker::class)->isOpen() ? 1 : 0);
    }
}
