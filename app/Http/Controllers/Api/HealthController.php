<?php

namespace App\Http\Controllers\Api;

use App\Models\LiquidityProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * GET /api/v1/health — deep readiness check.
 *
 * Returns HTTP 200 when all critical checks pass, 503 otherwise.
 * Designed for load-balancer / container orchestrator readiness probes.
 *
 * Separate from GET /up (liveness) — liveness only checks if PHP boots,
 * readiness checks whether this instance can safely process exchanges.
 *
 * Provider health is read from the DB circuit-breaker state (cached by
 * SyncProviderStatuses) — we do NOT make live provider API calls here to
 * avoid amplifying traffic on every health poll.
 */
class HealthController
{
    private const CRITICAL_CHECKS = ['database', 'redis'];

    public function __invoke(): JsonResponse
    {
        $checks  = [];
        $healthy = true;

        // ── Database ──────────────────────────────────────────────────────────
        $checks['database'] = $this->checkDatabase();
        if ($checks['database']['status'] !== 'ok') $healthy = false;

        // ── Redis ─────────────────────────────────────────────────────────────
        $checks['redis'] = $this->checkRedis();
        if ($checks['redis']['status'] !== 'ok') $healthy = false;

        // ── Queue ─────────────────────────────────────────────────────────────
        $checks['queue'] = $this->checkQueue();
        // Queue degraded is a warning, not critical for readiness

        // ── Providers (circuit-breaker state from DB) ─────────────────────────
        $checks['providers'] = $this->checkProviders();

        $status = $healthy ? 200 : 503;

        return response()->json([
            'status'      => $healthy ? 'ok' : 'degraded',
            'service'     => 'exchange-api',
            'environment' => app()->environment(),
            'release'     => env('APP_VERSION', 'unknown'),
            'timestamp'   => now()->toIso8601String(),
            'checks'      => $checks,
        ], $status);
    }

    // ── Individual checks ─────────────────────────────────────────────────────

    private function checkDatabase(): array
    {
        $start = microtime(true);
        try {
            DB::select('SELECT 1');
            return [
                'status'     => 'ok',
                'latency_ms' => round((microtime(true) - $start) * 1000, 1),
            ];
        } catch (Throwable $e) {
            return ['status' => 'error', 'error' => $e->getMessage()];
        }
    }

    private function checkRedis(): array
    {
        $start = microtime(true);
        try {
            Cache::store('redis')->put('_healthcheck', now()->timestamp, 10);
            return [
                'status'     => 'ok',
                'latency_ms' => round((microtime(true) - $start) * 1000, 1),
            ];
        } catch (Throwable $e) {
            return ['status' => 'error', 'error' => $e->getMessage()];
        }
    }

    private function checkQueue(): array
    {
        try {
            $failed = DB::table('failed_jobs')->count();
            // Check if default queue has a reasonable backlog
            // Queue::size() is available on Redis/database drivers
            $backlog = method_exists(Queue::getFacadeRoot(), 'size')
                ? Queue::size()
                : null;

            $status = $failed > 50 ? 'degraded' : 'ok';

            return array_filter([
                'status'  => $status,
                'failed'  => $failed,
                'backlog' => $backlog,
            ], fn($v) => $v !== null);
        } catch (Throwable $e) {
            return ['status' => 'unknown', 'error' => $e->getMessage()];
        }
    }

    private function checkProviders(): array
    {
        try {
            $providers = LiquidityProvider::select([
                'identifier', 'active', 'circuit_open', 'degraded',
                'consecutive_failures', 'circuit_open_until',
            ])->get();

            $result = [];
            foreach ($providers as $p) {
                if ($p->circuit_open && $p->circuit_open_until && $p->circuit_open_until->isPast()) {
                    $providerStatus = 'ok'; // auto-reset window passed
                } elseif ($p->circuit_open) {
                    $providerStatus = 'circuit_open';
                } elseif ($p->degraded) {
                    $providerStatus = 'degraded';
                } elseif (! $p->active) {
                    $providerStatus = 'inactive';
                } else {
                    $providerStatus = 'ok';
                }

                $result[$p->identifier] = array_filter([
                    'status'   => $providerStatus,
                    'failures' => $p->consecutive_failures > 0 ? $p->consecutive_failures : null,
                    'open_until' => $p->circuit_open ? $p->circuit_open_until?->toIso8601String() : null,
                ], fn($v) => $v !== null);
            }

            return $result;
        } catch (Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }
}
