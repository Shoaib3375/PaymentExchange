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
            return $this->handleGuest($request, $next, $product);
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

    /**
     * Guest (no account) check: only the allow/deny country rules apply.
     * kyc_level_required and the rule's amount limits are deliberately ignored;
     * the guest USD cap (GuestLimitService) replaces them.
     *
     * The country comes from a CDN/proxy header and is trusted only when
     * exchange.trust_country_header is true (the header is forgeable otherwise).
     * An unknown country follows exchange.guest_unknown_country_policy.
     */
    private function handleGuest(Request $request, Closure $next, string $product): Response
    {
        $country = null;
        if (config('exchange.trust_country_header')) {
            $raw = strtoupper(trim((string) $request->header((string) config('exchange.guest_country_header', 'CF-IPCountry'))));
            if (preg_match('/^[A-Z]{2}$/', $raw) && ! in_array($raw, ['XX', 'T1'], true)) {
                $country = $raw;
            }
        }

        if ($country === null) {
            if (config('exchange.guest_unknown_country_policy', 'allow') === 'deny') {
                return response()->json([
                    'code'    => 'JURISDICTION_BLOCKED',
                    'message' => 'We could not determine your country. Please sign in to continue.',
                ], 403);
            }

            return $next($request);
        }

        $check = $this->jurisdictionService->checkCountry($country, $product);
        if (! $check['allowed']) {
            return response()->json([
                'code'    => 'JURISDICTION_BLOCKED',
                'message' => $check['reason'] ?? 'Transactions are not permitted from your country.',
            ], 403);
        }

        $request->attributes->set('guest_country', $country);
        $request->attributes->set('jurisdiction', $check);

        return $next($request);
    }
}
