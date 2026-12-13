<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PrivateSend;

use App\Domain\PrivateSend\Exceptions\PrivateSendException;
use App\Domain\PrivateSend\Exceptions\PrivateSendRequestException;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Shared error rendering: a stable code, a generic message and the request id. Never an address or provider text. */
abstract class PrivateSendController
{
    protected function guarded(Request $request, Closure $action): JsonResponse
    {
        try {
            return $action();
        } catch (PrivateSendException $e) {
            return $this->error($request, $e);
        }
    }

    protected function error(Request $request, PrivateSendException $e): JsonResponse
    {
        $body = ['code' => $e->errorCode, 'message' => $e->getMessage(), 'request_id' => $request->header('X-Request-ID')];
        if ($e instanceof PrivateSendRequestException) {
            $body = array_merge($e->details, $body);
        }

        return response()->json($body, $e->httpStatus);
    }

    protected function notFound(Request $request): JsonResponse
    {
        return response()->json(['code' => 'NOT_FOUND', 'message' => 'Not found.', 'request_id' => $request->header('X-Request-ID')], 404);
    }
}
