<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\OutboxEvent;
use App\Models\Wallet;
use App\Models\WithdrawRequest;
use App\Exceptions\Fintech\InsufficientFundsException;
use App\Http\Resources\Concerns\PresentsWalletBalances;
use App\Services\Fintech\WalletBalanceReader;
use App\Services\Fintech\WithdrawalHoldCoordinator;
use App\Services\OutboxEventFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WalletWithdrawalController extends Controller
{
    use PresentsWalletBalances;

    /**
     * Get currencies available for withdrawal
     */
    public function getCurrencies(): JsonResponse
    {
        $user = auth()->user();

        // Load all wallets for this user in one query
        $userWallets = Wallet::where('user_id', $user->id)
            ->get()
            ->keyBy('currency_id');

        // Phase 2B-2 (fix 5, option ii): one batch balance view (no reserved query while holds are off).
        $views = app(WalletBalanceReader::class)->operationalViews($userWallets->values());

        $currencies = Currency::where('available_for_sell', true)
            ->where('status', 'active')
            ->select([
                'id', 'code', 'name', 'symbol', 'type',
                'min_sell', 'max_sell',
                'sell_fixed_charge', 'sell_percent_charge',
                'image_path', 'instruction',
            ])
            ->get()
            ->map(function ($currency) use ($userWallets, $views) {
                $wallet = $userWallets->get($currency->id);
                $balances = $wallet
                    ? $this->walletBalanceFields((int) $wallet->id, (int) $wallet->currency_id, (string) $wallet->balance, $views[(int) $wallet->id])
                    : $this->emptyWalletBalanceFields();

                return [
                    'id'                  => $currency->id,
                    'code'                => $currency->code,
                    'name'                => $currency->name,
                    'symbol'              => $currency->symbol,
                    'type'                => $currency->type,
                    'min_sell'            => $currency->min_sell,
                    'max_sell'            => $currency->max_sell,
                    'sell_fixed_charge'   => $currency->sell_fixed_charge,
                    'sell_percent_charge' => $currency->sell_percent_charge,
                    // available_balance ALWAYS means total minus reserved (fix 5). Identical to the old
                    // value while holds are off (reserved = 0); smaller once holds reserve funds.
                    'available_balance'   => $balances['available_balance'],
                    'total_balance'       => $balances['total_balance'],
                    'reserved_balance'    => $balances['reserved_balance'],
                    // DEPRECATED on arrival: the old meaning of available_balance (raw wallet total).
                    'legacy_total_balance' => $wallet ? $wallet->balance : '0.00000000',
                    'wallet_frozen'       => $wallet ? ($wallet->status === 'frozen') : false,
                    'has_wallet'          => (bool) $wallet,
                    'image_path'          => $currency->image_path,
                    'instruction'         => $currency->instruction,
                ];
            });

        return response()->json([
            'success'    => true,
            'currencies' => $currencies,
        ]);
    }

    /**
     * Calculate withdrawal fee for amount
     */
    public function calculateFee(Request $request): JsonResponse
    {
        $request->validate([
            'currency_id' => 'required|exists:currencies,id',
            'amount' => 'required|numeric|min:0.00000001'
        ]);

        $currency = Currency::findOrFail($request->currency_id);
        
        if (!$currency->available_for_sell || $currency->status !== 'active') {
            return response()->json([
                'success' => false,
                'message' => 'Currency not available for withdrawal'
            ], 422);
        }

        $amount = $request->amount;

        // Calculate fixed fee
        $fixedFee = $currency->sell_fixed_charge ?? 0;
        
        // Calculate percentage fee
        $percentFee = 0;
        if ($currency->sell_percent_charge > 0) {
            $percentFee = bcmul($amount, bcdiv($currency->sell_percent_charge, '100', 8), 8);
        }

        $totalFee = bcadd($fixedFee, $percentFee, 8);
        $netAmount = bcsub($amount, $totalFee, 8);

        // Check if net amount is positive
        if (bccomp($netAmount, '0', 8) <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Amount too small. Fee would exceed withdrawal amount.'
            ], 422);
        }

        return response()->json([
            'success' => true,
            'calculation' => [
                'amount' => $amount,
                'fixed_fee' => $fixedFee,
                'percent_fee' => $percentFee,
                'total_fee' => $totalFee,
                'net_amount' => $netAmount,
                'currency' => $currency->code
            ]
        ]);
    }

    /**
     * Submit withdrawal request
     */
    public function submitWithdrawal(Request $request): JsonResponse
    {
        $request->validate([
            'currency_id' => 'required|exists:currencies,id',
            'amount' => 'required|numeric|min:0.00000001',
            'withdrawal_address' => 'required|string|max:255',
            'withdrawal_details' => 'nullable|array',
            'withdrawal_details.account_name' => 'nullable|string|max:255',
            'withdrawal_details.bank_name' => 'nullable|string|max:255',
            'withdrawal_details.account_number' => 'nullable|string|max:255',
            'withdrawal_details.routing_number' => 'nullable|string|max:255',
            'note' => 'nullable|string|max:500'
        ]);

        $user = $request->user();
        $currency = Currency::findOrFail($request->currency_id);
        
        if (!$currency->available_for_sell || $currency->status !== 'active') {
            throw ValidationException::withMessages([
                'currency_id' => 'Currency not available for withdrawal'
            ]);
        }

        $amount = $request->amount;

        // Validate amount limits
        if ($amount < $currency->min_sell) {
            throw ValidationException::withMessages([
                'amount' => "Minimum withdrawal amount is {$currency->min_sell} {$currency->code}"
            ]);
        }

        if ($amount > $currency->max_sell) {
            throw ValidationException::withMessages([
                'amount' => "Maximum withdrawal amount is {$currency->max_sell} {$currency->code}"
            ]);
        }

        // Calculate fees
        $fixedFee = $currency->sell_fixed_charge ?? 0;
        $percentFee = 0;
        if ($currency->sell_percent_charge > 0) {
            $percentFee = bcmul($amount, bcdiv($currency->sell_percent_charge, '100', 8), 8);
        }
        
        $totalFee = bcadd($fixedFee, $percentFee, 8);
        $netAmount = bcsub($amount, $totalFee, 8);

        if (bccomp($netAmount, '0', 8) <= 0) {
            throw ValidationException::withMessages([
                'amount' => 'Amount too small. Fee would exceed withdrawal amount.'
            ]);
        }

        // Phase 2 (default OFF): reserve funds at submission when both hold flags are on.
        $holds = app(WithdrawalHoldCoordinator::class);
        $useHolds = $holds->isEnabledForSubmit();

        $withdrawRequest = DB::transaction(function () use ($user, $currency, $request, $amount, $totalFee, $netAmount, $holds, &$useHolds) {
            $wallet = Wallet::where('user_id', $user->id)
                ->where('currency_id', $currency->id)
                ->where('status', 'active')
                ->lockForUpdate()
                ->firstOrFail();

            // Phase 2B-3 canary: with both flags on, a non-empty canary_wallet_ids list limits
            // reservation to the listed wallets (checked on the locked row); others stay legacy.
            $useHolds = $useHolds && $holds->appliesToWallet($wallet);

            // With holds the comparison is against AVAILABLE (balance minus active reservations).
            $spendable = $useHolds ? $holds->availableForWithdrawal($wallet) : $wallet->balance;
            if (bccomp($amount, $spendable, 8) > 0) {
                throw ValidationException::withMessages(['amount' => 'Insufficient balance']);
            }

            $wr = WithdrawRequest::create([
                'reference'          => WithdrawRequest::generateReference(),
                'user_id'            => $user->id,
                'currency_id'        => $currency->id,
                'amount'             => $amount,
                'fee_amount'         => $totalFee,
                'net_amount'         => $netAmount,
                'withdrawal_address' => $request->withdrawal_address,
                'withdrawal_details' => $request->withdrawal_details,
                'note'               => $request->note,
                'status'             => 'pending',
            ]);

            OutboxEvent::create([
                'event_id'   => (string) Str::uuid(),
                'event_type' => 'withdrawal.submitted',
                'payload'    => OutboxEventFactory::withdrawalSubmitted($wr),
            ]);

            if ($useHolds) {
                // Same transaction: if the reservation fails the withdrawal row and outbox event roll back too.
                try {
                    $holds->reserveFor($wr, $wallet, (int) $user->id);
                } catch (InsufficientFundsException) {
                    throw ValidationException::withMessages(['amount' => 'Insufficient balance']);
                }
            }

            return $wr;
        });

        $body = [
            'success' => true,
            'message' => 'Withdrawal request submitted successfully',
            'withdraw_request' => [
                'reference' => $withdrawRequest->reference,
                'currency' => $currency->code,
                'amount' => $withdrawRequest->amount,
                'fee_amount' => $withdrawRequest->fee_amount,
                'net_amount' => $withdrawRequest->net_amount,
                'status' => $withdrawRequest->status,
                'created_at' => $withdrawRequest->created_at
            ]
        ];
        if ($useHolds) {
            $body['hold_reserved'] = true;
        }

        return response()->json($body, 201);
    }

    /**
     * Get user's withdrawal history
     */
    public function getWithdrawalHistory(Request $request): JsonResponse
    {
        $withdrawals = $request->user()
            ->withdrawRequests()
            ->with(['currency:id,code,name,symbol', 'approvedBy:id,name', 'processedBy:id,name'])
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        return response()->json([
            'success' => true,
            'withdrawals' => $withdrawals
        ]);
    }

    /**
     * Get specific withdrawal request details
     */
    public function getWithdrawalDetails(WithdrawRequest $withdrawRequest): JsonResponse
    {
        if ($withdrawRequest->user_id !== auth()->id()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized'
            ], 403);
        }

        $withdrawRequest->load([
            'currency:id,code,name,symbol',
            'approvedBy:id,name',
            'processedBy:id,name'
        ]);

        return response()->json([
            'success' => true,
            'withdrawal' => $withdrawRequest
        ]);
    }
}
