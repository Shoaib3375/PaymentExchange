<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * RequestMetrics — lightweight HTTP request lifecycle tracking for Prometheus.
 *
 * Increments atomic Redis counters on every request:
 *   metrics:http:requests_total          — total requests
 *   metrics:http:requests:{method}:{status_group}  — by method + status group (2xx/4xx/5xx)
 *   metrics:http:errors_4xx              — total 4xx responses
 *   metrics:http:errors_5xx              — total 5xx responses
 *   metrics:http:duration_sum_ms         — sum of all response times (for avg latency)
 *   metrics:http:duration_bucket:{n}ms   — latency histogram buckets (50/100/250/500/1000/2500ms)
 *
 * AppMetricsCollector reads these counters at scrape time to expose
 * app_http_requests_total, app_http_error_rate, app_http_latency_avg_ms.
 *
 * Design: uses Cache::increment() (atomic Redis INCR) — no read-modify-write race.
 * All errors are swallowed to never impact real requests.
 */
class RequestMetrics
{
    /** Histogram bucket boundaries in milliseconds */
    private const BUCKETS = [50, 100, 250, 500, 1000, 2500, 5000];

    /** Rolling window for latency tracking (seconds) */
    private const WINDOW_SECONDS = 300; // 5 minutes

    /** Skip these paths — they skew latency and are internal */
    private const SKIP_PATHS = ['/prometheus', '/up', '/health'];

    public function handle(Request $request, Closure $next): Response
    {
        // Skip internal/monitoring endpoints — they skew avg latency
        $path = $request->path();
        foreach (self::SKIP_PATHS as $skip) {
            if (str_contains('/' . $path, $skip)) {
                return $next($request);
            }
        }

        $startMs = (int) round(microtime(true) * 1000);

        $response = $next($request);

        try {
            $durationMs   = (int) round(microtime(true) * 1000) - $startMs;
            $status       = $response->getStatusCode();
            $method       = strtoupper($request->method());
            $statusGroup  = (string) (intdiv($status, 100) * 100); // 200, 400, 500

            Cache::increment('metrics:http:requests_total');
            Cache::increment("metrics:http:requests:{$method}:{$statusGroup}");

            // Rolling window latency — store last N samples in a Redis list
            // so avg is always "recent" not "since server start"
            $listKey = 'metrics:http:latency_samples';
            $redis   = \Illuminate\Support\Facades\Redis::connection('default');
            $redis->rpush($listKey, $durationMs);
            // Keep only the last 500 samples (rolling window ~5 min at normal traffic)
            $redis->ltrim($listKey, -500, -1);

            Cache::increment('metrics:http:duration_sum_ms', $durationMs);

            if ($status >= 400 && $status < 500) {
                Cache::increment('metrics:http:errors_4xx');
            } elseif ($status >= 500) {
                Cache::increment('metrics:http:errors_5xx');
            }

            // Latency histogram — increment every bucket >= duration
            foreach (self::BUCKETS as $bucket) {
                if ($durationMs <= $bucket) {
                    Cache::increment("metrics:http:duration_bucket:{$bucket}ms");
                }
            }
        } catch (\Throwable) {
            // Never let metrics crash a real request
        }

        return $response;
    }
}
