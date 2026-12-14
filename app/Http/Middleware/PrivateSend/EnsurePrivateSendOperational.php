<?php

declare(strict_types=1);

namespace App\Http\Middleware\PrivateSend;

use App\Domain\PrivateSend\PrivateSendReadiness;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Layer 3 of the production guard (proposal 6.4): outside production the product runs as configured. In production
 * it answers 503 unless the readiness checklist passes. The answer is cached for 30 seconds.
 */
class EnsurePrivateSendOperational
{
    public function __construct(private readonly PrivateSendReadiness $readiness) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (app()->environment('production')) {
            $ok = Cache::remember('private_send:operational', 30, fn (): bool => $this->readiness->productionAllowed());
            if ($ok !== true) {
                return response()->json([
                    'code' => 'PRIVATE_SEND_UNAVAILABLE',
                    'message' => 'Private send is not available.',
                    'request_id' => $request->header('X-Request-ID'),
                ], 503);
            }
        }

        return $next($request);
    }
}
