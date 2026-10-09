<?php

namespace App\Metrics;

use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\Quote;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Prometheus\Collectors\Collector;
use Spatie\Prometheus\Facades\Prometheus;

/**
 * PaymentExchange business metrics for Prometheus.
 * Exposed at GET /prometheus  (scraped every 15s).
 *
 * Metric groups:
 *   orders_*        — order/quote business metrics
 *   provider_*      — liquidity provider health / circuit breaker
 *   users_*         — user activity
 *   queue_*         — Laravel queue health
 *   db_reads_*      — per-replica read tracking (fed by DbReplicaLogger)
 */
class AppMetricsCollector implements Collector
{
    public function register(): void
    {
        $this->orders();
        $this->quotes();
        $this->providers();
        $this->users();
        $this->queues();
        $this->dbReplicas();
    }

    // ── Orders ────────────────────────────────────────────────────────────────

    private function orders(): void
    {
        // Total orders by status
        Prometheus::addGauge('Orders by status')
            ->name('orders_by_status')
            ->label('status')
            ->helpText('Total orders grouped by status')
            ->value(function () {
                return Order::selectRaw('status, COUNT(*) as cnt')
                    ->groupBy('status')
                    ->get()
                    ->map(fn ($r) => [$r->cnt, ['status' => $r->status]])
                    ->toArray();
            });

        // Active (in-flight) orders
        Prometheus::addGauge('Active orders')
            ->name('orders_active')
            ->helpText('Orders currently in-flight (not in terminal state)')
            ->value(fn () => Order::whereNotIn('status', [
                'completed', 'cancelled', 'refunded', 'failed',
            ])->count());

        // Orders last 24h
        Prometheus::addGauge('Orders last 24h')
            ->name('orders_last_24h')
            ->helpText('Orders created in the last 24 hours')
            ->value(fn () => Order::where('created_at', '>=', now()->subDay())->count());

        // Orders last 1h
        Prometheus::addGauge('Orders last 1h')
            ->name('orders_last_1h')
            ->helpText('Orders created in the last 1 hour')
            ->value(fn () => Order::where('created_at', '>=', now()->subHour())->count());

        // Orders by provider last 24h
        Prometheus::addGauge('Orders by provider 24h')
            ->name('orders_by_provider_24h')
            ->label('provider')
            ->helpText('Orders executed per liquidity provider in the last 24 hours')
            ->value(function () {
                return DB::table('orders')
                    ->join('quotes', 'orders.quote_id', '=', 'quotes.id')
                    ->where('orders.created_at', '>=', now()->subDay())
                    ->whereNotNull('quotes.selected_provider_identifier')
                    ->selectRaw('quotes.selected_provider_identifier as provider, COUNT(orders.id) as cnt')
                    ->groupBy('quotes.selected_provider_identifier')
                    ->get()
                    ->map(fn ($r) => [(int) $r->cnt, ['provider' => $r->provider]])
                    ->toArray();
            });
    }

    // ── Quotes ────────────────────────────────────────────────────────────────

    private function quotes(): void
    {
        Prometheus::addGauge('Quotes by status')
            ->name('quotes_by_status')
            ->label('status')
            ->helpText('Total quotes grouped by status')
            ->value(function () {
                return Quote::selectRaw('status, COUNT(*) as cnt')
                    ->groupBy('status')
                    ->get()
                    ->map(fn ($r) => [$r->cnt, ['status' => $r->status]])
                    ->toArray();
            });

        Prometheus::addGauge('Quote acceptance rate 1h')
            ->name('quote_acceptance_rate_1h')
            ->helpText('Quote acceptance rate in the last 1 hour (0-1 ratio)')
            ->value(function () {
                $total = Quote::where('created_at', '>=', now()->subHour())->count();
                if ($total === 0) return 0.0;
                $accepted = Quote::where('created_at', '>=', now()->subHour())
                    ->where('status', 'accepted')->count();
                return round($accepted / $total, 4);
            });

        Prometheus::addGauge('Quotes by provider 24h')
            ->name('quotes_by_provider_24h')
            ->label('provider')
            ->helpText('Quotes won per provider in the last 24 hours')
            ->value(function () {
                return Quote::where('created_at', '>=', now()->subDay())
                    ->whereNotNull('selected_provider_identifier')
                    ->selectRaw('selected_provider_identifier as provider, COUNT(*) as cnt')
                    ->groupBy('selected_provider_identifier')
                    ->get()
                    ->map(fn ($r) => [(int) $r->cnt, ['provider' => $r->provider]])
                    ->toArray();
            });
    }

