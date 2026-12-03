<?php

declare(strict_types=1);

namespace App\Http\Middleware\Investigation;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** FE-M11.1: feature flag gate. 503 while fintech.investigation.enabled is false (default). */
class EnsureInvestigationEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('fintech.investigation.enabled', false)) {
            return response()->json([
                'code'    => 'INVESTIGATION_API_DISABLED',
                'message' => 'The investigation API is not enabled.',
            ], 503);
        }

        return $next($request);
    }
}
