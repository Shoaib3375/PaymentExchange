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
        $this->httpRequests();
        $this->reconciliation();
        $this->idempotency();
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

        // Queue depth per named queue (jobs waiting to be processed)
        Prometheus::addGauge('Queue depth')
            ->name('queue_depth')
            ->label('queue')
            ->helpText('Number of jobs currently pending in each queue')
            ->value(function () {
                $queues = ['default', 'critical', 'high', 'low'];
                $result = [];
                try {
                    $redis = \Illuminate\Support\Facades\Redis::connection('default');
                    $prefix = config('horizon.prefix', 'laravel_horizon:');
                    foreach ($queues as $q) {
                        $depth = (int) $redis->llen("{$prefix}queues:{$q}");
                        $result[] = [$depth, ['queue' => $q]];
                    }
                } catch (\Throwable) {
                    foreach ($queues as $q) {
                        $result[] = [0, ['queue' => $q]];
                    }
                }
                return $result;
            });

        // Jobs processed (throughput) — from Horizon Redis snapshots
        Prometheus::addGauge('Queue throughput (jobs processed per minute)')
            ->name('queue_throughput_per_minute')
            ->label('queue')
            ->helpText('Jobs processed per minute per queue (from Horizon metrics)')
            ->value(function () {
                $queues = ['default', 'critical', 'high', 'low'];
                $result = [];
                try {
                    $redis  = \Illuminate\Support\Facades\Redis::connection('default');
                    $prefix = config('horizon.prefix', 'laravel_horizon:');
                    foreach ($queues as $q) {
                        // Horizon stores per-minute throughput in a sorted set
                        $throughput = $redis->hget("{$prefix}throughput", $q) ?? 0;
                        $result[] = [(int) $throughput, ['queue' => $q]];
                    }
                } catch (\Throwable) {
                    foreach ($queues as $q) {
                        $result[] = [0, ['queue' => $q]];
                    }
                }
                return $result;
            });

        // Failed jobs per queue (from Horizon)
        Prometheus::addGauge('Failed jobs per queue')
            ->name('queue_failed_per_queue')
            ->label('queue')
            ->helpText('Failed job count per queue (from failed_jobs table)')
            ->value(function () {
                try {
                    return DB::table('failed_jobs')
                        ->selectRaw('queue, COUNT(*) as cnt')
                        ->groupBy('queue')
                        ->get()
                        ->map(fn ($r) => [(int) $r->cnt, ['queue' => $r->queue]])
                        ->toArray() ?: [[0, ['queue' => 'none']]];
                } catch (\Throwable) {
                    return [[0, ['queue' => 'none']]];
                }
            });

        // Jobs currently processing (reserved)
        Prometheus::addGauge('Jobs processing now')
            ->name('queue_processing')
            ->label('queue')
            ->helpText('Jobs currently being processed (reserved) per queue')
            ->value(function () {
                $queues = ['default', 'critical', 'high', 'low'];
                $result = [];
                try {
                    $redis  = \Illuminate\Support\Facades\Redis::connection('default');
                    $prefix = config('horizon.prefix', 'laravel_horizon:');
                    foreach ($queues as $q) {
                        $reserved = (int) $redis->llen("{$prefix}queues:{$q}:reserved");
                        $result[] = [$reserved, ['queue' => $q]];
                    }
                } catch (\Throwable) {
                    foreach ($queues as $q) {
                        $result[] = [0, ['queue' => $q]];
                    }
                }
                return $result;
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
                    // Always emit all hosts so Prometheus has a complete series
                    $result[] = [$reads, ['db_host' => $host, 'db_role' => $role]];
                }
                return $result;
            });
    }

    // ── HTTP request lifecycle ────────────────────────────────────────────────

    private function httpRequests(): void
    {
        // Total requests
        Prometheus::addGauge('HTTP requests total')
            ->name('http_requests_total')
            ->helpText('Cumulative HTTP requests handled by the application')
            ->value(fn () => (int) Cache::get('metrics:http:requests_total', 0));

        // Requests by method + status group (200/400/500)
        Prometheus::addGauge('HTTP requests by method and status')
            ->name('http_requests_by_method_status')
            ->label('method')
            ->label('status_group')
            ->helpText('HTTP requests grouped by HTTP method and status class (200/400/500)')
            ->value(function () {
                $methods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];
                $groups  = ['200', '400', '500'];
                $result  = [];
                foreach ($methods as $m) {
                    foreach ($groups as $g) {
                        $count = (int) Cache::get("metrics:http:requests:{$m}:{$g}", 0);
                        if ($count > 0) {
                            $result[] = [$count, ['method' => $m, 'status_group' => $g]];
                        }
                    }
                }
                return $result ?: [[0, ['method' => 'none', 'status_group' => 'none']]];
            });

        // 4xx errors
        Prometheus::addGauge('HTTP 4xx errors total')
            ->name('http_errors_4xx_total')
            ->helpText('Cumulative 4xx (client error) responses')
            ->value(fn () => (int) Cache::get('metrics:http:errors_4xx', 0));

        // 5xx errors
        Prometheus::addGauge('HTTP 5xx errors total')
            ->name('http_errors_5xx_total')
            ->helpText('Cumulative 5xx (server error) responses')
            ->value(fn () => (int) Cache::get('metrics:http:errors_5xx', 0));

        // Average latency — computed from rolling window of last 500 samples
        Prometheus::addGauge('HTTP average latency ms')
            ->name('http_latency_avg_ms')
            ->helpText('Average HTTP response time (ms) over last ~500 requests — excludes /prometheus and /up')
            ->value(function () {
                try {
                    $redis   = \Illuminate\Support\Facades\Redis::connection('default');
                    $samples = $redis->lrange('metrics:http:latency_samples', 0, -1);
                    if (empty($samples)) return 0;
                    $sum = array_sum(array_map('intval', $samples));
                    return round($sum / count($samples), 1);
                } catch (\Throwable) {
                    return 0;
                }
            });

        // Latency histogram buckets — le label must be numeric for histogram_quantile()
        // Prometheus convention: le=50 means "requests completed in ≤50ms"
        // Must include +Inf bucket (total request count) for histogram_quantile to work
        Prometheus::addGauge('HTTP latency histogram')
            ->name('http_latency_bucket')
            ->label('le')
            ->helpText('Cumulative request count per latency bucket — use histogram_quantile() in Grafana')
            ->value(function () {
                $buckets = [50, 100, 250, 500, 1000, 2500, 5000];
                $result  = [];
                $total   = 0;
                foreach ($buckets as $b) {
                    $count = (int) Cache::get("metrics:http:duration_bucket:{$b}ms", 0);
                    $total = max($total, $count); // buckets are cumulative — highest = total
                    // le label must be a plain number string, not "50ms"
                    $result[] = [$count, ['le' => (string) $b]];
                }
                // +Inf bucket = total requests (required by histogram_quantile spec)
                $totalRequests = (int) Cache::get('metrics:http:requests_total', 0);
                $result[] = [$totalRequests, ['le' => '+Inf']];
                return $result;
            });
    }

    // ── Reconciliation ────────────────────────────────────────────────────────

    private function reconciliation(): void
    {
        // Open reconciliation cases by type
        Prometheus::addGauge('Open reconciliation cases by type')
            ->name('reconciliation_open_cases')
            ->label('case_type')
            ->helpText('Number of open reconciliation cases grouped by case type')
            ->value(function () {
                try {
                    return \App\Models\ReconciliationCase::whereIn('status', \App\Models\ReconciliationCase::OPEN_STATUSES)
                        ->selectRaw('case_type, COUNT(*) as cnt')
                        ->groupBy('case_type')
                        ->get()
                        ->map(fn ($r) => [(int) $r->cnt, ['case_type' => $r->case_type]])
                        ->toArray() ?: [[0, ['case_type' => 'none']]];
                } catch (\Throwable) {
                    return [[0, ['case_type' => 'none']]];
                }
            });

        // Open cases by severity
        Prometheus::addGauge('Open reconciliation cases by severity')
            ->name('reconciliation_open_by_severity')
            ->label('severity')
            ->helpText('Open reconciliation cases grouped by severity')
            ->value(function () {
                try {
                    return \App\Models\ReconciliationCase::whereIn('status', \App\Models\ReconciliationCase::OPEN_STATUSES)
                        ->selectRaw('severity, COUNT(*) as cnt')
                        ->groupBy('severity')
                        ->get()
                        ->map(fn ($r) => [(int) $r->cnt, ['severity' => $r->severity]])
                        ->toArray() ?: [[0, ['severity' => 'none']]];
                } catch (\Throwable) {
                    return [[0, ['severity' => 'none']]];
                }
            });

        // Total open cases (single stat)
        Prometheus::addGauge('Total open reconciliation cases')
            ->name('reconciliation_open_total')
            ->helpText('Total number of open reconciliation cases')
            ->value(function () {
                try {
                    return \App\Models\ReconciliationCase::whereIn('status', \App\Models\ReconciliationCase::OPEN_STATUSES)->count();
                } catch (\Throwable) {
                    return 0;
                }
            });

        // Reconciliation run breaks in last 24h
        Prometheus::addGauge('Reconciliation breaks last 24h')
            ->name('reconciliation_breaks_24h')
            ->label('scope')
            ->helpText('Total breaks found per reconciliation scope in the last 24 hours')
            ->value(function () {
                try {
                    return \App\Models\ReconciliationRun::where('started_at', '>=', now()->subDay())
                        ->where('status', 'completed')
                        ->selectRaw('scope, SUM(total_breaks) as breaks')
                        ->groupBy('scope')
                        ->get()
                        ->map(fn ($r) => [(int) $r->breaks, ['scope' => $r->scope]])
                        ->toArray() ?: [[0, ['scope' => 'none']]];
                } catch (\Throwable) {
                    return [[0, ['scope' => 'none']]];
                }
            });
    }

    // ── Idempotency ───────────────────────────────────────────────────────────

    private function idempotency(): void
    {
        // Replay count — how often a duplicate request was caught and served from cache
        Prometheus::addGauge('Idempotency replays total')
            ->name('idempotency_replays_total')
            ->helpText('Cumulative count of idempotent requests served from cache (duplicates caught)')
            ->value(fn () => (int) Cache::get('metrics:idempotency:replays', 0));

        // In-flight locks — requests currently being processed with a lock held
        Prometheus::addGauge('Idempotency in-flight locks')
            ->name('idempotency_in_flight')
            ->helpText('Number of idempotency locks currently held (requests in-flight)')
            ->value(function () {
                try {
                    $redis  = \Illuminate\Support\Facades\Redis::connection('default');
                    $prefix = config('cache.prefix', '');
                    // Count all active idempotency lock keys
                    $keys = $redis->keys("{$prefix}idempotency:lock:*");
                    return count($keys);
                } catch (\Throwable) {
                    return 0;
                }
            });

        // 409 conflicts — in-flight collision responses
        Prometheus::addGauge('Idempotency 409 conflicts total')
            ->name('idempotency_conflicts_total')
            ->helpText('Cumulative 409 responses from idempotency in-flight collisions')
            ->value(fn () => (int) Cache::get('metrics:idempotency:conflicts', 0));
    }
}
