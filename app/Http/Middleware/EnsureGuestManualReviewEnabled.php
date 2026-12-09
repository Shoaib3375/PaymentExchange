<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\OrderManualReviewService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Admin guest manual-review API answers 503 while GUEST_MANUAL_REVIEW_ENABLED is false (default). */
class EnsureGuestManualReviewEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! OrderManualReviewService::enabled()) {
            return response()->json([
                'code' => 'GUEST_MANUAL_REVIEW_DISABLED',
                'message' => 'Guest manual review is not enabled.',
            ], 503);
        }

        return $next($request);
    }
}
