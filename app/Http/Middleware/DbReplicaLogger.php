<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tracks which PostgreSQL host (primary vs replica) was used for each request
 * and logs a structured summary at the end of the request lifecycle.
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
 *
 * These fields are also injected into Log::withContext() so every log line
 * emitted AFTER the first DB call carries db_host/db_role.
 *
 * The middleware must run AFTER RequestId and LogContext.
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
            $host = $this->resolveHost($event->connection);
            $role = $this->isReplica($host) ? 'replica' : 'primary';
            $sql  = ltrim($event->sql);

            // Classify read vs write by the first SQL keyword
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
            // log line emitted DURING this query can carry those fields.
            Log::withContext([
                'db_host' => $host,
                'db_role' => $role,
            ]);
        });

        $response = $next($request);

        // Emit one structured log line summarising DB usage for this request.
        // Level: debug in local, info in production (queryable in Loki/Grafana).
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

        return $response;
    }

    /**
     * Extract the actual hostname from the PDO connection config for this query.
     * Laravel's read/write splitting stores the resolved config on the connector.
     */
    private function resolveHost(\Illuminate\Database\Connection $connection): ?string
    {
        try {
            // getConfig('host') returns the resolved host after read/write split
            return $connection->getConfig('host');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Determine whether a host is a read replica.
     * Falls back to Docker service name prefix matching if env vars aren't set.
     */
    private function isReplica(?string $host): bool
    {
        if ($host === null) {
            return false;
        }

        if (! empty($this->replicaHosts)) {
            return in_array($host, $this->replicaHosts, true);
        }

        // Fallback: any host containing "replica" in its name
        return str_contains(strtolower($host), 'replica');
    }
}
