<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ExchangeRequestResource;
use App\Models\ExchangeRequest;
use App\Models\Currency;
use App\Services\ExchangeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class ExchangeRequestController extends Controller
{
    public function __construct(private ExchangeService $exchangeService) {}

    public function index(Request $request): JsonResponse
    {
        $requests = ExchangeRequest::where('user_id', $request->user()->id)
            ->with(['fromCurrency', 'toCurrency'])
            ->when(
                in_array($status = strtolower((string) $request->query('status')), ['pending', 'approved', 'completed', 'rejected'], true),
                fn ($q) => $q->where('status', $status)
            )
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 15));

        return response()->json(ExchangeRequestResource::collection($requests)->response()->getData(true));
    }

    public function store(Request $request): JsonResponse
    {
        // First, basic validation
        $basicValidation = $request->validate([
            'type' => ['required', 'in:buy,sell'],
            'from_currency_id' => ['required', 'exists:currencies,id'],
            'to_currency_id' => ['required', 'exists:currencies,id', 'different:from_currency_id'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'proof' => ['required', 'file', 'mimes:jpeg,jpg,png,pdf,webp', 'max:5120'],
            'transaction_ref' => ['nullable', 'string', 'max:255'],
            'transaction_reference' => ['nullable', 'string', 'max:255'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'idempotency_key' => ['nullable', 'string', 'max:64'],
        ]);
        
        // Get receiving wallet data - might be JSON string from FormData
        $receivingWalletRaw = $request->input('receiving_wallet_data', '{}');
        
        // Parse JSON if string
        if (is_string($receivingWalletRaw)) {
            $receivingWalletData = json_decode($receivingWalletRaw, true) ?? [];
        } else {
            $receivingWalletData = is_array($receivingWalletRaw) ? $receivingWalletRaw : [];
        }
        
        // Build the final data
        $data = $basicValidation;
        $data['receiving_wallet_data'] = $receivingWalletData;
        
        // Handle both transaction_ref and transaction_reference
        if (isset($data['transaction_ref']) && !isset($data['transaction_reference'])) {
            $data['transaction_reference'] = $data['transaction_ref'];
        }

        if ($request->hasFile('proof')) {
            $file = $request->file('proof');
            // Store with original extension preserved
            $filename = $file->getClientOriginalName();
            $data['proof_path'] = $file->storeAs('exchange-proofs', $filename, 'local');
        }

        try {
            $exchange = $this->exchangeService->createForUser($request->user(), $data);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $exchange->load(['fromCurrency', 'toCurrency']);

        return response()->json(['data' => new ExchangeRequestResource($exchange)], 201);
    }

    public function show(Request $request, ExchangeRequest $exchangeRequest): JsonResponse
    {
        if ($exchangeRequest->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $exchangeRequest->load(['fromCurrency', 'toCurrency']);

        return response()->json(['data' => new ExchangeRequestResource($exchangeRequest)]);
    }
}
