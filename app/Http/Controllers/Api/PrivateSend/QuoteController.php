<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PrivateSend;

use App\Domain\PrivateSend\Exceptions\PrivateSendRequestException;
use App\Domain\PrivateSend\PrivateSendQuoteService;
use App\Http\Middleware\PrivateSend\PrivateSendJurisdiction;
use App\Http\Requests\PrivateSend\QuoteRequest;
use App\Http\Resources\PrivateSend\QuoteResource;
use Illuminate\Http\JsonResponse;

class QuoteController extends PrivateSendController
{
    public function __construct(private readonly PrivateSendQuoteService $quotes) {}

    public function store(QuoteRequest $request): JsonResponse
    {
        return $this->guarded($request, function () use ($request): JsonResponse {
            // Fail closed: the jurisdiction middleware must have produced an allow decision.
            $decision = PrivateSendJurisdiction::decisionFrom($request);
            if ($decision === null) {
                throw new PrivateSendRequestException('JURISDICTION_BLOCKED', 'Private send is not available in your region.', 403);
            }

            $result = $this->quotes->create(
                (string) $request->validated('asset'),
                (string) $request->validated('network'),
                (string) $request->validated('receive_amount'),
                $request->user('sanctum'),
                $decision->country,
                $decision->ruleRef,
                $request->ip(),
            );

            return response()->json((new QuoteResource($result['quote'], $result['access_token']))->resolve(), 201);
        });
    }
}
