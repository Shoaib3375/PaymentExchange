<?php

namespace App\Http\Middleware;

use App\Services\JurisdictionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CheckJurisdiction middleware.
 *
 * Blocks quote/order requests from restricted countries.
 *
 * Applies the check at the API layer using:
 *   1. Authenticated user's stored country (primary).
 *   2. IP-based country (secondary, if configured — requires GeoIP integration).
 *
 * Rules (09_risk_compliance.md):
 *   - Block restricted jurisdictions before transaction execution.
 *   - Never hard-code country restrictions.
 *   - Combine IP intelligence + declared country + verified residence.
 *
 * Usage: apply 'jurisdiction' middleware to quote/order routes.
 */
class CheckJurisdiction
{
    public function __construct(
        private readonly JurisdictionService $jurisdictionService,
    ) {}

    public function handle(Request $request, Closure $next, string $product = 'exchange'): Response
    {
        // Routes outside auth:sanctum (e.g. POST /quotes) use the default guard,
        // which cannot resolve a bearer token; fall back to the sanctum guard.
        $user = $request->user() ?? $request->user('sanctum');

        if (! $user) {
            return $next($request); // public routes — no check needed
        }

        $check = $this->jurisdictionService->check($user, $product);

        if (! $check['allowed']) {
            return response()->json([
                'code'    => 'JURISDICTION_BLOCKED',
                'message' => $check['reason'] ?? 'Transactions are not permitted from your country.',
            ], 403);
        }

        // Attach the jurisdiction result to the request for downstream use
        // (e.g. OrderController can read limits without re-querying)
        $request->attributes->set('jurisdiction', $check);

        return $next($request);
    }
}
