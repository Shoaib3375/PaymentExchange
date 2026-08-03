<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\ExchangeRequestResource;
use App\Models\ExchangeRequest;
use App\Services\CacheService;
use App\Services\ExchangeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class ExchangeRequestController extends Controller
{
    public function __construct(private ExchangeService $exchangeService) {}

    public function index(Request $request): JsonResponse
    {
        $query = ExchangeRequest::with(['user', 'fromCurrency', 'toCurrency', 'paymentMethod']);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($search = $request->query('search')) {
            $query->where('reference', 'like', "%{$search}%");
        }

        $exchanges = $query->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 20));

        return response()->json(ExchangeRequestResource::collection($exchanges)->response()->getData(true));
    }

    public function show(ExchangeRequest $exchangeRequest): JsonResponse
    {
        $exchangeRequest->load(['user', 'fromCurrency', 'toCurrency', 'paymentMethod', 'guestExchange']);

        return response()->json(['data' => new ExchangeRequestResource($exchangeRequest)]);
    }

    public function approve(Request $request, ExchangeRequest $exchangeRequest): JsonResponse
    {
        $notes = $request->validate(['admin_notes' => ['nullable', 'string']])['admin_notes'] ?? null;

        try {
            $result = $this->exchangeService->approve($exchangeRequest, $request->user(), $notes);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        activity()->performedOn($exchangeRequest)->causedBy($request->user())->log('Exchange approved');
        CacheService::flushDashboard();

        return response()->json(['data' => new ExchangeRequestResource($result)]);
    }

    public function reject(Request $request, ExchangeRequest $exchangeRequest): JsonResponse
    {
        $notes = $request->validate(['admin_notes' => ['nullable', 'string']])['admin_notes'] ?? null;

        try {
            $result = $this->exchangeService->reject($exchangeRequest, $request->user(), $notes);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        activity()->performedOn($exchangeRequest)->causedBy($request->user())->log('Exchange rejected');
        CacheService::flushDashboard();

        return response()->json(['data' => new ExchangeRequestResource($result)]);
    }

    public function complete(Request $request, ExchangeRequest $exchangeRequest): JsonResponse
    {
        try {
            $result = $this->exchangeService->complete($exchangeRequest, $request->user());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        activity()->performedOn($exchangeRequest)->causedBy($request->user())->log('Exchange completed');
        CacheService::flushDashboard();

        return response()->json(['data' => new ExchangeRequestResource($result)]);
    }
}
