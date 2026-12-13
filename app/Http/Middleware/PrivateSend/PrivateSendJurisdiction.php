<?php

declare(strict_types=1);

namespace App\Http\Middleware\PrivateSend;

use App\Domain\PrivateSend\JurisdictionDecision;
use App\Domain\PrivateSend\Models\PrivateSendQuote;
use App\Domain\PrivateSend\PrivateSendJurisdictionPolicy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Strict jurisdiction check (no row = deny). Puts the decision on the request for the controller.
 * The asset comes from the body (quote) or from the quote row (create). When no asset can be determined the
 * request continues without a decision and the controller fails closed.
 */
class PrivateSendJurisdiction
{
    public const ATTRIBUTE = 'private_send.jurisdiction';

    public function __construct(private readonly PrivateSendJurisdictionPolicy $policy) {}

    public function handle(Request $request, Closure $next): Response
    {
        $asset = $this->assetFor($request);
        if ($asset === null) {
            return $next($request);
        }

        $user = $request->user('sanctum');
        $decision = $user !== null ? $this->policy->forUser($user, $asset) : $this->policy->forGuest($request, $asset);
        if (! $decision->allowed) {
            return response()->json([
                'code' => 'JURISDICTION_BLOCKED',
                'message' => 'Private send is not available in your region.',
                'request_id' => $request->header('X-Request-ID'),
            ], 403);
        }
        $request->attributes->set(self::ATTRIBUTE, $decision);

        return $next($request);
    }

    public static function decisionFrom(Request $request): ?JurisdictionDecision
    {
        $decision = $request->attributes->get(self::ATTRIBUTE);

        return $decision instanceof JurisdictionDecision ? $decision : null;
    }

    private function assetFor(Request $request): ?string
    {
        $asset = $request->input('asset');
        if (is_string($asset) && $asset !== '') {
            return strtoupper(substr($asset, 0, 32));
        }
        $quoteId = $request->input('quote_id');
        if (is_string($quoteId) && preg_match('/\A[0-9a-fA-F-]{36}\z/', $quoteId) === 1) {
            $code = PrivateSendQuote::query()->where('uuid', $quoteId)->value('asset_code');

            return is_string($code) ? $code : null;
        }

        return null;
    }
}
