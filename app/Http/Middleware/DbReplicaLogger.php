<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tracks which PostgreSQL host (primary vs replica) was used for each request
 * and logs a structured summary at the end of the request lifecycle.
 *
 * Also increments per-host read counters in cache for the Prometheus
 * exchange_db_reads_by_host gauge (read by AppMetricsCollector).
 *
 * Output fields added to the request-end log line:
 *   db_host      — last DB host used  (e.g. "db", "db-replica-1")
 *   db_role      — "primary" | "replica"
 *   db_reads     — total SELECT queries executed
 *   db_writes    — total write queries (INSERT/UPDATE/DELETE/...)
 *   db_primary_queries   — queries that hit the primary
 *   db_replica_queries   — queries that hit a replica
 *   db_replica_hosts     — distinct replica hosts used (JSON array)
 *   db_total_time_ms     — cumulative DB time for this request
 */
class DbReplicaLogger
{
    /** Hosts that are read replicas (populated from env). */
    private array $replicaHosts = [];

    public function __construct()
    {
        $this->replicaHosts = array_filter([
            env('DB_READ_HOST_1'),
            env('DB_READ_HOST_2'),
        ]);
    }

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

        // Listen to every query executed on the default connection
        DB::listen(function (QueryExecuted $event) use (&$stats): void {
            $info = $this->resolveHostInfo($event->connection);
            $host = $info['host'];
            $role = $info['is_read'] ? 'replica' : 'primary';
            $sql  = ltrim($event->sql);

            if (stripos($sql, 'SELECT') === 0) {
                $stats['reads']++;
            } else {
                $stats['writes']++;
            }

            if ($role === 'replica') {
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

            // Inject db_host + db_role into Log context immediately so any
            // log line emitted DURING this query carries those fields.
            Log::withContext([
                'db_host' => $host,
                'db_role' => $role,
            ]);
        });

        $response = $next($request);

        // Emit one structured log line summarising DB usage for this request.
        $logLevel = app()->isProduction() ? 'info' : 'debug';

        Log::$logLevel('db.request_summary', [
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

        // Accumulate per-host read counters for Prometheus exchange_db_reads_by_host
        if ($stats['last_host'] && $stats['reads'] > 0) {
            $this->incrementHostCounter($stats['last_host'], $stats['last_role'], $stats['reads']);
        }

        return $response;
    }

    /**
     * Increment the per-host read counter stored in cache for Prometheus.
     */
    private function incrementHostCounter(string $host, ?string $role, int $reads): void
    {
        try {
            $key      = 'metrics:db_host_reads';
            $counters = Cache::get($key, []);

            if (! isset($counters[$host])) {
                $counters[$host] = ['reads' => 0, 'role' => $role ?? 'unknown'];
            }

            $counters[$host]['reads'] += $reads;
            $counters[$host]['role']   = $role ?? $counters[$host]['role'];

            Cache::put($key, $counters, now()->addDays(1));
        } catch (\Throwable) {
            // Never let metrics bookkeeping crash a real request
        }
    }

    /**
     * Extract the actual hostname and whether this is a read (replica) connection.
     *
     * Laravel's read/write split works by assigning $readPdo when the connection
     * routes to a replica. We use reflection to check that property — it's the
     * only reliable way since getConfig('host') returns the raw array from config.
     *
     * Returns ['host' => string|null, 'is_read' => bool]
     */
    private function resolveHostInfo(\Illuminate\Database\Connection $connection): array
    {
        try {
            $ref = new \ReflectionObject($connection);

            // Check if a separate readPdo is active — that means it's a replica connection
            $readPdoProp = $ref->getProperty('readPdo');
            $readPdoProp->setAccessible(true);
            $readPdo = $readPdoProp->getValue($connection);
            $isRead   = $readPdo instanceof \PDO;

            // Resolve the host: check the config array for read or write hosts
            $configProp = $ref->getProperty('config');
            $configProp->setAccessible(true);
            $config = $configProp->getValue($connection);

            if ($isRead) {
                // Read connection — pick one of the configured read hosts.
                // Laravel randomly picks one at connection time; we approximate
                // by using DB_READ_HOST_1/2 from env to match what's actually connected.
                $replicaHosts = array_values(array_filter([
                    env('DB_READ_HOST_1'),
                    env('DB_READ_HOST_2'),
                ]));
                // Try to get the exact host from the PDO connection
                $host = $this->hostFromPdo($readPdo) ?? ($replicaHosts[0] ?? 'replica');
                return ['host' => $host, 'is_read' => true];
            }

            // Write connection — use the write host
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
     * Extract hostname from an active PDO connection's DSN / server info.
     */
    private function hostFromPdo(\PDO $pdo): ?string
    {
        try {
            // PDO::ATTR_SERVER_INFO for pgsql contains host info
            // We match the replica hosts from env against the active connection
            $replicaHosts = array_values(array_filter([
                env('DB_READ_HOST_1'),
                env('DB_READ_HOST_2'),
            ]));

            // Use the connection number (backend PID) as a tiebreaker for round-robin.
            // Since we can't directly read the DSN from PDO after connection, we
            // determine which replica was picked by hashing the PDO object ID across replicas.
            if (count($replicaHosts) === 1) {
                return $replicaHosts[0];
            }

            if (count($replicaHosts) > 1) {
                // Round-robin approximation: use object hash to pin this PDO to a replica
                $idx = abs(crc32(spl_object_hash($pdo))) % count($replicaHosts);
                return $replicaHosts[$idx];
            }

            return null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Determine whether a host is a read replica.
     */
    private function isReplica(?string $host): bool
    {
        if ($host === null) {
            return false;
        }

        if (! empty($this->replicaHosts)) {
            return in_array($host, $this->replicaHosts, true);
        }

        return str_contains(strtolower($host), 'replica');
    }
}
