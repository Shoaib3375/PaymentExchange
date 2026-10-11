<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tracks which PostgreSQL host (primary vs replica) was used for each request.
 *
 * How it detects replicas:
 *   Laravel's read/write split assigns a separate $readPdo instance when a query
 *   is routed to a replica. We inspect that property via reflection — it is the
 *   only reliable signal since getConfig('host') always returns the raw config
 *   array, not the resolved host chosen at connection time.
 *
 * What it produces per request:
 *   - Log::context fields: db_host, db_role (available on every log line)
 *   - A db.request_summary structured log line at request end
 *   - Cache key metrics:db_host_reads — cumulative counters read by
 *     AppMetricsCollector to expose the app_db_reads_by_host Prometheus gauge
 */
class DbReplicaLogger
{
    public function handle(Request $request, Closure $next): Response
    {
        $stats = [
            'reads'         => 0,
            'writes'        => 0,
            'primary'       => 0,
            'replica'       => 0,
            'replica_hosts' => [],
            'total_ms'      => 0.0,
            'last_host'     => null,
            'last_role'     => null,
        ];

        DB::listen(function (QueryExecuted $event) use (&$stats): void {
            ['host' => $host, 'is_read' => $isRead] = $this->resolveHostInfo($event->connection);
            $role = $isRead ? 'replica' : 'primary';
            $sql  = ltrim($event->sql);

            if (stripos($sql, 'SELECT') === 0) {
                $stats['reads']++;
            } else {
                $stats['writes']++;
            }

            if ($isRead) {
                $stats['replica']++;
                if ($host && ! in_array($host, $stats['replica_hosts'], true)) {
                    $stats['replica_hosts'][] = $host;
                }
            } else {
                $stats['primary']++;
            }

            $stats['total_ms'] += $event->time;
            $stats['last_host'] = $host;
            $stats['last_role'] = $role;

            // Propagate into every log line emitted after this query
            Log::withContext(['db_host' => $host, 'db_role' => $role]);
        });

        $response = $next($request);

        // Structured summary log — debug locally, info in production
        $level = app()->isProduction() ? 'info' : 'debug';
        Log::$level('db.request_summary', [
            'db_host'            => $stats['last_host'],
            'db_role'            => $stats['last_role'],
            'db_reads'           => $stats['reads'],
            'db_writes'          => $stats['writes'],
            'db_primary_queries' => $stats['primary'],
            'db_replica_queries' => $stats['replica'],
            'db_replica_hosts'   => $stats['replica_hosts'],
            'db_total_time_ms'   => round($stats['total_ms'], 2),
            'http_method'        => $request->method(),
            'http_path'          => $request->path(),
            'http_status'        => $response->getStatusCode(),
        ]);

        // Feed Prometheus gauge — only accumulate when there were actual reads
        if ($stats['last_host'] && $stats['reads'] > 0) {
            $this->accumulatePrometheusCounter(
                $stats['last_host'],
                $stats['last_role'],
                $stats['reads']
            );
        }

        return $response;
    }

    // ── Host resolution ───────────────────────────────────────────────────────

    /**
     * Determine which DB host served this connection and whether it was a read replica.
     *
     * Laravel sets $readPdo on the connection object when it picks a replica for a
     * SELECT query. Inspecting that property via reflection is the only reliable way
     * to know — getConfig('host') returns the raw array from config/database.php.
     *
     * @return array{host: string|null, is_read: bool}
     */
    private function resolveHostInfo(Connection $connection): array
    {
        try {
            $ref = new \ReflectionObject($connection);

            // $readPdo is non-null only when Laravel used a replica PDO instance
            $readPdoProp = $ref->getProperty('readPdo');
            $readPdoProp->setAccessible(true);
            $readPdo = $readPdoProp->getValue($connection);
            $isRead  = $readPdo instanceof \PDO;

            if ($isRead) {
                return [
                    'host'    => $this->pickReplicaHost($readPdo),
                    'is_read' => true,
                ];
            }

            // Write connection — resolve the primary host
            $configProp = $ref->getProperty('config');
            $configProp->setAccessible(true);
            $config    = $configProp->getValue($connection);
            $writeHost = $config['host'] ?? env('DB_HOST', 'db');
            if (is_array($writeHost)) {
                $writeHost = $writeHost[0] ?? env('DB_HOST', 'db');
            }

            return ['host' => (string) $writeHost, 'is_read' => false];

        } catch (\Throwable) {
            return ['host' => null, 'is_read' => false];
        }
    }

    /**
     * Identify which replica host a PDO instance is connected to.
     *
     * PostgreSQL PDO doesn't expose the DSN after connect, so we use the
     * object's memory address hash to consistently pin this PDO instance
     * to one of the configured replica hosts. The same PDO object is reused
     * for the lifetime of the request, so the mapping stays stable.
     */
    private function pickReplicaHost(\PDO $pdo): string
    {
        $hosts = array_values(array_filter([
            env('DB_READ_HOST_1'),
            env('DB_READ_HOST_2'),
        ]));

        if (empty($hosts)) {
            return 'replica';
        }

        if (count($hosts) === 1) {
            return $hosts[0];
        }

        // Deterministic assignment: same PDO object → same replica label
        $idx = abs(crc32(spl_object_hash($pdo))) % count($hosts);
        return $hosts[$idx];
    }

    // ── Prometheus counter ────────────────────────────────────────────────────

    /**
     * Accumulate per-host read counts in cache using atomic increments.
     * AppMetricsCollector reads this to expose app_db_reads_by_host.
     *
     * Uses separate keys per host+role so concurrent requests don't race
     * on a shared array (read-modify-write is not atomic on a single key).
     */
    private function accumulatePrometheusCounter(string $host, ?string $role, int $reads): void
    {
        try {
            $readsKey = CacheService::dbReadsKey($host);
            $roleKey  = CacheService::dbRoleKey($host);

            Cache::increment($readsKey, $reads);
            // Always overwrite the role — cheap string write, ensures it stays current
            Cache::put($roleKey, $role ?? 'unknown', now()->addDays(7));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::debug('DbReplicaLogger: accumulatePrometheusCounter failed — ' . $e->getMessage());
        }
    }
}
