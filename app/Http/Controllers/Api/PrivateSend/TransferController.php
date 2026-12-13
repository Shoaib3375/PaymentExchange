<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\PrivateSend;

use App\Domain\PrivateSend\Dto\CreateTransferInput;
use App\Domain\PrivateSend\Exceptions\PrivateSendRequestException;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\PrivateSendTransferService;
use App\Http\Middleware\PrivateSend\PrivateSendJurisdiction;
use App\Http\Requests\PrivateSend\CreateTransferRequest;
use App\Http\Resources\PrivateSend\TransferResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TransferController extends PrivateSendController
{
    public function __construct(private readonly PrivateSendTransferService $transfers) {}

    public function store(CreateTransferRequest $request): JsonResponse
    {
        return $this->guarded($request, function () use ($request): JsonResponse {
            $quoteUuid = (string) $request->validated('quote_id');
            $user = $request->user('sanctum');
            $token = $request->header('X-Guest-Token');

            // Ownership first: a wrong owner gets the same 404 as an unknown quote.
            if ($this->transfers->findOwnedQuote($quoteUuid, $user, is_string($token) ? $token : null) === null) {
                return $this->notFound($request);
            }
            // Fail closed: the jurisdiction middleware must have produced an allow decision.
            $decision = PrivateSendJurisdiction::decisionFrom($request);
            if ($decision === null) {
                throw new PrivateSendRequestException('JURISDICTION_BLOCKED', 'Private send is not available in your region.', 403);
            }

            $outcome = $this->transfers->create(new CreateTransferInput(
                quoteUuid: $quoteUuid,
                recipientAddress: (string) $request->validated('recipient_address'),
                recipientExtraId: $request->validated('recipient_extra_id'),
                refundAddress: $request->validated('refund_address'),
                refundExtraId: $request->validated('refund_extra_id'),
                acknowledgeFee: (bool) $request->validated('acknowledge_fee', false),
                user: $user,
                guestToken: is_string($token) ? $token : null,
                country: $decision->country,
                jurisdictionRef: $decision->ruleRef,
                ip: $request->ip(),
            ));

            return response()->json((new TransferResource($outcome->transfer))->resolve(), $outcome->httpStatus);
        });
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        $token = $request->header('X-Guest-Token');
        $transfer = $this->transfers->findOwnedTransfer($uuid, $request->user('sanctum'), is_string($token) ? $token : null);
        if ($transfer === null) {
            return $this->notFound($request);
        }

        return response()->json((new TransferResource($transfer))->resolve());
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user('sanctum');
        if ($user === null) {
            return response()->json(['code' => 'UNAUTHENTICATED', 'message' => 'Authentication required.', 'request_id' => $request->header('X-Request-ID')], 401);
        }

        $page = PrivateSendTransfer::query()->where('user_id', $user->id)->orderByDesc('id')->cursorPaginate(20);

        return response()->json([
            'data' => collect($page->items())->map(fn ($t) => (new TransferResource($t))->resolve())->all(),
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }
}
