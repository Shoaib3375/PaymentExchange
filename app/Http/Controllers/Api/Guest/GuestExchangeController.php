<?php

namespace App\Http\Controllers\Api\Guest;

use App\Http\Controllers\Controller;
use App\Http\Resources\GuestExchangeResource;
use App\Models\Currency;
use App\Models\ExchangeRequest;
use App\Models\GuestExchange;
use App\Models\User;
use App\Services\FeeCalculator;
use App\Services\ReferenceGenerator;
use App\Services\SettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use InvalidArgumentException;

class GuestExchangeController extends Controller
{
    public function __construct(private FeeCalculator $feeCalculator) {}

    public function store(Request $request): JsonResponse
    {
        if (! SettingService::get('guest_exchange_enabled', true)) {
            return response()->json(['message' => 'Guest exchange is currently disabled.'], 403);
        }

        $data = $request->validate([
            'give_currency_id' => ['required', 'exists:currencies,id'],
            'receive_currency_id' => ['required', 'exists:currencies,id', 'different:give_currency_id'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'receiving_address' => ['required', 'string', 'max:500'],
            'receiving_account_name' => ['required', 'string', 'max:255'],
            'full_name' => ['required', 'string', 'max:255'],
            'national_id_number' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email'],
            'wants_account' => ['sometimes', 'nullable'],
            'id_document' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf,webp', 'max:10240'],
            'payment_proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf,webp', 'max:10240'],
        ]);

        $give = Currency::active()->findOrFail($data['give_currency_id']);
        $receive = Currency::active()->findOrFail($data['receive_currency_id']);

        if ($give->code === 'BDT' || $receive->code === 'BDT') {
            return response()->json(['message' => 'Guest exchange cannot involve BDT. Please create an account.'], 422);
        }

        try {
            $calc = $this->feeCalculator->calculate($give, $receive, (string) $data['amount'], 'buy');
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Store files with original names preserved
        $idDocFile = $request->file('id_document');
        $idDocPath = $idDocFile->storeAs('guest-kyc', $idDocFile->getClientOriginalName(), 'local');
        
        $proofPath = null;
        if ($request->hasFile('payment_proof')) {
            $proofFile = $request->file('payment_proof');
            $proofPath = $proofFile->storeAs('guest-proofs', $proofFile->getClientOriginalName(), 'local');
        }

        $reference = ReferenceGenerator::exchange();
        $wantsAccount = filter_var($data['wants_account'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $tempPassword = $wantsAccount ? Str::password(12) : null;

        $result = DB::transaction(function () use ($data, $give, $receive, $calc, $idDocPath, $proofPath, $reference, $wantsAccount, $tempPassword) {
            $guest = GuestExchange::create([
                'reference' => $reference,
                'give_currency_id' => $give->id,
                'receive_currency_id' => $receive->id,
                'amount' => $data['amount'],
                'receiving_address' => $data['receiving_address'],
                'receiving_account_name' => $data['receiving_account_name'],
                'full_name' => $data['full_name'],
                'national_id_number' => $data['national_id_number'],
                'id_document_path' => $idDocPath,
                'payment_proof_path' => $proofPath,
                'email' => $data['email'],
                'wants_account' => $wantsAccount,
                'temp_password_hash' => $tempPassword ? Hash::make($tempPassword) : null,
                'password_reset_deadline' => $wantsAccount ? now()->addHours(12) : null,
                'status' => 'pending_payment',
            ]);

            $convertedUserId = null;
            if ($wantsAccount) {
                $username = Str::slug(Str::before($data['email'], '@')).random_int(100, 999);
                $user = User::create([
                    'name' => $data['full_name'],
                    'username' => $username,
                    'email' => $data['email'],
                    'password' => $tempPassword,
                    'country' => 'Unknown',
                    'status' => 'pending_activation',
                    'kyc_status' => 'pending',
                ]);
                $user->assignRole('customer');
                $convertedUserId = $user->id;
                $guest->update(['converted_user_id' => $convertedUserId]);
            }

            ExchangeRequest::create([
                'reference' => $reference,
                'user_id' => $convertedUserId,
                'guest_exchange_id' => $guest->id,
                'type' => 'buy',
                'from_currency_id' => $give->id,
                'to_currency_id' => $receive->id,
                'amount' => $data['amount'],
                'rate' => $calc['rate'],
                'fee' => $calc['fee'],
                'receive_amount' => $calc['receive_amount'],
                'proof_path' => $proofPath,
                'status' => 'pending',
            ]);

            return ['guest' => $guest, 'temp_password' => $tempPassword];
        });

        $guest = $result['guest']->load(['giveCurrency', 'receiveCurrency']);

        $response = [
            'data' => new GuestExchangeResource($guest),
            'deposit_instructions' => 'Send payment using the reference '.$reference.' in the memo.',
            'rate' => $calc['rate'],
            'fee' => $calc['fee'],
            'receive_amount' => $calc['receive_amount'],
            'fee_percent' => $calc['fee_percent'],
        ];

        if ($result['temp_password']) {
            $response['password_reset_deadline'] = $guest->password_reset_deadline;
            // Temporary password is sent via email only — never returned in the response
        }

        return response()->json($response, 201);
    }

    public function show(string $reference): JsonResponse
    {
        $guest = GuestExchange::where('reference', $reference)
            ->with(['giveCurrency', 'receiveCurrency'])
            ->firstOrFail();

        return response()->json(['data' => new GuestExchangeResource($guest)]);
    }

    public function uploadProof(Request $request, string $reference): JsonResponse
    {
        $guest = GuestExchange::where('reference', $reference)->firstOrFail();

        if (! in_array($guest->status, ['pending_payment', 'under_review'])) {
            return response()->json(['message' => 'Exchange is not accepting proof uploads.'], 422);
        }

        $request->validate(['payment_proof' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf,webp', 'max:10240']]);

        $file = $request->file('payment_proof');
        $path = $file->storeAs('guest-proofs', $file->getClientOriginalName(), 'local');
        $guest->update([
            'payment_proof_path' => $path,
            'status' => 'under_review',
        ]);

        ExchangeRequest::where('guest_exchange_id', $guest->id)->update(['proof_path' => $path]);

        return response()->json(['message' => 'Payment proof uploaded.', 'status' => $guest->status]);
    }
}
