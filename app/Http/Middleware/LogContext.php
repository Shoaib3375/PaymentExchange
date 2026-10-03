<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Injects structured context into every log line for the current request.
 *
 * Works alongside RequestId middleware (must run after it).
 *
 * Fields added:
 *   service      — always "exchange-api"
 *   environment  — app()->environment()
 *   release      — APP_VERSION env var (set in CI/CD)
 *   user_id      — authenticated user's integer ID (null for guests)
 *   request_id   — already set by RequestId middleware
 */
class LogContext
{
    public function handle(Request $request, Closure $next): Response
    {
        Log::withContext([
            'service'     => 'exchange-api',
            'environment' => app()->environment(),
            'release'     => config('app.version', env('APP_VERSION', 'unknown')),
            'user_id'     => auth()->id(),
        ]);

        return $next($request);
    }
}