    // ── Providers ─────────────────────────────────────────────────────────────

    private function providers(): void
    {
        Prometheus::addGauge('Provider circuit open')
            ->name('provider_circuit_open')
            ->label('provider')
            ->helpText('1 if provider circuit breaker is open, 0 if closed')
            ->value(function () {
                return LiquidityProvider::where('active', true)->get()
                    ->map(fn ($p) => [$p->circuit_open ? 1 : 0, ['provider' => $p->identifier]])
                    ->toArray();
            });

        Prometheus::addGauge('Provider consecutive failures')
            ->name('provider_consecutive_failures')
            ->label('provider')
            ->helpText('Consecutive failure count per provider')
            ->value(function () {
                return LiquidityProvider::where('active', true)->get()
                    ->map(fn ($p) => [$p->consecutive_failures, ['provider' => $p->identifier]])
                    ->toArray();
            });

        Prometheus::addGauge('Provider active')
            ->name('provider_active')
            ->label('provider')
            ->label('status')
            ->helpText('1 if provider is active and routable')
            ->value(function () {
                return LiquidityProvider::all()
                    ->map(fn ($p) => [
                        ($p->active && ! $p->circuit_open) ? 1 : 0,
                        ['provider' => $p->identifier, 'status' => $p->status],
                    ])
                    ->toArray();
            });
    }

    // ── Users ─────────────────────────────────────────────────────────────────

    private function users(): void
    {
        Prometheus::addGauge('Total users')
            ->name('users_total')
            ->helpText('Total registered users')
            ->value(fn () => User::count());

        Prometheus::addGauge('Users active 24h')
            ->name('users_active_24h')
            ->helpText('Users who created an order in the last 24 hours')
            ->value(fn () => Order::where('created_at', '>=', now()->subDay())
                ->distinct('user_id')->count('user_id'));

        Prometheus::addGauge('New users 24h')
            ->name('users_registered_24h')
            ->helpText('New registrations in the last 24 hours')
            ->value(fn () => User::where('created_at', '>=', now()->subDay())->count());
    }

    // ── Queues ────────────────────────────────────────────────────────────────

    private function queues(): void
    {
        Prometheus::addGauge('Failed jobs total')
            ->name('queue_failed_jobs')
            ->helpText('Total entries in failed_jobs table')
            ->value(function () {
                try {
                    return DB::table('failed_jobs')->count();
                } catch (\Throwable) {
                    return 0;
                }
            });
    }

    // ── DB Replica tracking ───────────────────────────────────────────────────

    private function dbReplicas(): void
    {
        Prometheus::addGauge('DB reads by host')
            ->name('db_reads_by_host')
            ->label('db_host')
            ->label('db_role')
            ->helpText('Cumulative read queries routed to each DB host (fed by DbReplicaLogger middleware)')
            ->value(function () {
                // Read from per-host atomic-increment keys (new pattern)
                // Keys: metrics:db_reads:{host} and metrics:db_role:{host}
                $hosts = ['db', 'db-replica-1', 'db-replica-2'];
                $result = [];
                foreach ($hosts as $host) {
                    $reads = (int) Cache::get(\App\Services\CacheService::dbReadsKey($host), 0);
                    $role  = Cache::get(\App\Services\CacheService::dbRoleKey($host), 'unknown');
                    if ($reads > 0) {
                        $result[] = [$reads, ['db_host' => $host, 'db_role' => $role]];
                    }
                }
                return $result ?: [[0, ['db_host' => 'none', 'db_role' => 'unknown']]];
            });
    }
}
