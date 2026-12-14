<?php

declare(strict_types=1);

namespace App\Http\Middleware\PrivateSend;

use App\Domain\PrivateSend\PrivateSendFlags;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Kill switch for new quotes and creates, plus the guest gate. Reads of existing transfers do not use this
 * middleware, so customers can still see their transfers while creation is off.
 */
class EnsurePrivateSendCreateEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! PrivateSendFlags::createEnabled()) {
            return $this->refuse($request, 'PRIVATE_SEND_DISABLED', 'Private send is paused. Try again later.', 503);
        }
        if ($request->user('sanctum') === null && ! PrivateSendFlags::guestsEnabled()) {
            return $this->refuse($request, 'PRIVATE_SEND_GUESTS_DISABLED', 'Sign in to use private send.', 403);
        }

        return $next($request);
    }

    private function refuse(Request $request, string $code, string $message, int $status): Response
    {
        return response()->json(['code' => $code, 'message' => $message, 'request_id' => $request->header('X-Request-ID')], $status);
    }
}
