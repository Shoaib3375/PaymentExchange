<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\ReferralReward;
use App\Models\User;
use App\Services\ReferralService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class ReferralController extends Controller
{
    public function __construct(
        private ReferralService $referralService
    ) {}

    /**
     * Get system-wide referral overview and statistics.
     */
    public function stats(): JsonResponse
    {
        $overview = $this->referralService->getAdminOverview();

        return response()->json(['data' => $overview]);
    }

    /**
     * Get paginated list of referral reward transactions with filters.
     */
    public function rewards(Request $request): JsonResponse
    {
        $query = ReferralReward::with([
            'referrer:id,name,username,email',
            'referred:id,name,username,email',
            'currency:id,code,name,symbol',
            'exchangeRequest:id,reference,amount,rate,fee',
        ]);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($rewardType = $request->query('reward_type')) {
            $query->where('reward_type', $rewardType);
        }

        if ($currencyId = $request->query('currency_id')) {
            $query->where('currency_id', $currencyId);
        }

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->whereHas('referrer', function ($u) use ($search) {
                    $u->where('name', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                })->orWhereHas('referred', function ($u) use ($search) {
                    $u->where('name', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%");
                })->orWhereHas('exchangeRequest', function ($e) use ($search) {
                    $e->where('reference', 'like', "%{$search}%");
                });
            });
        }

        $rewards = $query->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 20));

        return response()->json($rewards);
    }

    /**
     * Get current referral system settings.
     */
    public function getSettings(): JsonResponse
    {
        return response()->json(['data' => $this->referralService->getSettings()]);
    }

    /**
     * Update referral system configuration settings.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'referral_enabled' => ['required', 'boolean'],
            'referral_commission_type' => ['required', 'string', 'in:percentage,flat'],
            'referral_calculation_basis' => ['required', 'string', 'in:amount_percentage,fee_percentage,flat'],
            'referral_commission_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'referral_flat_reward_amount' => ['required', 'numeric', 'min:0'],
            'referral_min_trade_amount' => ['required', 'numeric', 'min:0'],
            'referral_reward_event' => ['required', 'string', 'in:every_exchange,first_exchange'],
            'referral_auto_credit' => ['required', 'boolean'],
        ]);

        $settings = $this->referralService->updateSettings($data, $request->user()->id);

        activity()->causedBy($request->user())->log('Updated referral system settings');

        return response()->json([
            'message' => 'Referral settings updated successfully',
            'data' => $settings,
        ]);
    }

    /**
     * Issue a manual referral reward / credit.
     */
    public function manualReward(Request $request): JsonResponse
    {
        $data = $request->validate([
            'referrer_id' => ['required', 'integer', 'exists:users,id'],
            'referred_id' => ['nullable', 'integer', 'exists:users,id'],
            'currency_id' => ['required', 'integer', 'exists:currencies,id'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $referrer = User::findOrFail($data['referrer_id']);
        $referred = ! empty($data['referred_id']) ? User::find($data['referred_id']) : null;
        $currency = Currency::findOrFail($data['currency_id']);

        try {
            $reward = $this->referralService->manualCredit(
                referrer: $referrer,
                referred: $referred,
                amount: (string) $data['amount'],
                currency: $currency,
                notes: $data['notes'] ?? 'Manual referral reward',
                admin: $request->user()
            );
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Manual referral reward credited successfully',
            'data' => $reward->load(['referrer', 'referred', 'currency']),
        ], 201);
    }

    /**
     * Cancel a referral reward.
     */
    public function cancelReward(Request $request, ReferralReward $reward): JsonResponse
    {
        $reason = $request->validate(['reason' => ['nullable', 'string']])['reason'] ?? 'Cancelled by admin';

        $reward->update([
            'status' => 'cancelled',
            'notes' => $reward->notes ? "{$reward->notes} | Cancelled: {$reason}" : "Cancelled: {$reason}",
        ]);

        activity()->performedOn($reward)->causedBy($request->user())->log("Cancelled referral reward #{$reward->id}");

        return response()->json([
            'message' => 'Referral reward marked as cancelled',
            'data' => $reward->fresh(['referrer', 'referred', 'currency']),
        ]);
    }
}
