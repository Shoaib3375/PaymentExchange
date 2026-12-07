<?php

namespace App\Http\Controllers\Api\Guest;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Services\OrderManualReviewService;
use App\Models\Quote;
use App\Services\GuestLimitService;
use App\Services\OrderService;
use App\Services\QuoteService;
use App\Services\SettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Guest LIVE orders: no account, no token, no KYC.
 *
 *   POST /v1/guest/orders                 create from an ownerless (guest) quote
 *   GET  /v1/guest/orders/{order}         status (header X-Guest-Token)
 *   POST /v1/guest/orders/{order}/cancel  cancel while awaiting deposit (X-Guest-Token)
 *
 * Authorization model:
 *   - Creating: possession of the unguessable, short-lived, single-use quote UUID.
 *     Quotes owned by a user are rejected (404), so a logged-in user's quote can
 *     never be consumed here.
 *   - Reading/cancelling: the per-order guest token returned once on creation.
 *     Only its sha256 is stored. A missing/wrong token is indistinguishable from
 *     an unknown order (identical 404). There is no listing endpoint.
 *
 * The order goes through the normal live path (selected provider on the quote,
 * revalidation, ProvisionDepositAddress). No silent provider switching.
 */
class GuestOrderController extends Controller
{
    public function __construct(
        private readonly QuoteService $quoteService,
        private readonly OrderService $orderService,
        private readonly GuestLimitService $limits,
    ) {}

    public function store(Request $request): JsonResponse
    {
        if (! SettingService::get('guest_exchange_enabled', true)) {
            return response()->json([
                'code'    => 'GUEST_DISABLED',
                'message' => 'Guest exchange is currently disabled.',
            ], 403);
        }

        $data = $request->validate([
            'quote_id'            => ['required', 'uuid'],
            'destination_address' => ['required', 'string', 'max:200'],
            'destination_memo'    => ['nullable', 'string', 'max:100'],
            'refund_address'      => ['nullable', 'string', 'max:200'],
            'email'               => ['nullable', 'email:rfc', 'max:190'],
        ]);

        $quote = Quote::where('uuid', $data['quote_id'])->first();
        if (! $quote || $quote->user_id !== null) {
            return $this->notFound();
        }

        $quote->loadMissing(['sellCurrency', 'buyCurrency']);

        if (($quote->sellCurrency?->source ?? 'classic') !== 'live'
            || ($quote->buyCurrency?->source ?? 'classic') !== 'live'
            || ! $quote->selected_provider_id) {
            return response()->json([
                'code'    => 'GUEST_NOT_AVAILABLE',
                'message' => 'Guest checkout is only available for live exchange pairs.',
            ], 422);
        }

        if (Order::where('quote_id', $quote->id)->exists()) {
            return response()->json([
                'code'    => 'ORDER_EXISTS',
                'message' => 'An order already exists for this quote.',
            ], 409);
        }

        // ── Guest USD cap (replaces KYC / per-transaction limits) ────────────
        $provider  = LiquidityProvider::find($quote->selected_provider_id);
        $limit     = $this->limits->limitUsd($provider);
        $amountUsd = $this->limits->amountUsd($quote);

        if ($amountUsd === null) {
            return response()->json([
                'code'    => 'GUEST_LIMIT_UNVERIFIABLE',
                'message' => 'We could not verify the value of this amount. Please try again or create an account.',
            ], 422);
        }
        if (bccomp($amountUsd, $limit, 2) > 0) {
            $shown = rtrim(rtrim(number_format((float) $limit, 2, '.', ''), '0'), '.');

            return response()->json([
                'code'       => 'GUEST_LIMIT_EXCEEDED',
                'message'    => "Amounts above \${$shown} need verification. Create an account or reduce the amount.",
                'limit_usd'  => $limit,
                'amount_usd' => $amountUsd,
            ], 422);
        }

        // ── Accept + create (existing live path) ─────────────────────────────
        // If acceptance succeeds but creation fails on expiry / rate change the
        // quote stays accepted; the client must request a fresh quote.
        try {
            $this->quoteService->acceptQuote(null, $quote);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'code'    => $this->quoteErrorCode($e->getMessage()),
                'message' => $e->getMessage(),
            ], 422);
        }

        $token = Str::random(40);

        try {
            $order = $this->orderService->createFromQuote(null, $quote->fresh(), [
                'destination_address'  => $data['destination_address'],
                'destination_memo'     => $data['destination_memo'] ?? null,
                'refund_address'       => $data['refund_address'] ?? null,
                'guest_email'          => $data['email'] ?? null,
                'guest_token_hash'     => hash('sha256', $token),
                'created_from_ip'      => $request->ip(),
                'created_from_country' => $request->attributes->get('guest_country'),
                // Server-derived: a client-supplied key is ignored.
                'idempotency_key'      => 'guest-' . $quote->uuid,
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'code'    => $this->orderErrorCode($e->getMessage()),
                'message' => $e->getMessage(),
            ], 422);
        }

        // Re-read: the deposit address is provisioned inside createFromQuote on a separate instance.
        $order = $order->fresh(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote', 'events']);

        return response()->json(
            array_merge((new OrderResource($order))->resolve($request), ['guest_token' => $token]),
            201,
        );
    }

    public function show(Request $request, string $order): JsonResponse
    {
        $model = $this->resolve($request, $order);
        if (! $model) {
            return $this->notFound();
        }

        $model->load(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote', 'events']);

        return response()->json(new OrderResource($model));
    }

    public function cancel(Request $request, string $order): JsonResponse
    {
        $model = $this->resolve($request, $order);
        if (! $model) {
            return $this->notFound();
        }

        // Manual review (flag ON only): cancelling an already-cancelled review order is an idempotent no-op.
        if (OrderManualReviewService::enabled() && $model->status === 'cancelled' && $model->manual_review_reason !== null) {
            $model->load(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote', 'events']);

            return response()->json(new OrderResource($model));
        }

        try {
            $cancelled = $this->orderService->cancel(
                order: $model,
                actorType: 'guest',
                actorId: null,
                reason: 'Cancelled by guest.',
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'code'    => 'ORDER_NOT_CANCELLABLE',
                'message' => $e->getMessage(),
            ], 422);
        }

        app(OrderManualReviewService::class)->onGuestCancelled($cancelled);

        $cancelled->load(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote', 'events']);

        return response()->json(new OrderResource($cancelled));
    }

    /** Guest order matching the uuid AND the X-Guest-Token header, else null. */
    private function resolve(Request $request, string $uuid): ?Order
    {
        $token = (string) $request->header('X-Guest-Token', '');
        $found = Str::isUuid($uuid) ? Order::where('uuid', $uuid)->whereNull('user_id')->first() : null;

        // Always hash and compare so timing does not reveal whether the order exists.
        $expected = $found?->guest_token_hash ?? str_repeat('0', 64);
        $matches  = hash_equals($expected, hash('sha256', $token));

        return ($found && $found->guest_token_hash !== null && $token !== '' && $matches) ? $found : null;
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => 'Not found.'], 404);
    }

    private function quoteErrorCode(string $message): string
    {
        return match (true) {
            str_contains($message, 'expired')  => 'QUOTE_EXPIRED',
            str_contains($message, 'accepted') => 'QUOTE_ALREADY_ACCEPTED',
            default                            => 'QUOTE_INVALID',
        };
    }

    private function orderErrorCode(string $message): string
    {
        return match (true) {
            str_contains($message, 'expired')              => 'QUOTE_EXPIRED',
            stripos($message, 'rate') !== false            => 'RATE_CHANGED',
            default                                        => 'ORDER_INVALID',
        };
    }
}
