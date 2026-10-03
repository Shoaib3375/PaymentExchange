<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\ExchangeRequest;
use App\Models\ReferralReward;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ReferralService
{
    public function __construct(
        private WalletLedgerService $ledger,
    ) {}

    /**
     * Process referral reward for a completed exchange request.
     */
    public function processExchangeReward(ExchangeRequest $exchangeRequest): ?ReferralReward
    {
        // 1. Check if referral system is enabled
        if (! SettingService::get('referral_enabled', true)) {
            return null;
        }

        // 2. Check if the user was referred
        $user = $exchangeRequest->user;
        if (! $user || ! $user->referred_by) {
            return null;
        }

        $referrer = User::find($user->referred_by);
        if (! $referrer || ! $referrer->isActive() || $referrer->id === $user->id) {
            return null;
        }

        // 3. Check minimum trade amount
        $minTrade = (float) SettingService::get('referral_min_trade_amount', 0.0);
        if ($minTrade > 0 && bccomp((string) $exchangeRequest->amount, (string) $minTrade, 8) < 0) {
            return null;
        }

        // 4. Check reward event mode (first exchange vs every exchange)
        $rewardEvent = SettingService::get('referral_reward_event', 'every_exchange');
        if ($rewardEvent === 'first_exchange') {
            $alreadyRewarded = ReferralReward::where('referrer_id', $referrer->id)
                ->where('referred_id', $user->id)
                ->where('reward_type', 'exchange_commission')
                ->where('status', '!=', 'cancelled')
                ->exists();

            if ($alreadyRewarded) {
                return null;
            }
        }

        // 5. Calculate reward
        $calcBasis = SettingService::get('referral_calculation_basis', 'amount_percentage');
        $commissionType = SettingService::get('referral_commission_type', 'percentage');
        $commissionPercent = (float) SettingService::get('referral_commission_percent', 2.0);
        $flatAmount = (float) SettingService::get('referral_flat_reward_amount', 5.0);

        $rewardCurrency = $exchangeRequest->fromCurrency;
        $rewardAmount = '0.00000000';

        if ($commissionType === 'flat') {
            $baseCurrencyCode = SettingService::get('base_currency', 'USD');
            $rewardCurrency = Currency::where('code', $baseCurrencyCode)->first() ?? $exchangeRequest->fromCurrency;
            $rewardAmount = number_format($flatAmount, 8, '.', '');
        } elseif ($calcBasis === 'fee_percentage') {
            $rateFraction = bcdiv((string) $commissionPercent, '100', 8);
            $rewardAmount = bcmul((string) $exchangeRequest->fee, $rateFraction, 8);
        } else {
            // Default: 'amount_percentage' (e.g. 2% of trade amount)
            $rateFraction = bcdiv((string) $commissionPercent, '100', 8);
            $rewardAmount = bcmul((string) $exchangeRequest->amount, $rateFraction, 8);
        }

        if (bccomp($rewardAmount, '0', 8) <= 0) {
            return null;
        }

        return DB::transaction(function () use (
            $referrer, $user, $exchangeRequest, $rewardCurrency, $rewardAmount, $commissionPercent, $calcBasis
        ) {
            $reward = ReferralReward::create([
                'referrer_id' => $referrer->id,
                'referred_id' => $user->id,
                'exchange_request_id' => $exchangeRequest->id,
                'currency_id' => $rewardCurrency->id,
                'amount' => $rewardAmount,
                'commission_rate' => $commissionPercent,
                'reward_type' => 'exchange_commission',
                'calculation_basis' => $calcBasis,
                'status' => 'completed',
                'notes' => "Referral commission from {$user->username} for exchange #{$exchangeRequest->reference}",
            ]);

            // Auto-credit wallet if enabled
            if (SettingService::get('referral_auto_credit', true)) {
                $wallet = $this->ledger->getOrCreateWallet($referrer, $rewardCurrency);
                $this->ledger->credit(
                    $wallet,
                    $rewardAmount,
                    'adjustment',
                    'referral_reward',
                    $reward->id,
                    "Referral commission from {$user->username} (#{$exchangeRequest->reference})"
                );

                // In-app notification
                UserNotification::create([
                    'user_id' => $referrer->id,
                    'type' => 'system',
                    'title' => 'Referral Commission Received',
                    'body' => "You earned {$rewardAmount} {$rewardCurrency->code} ({$commissionPercent}%) from {$user->username}'s exchange #{$exchangeRequest->reference}!",
                    'data' => [
                        'reward_id' => $reward->id,
                        'amount' => $rewardAmount,
                        'currency' => $rewardCurrency->code,
                        'referred_user' => $user->username,
                        'exchange_reference' => $exchangeRequest->reference,
                    ],
                ]);

                activity()
                    ->performedOn($reward)
                    ->causedBy($referrer)
                    ->log('Referral commission credited to wallet');
            }

            return $reward;
        });
    }

    /**
     * Manually award a referral bonus or commission.
     */
    public function manualCredit(
        User $referrer,
        ?User $referred,
        string $amount,
        Currency $currency,
        string $notes,
        User $admin
    ): ReferralReward {
        if (bccomp($amount, '0', 8) <= 0) {
            throw new InvalidArgumentException('Amount must be greater than zero.');
        }

        return DB::transaction(function () use ($referrer, $referred, $amount, $currency, $notes, $admin) {
            $reward = ReferralReward::create([
                'referrer_id' => $referrer->id,
                'referred_id' => $referred ? $referred->id : $referrer->id,
                'currency_id' => $currency->id,
                'amount' => $amount,
                'commission_rate' => null,
                'reward_type' => 'manual_adjustment',
                'calculation_basis' => 'manual',
                'status' => 'completed',
                'notes' => $notes ?: 'Admin manual referral credit',
            ]);

            $wallet = $this->ledger->getOrCreateWallet($referrer, $currency);
            $this->ledger->credit(
                $wallet,
                $amount,
                'adjustment',
                'referral_reward',
                $reward->id,
                "Manual referral credit by admin: {$notes}",
                $admin->id
            );

            UserNotification::create([
                'user_id' => $referrer->id,
                'type' => 'system',
                'title' => 'Referral Reward Received',
                'body' => "You received a referral reward of {$amount} {$currency->code}.",
                'data' => [
                    'reward_id' => $reward->id,
                    'amount' => $amount,
                    'currency' => $currency->code,
                    'admin_notes' => $notes,
                ],
            ]);

            activity()
                ->performedOn($reward)
                ->causedBy($admin)
                ->log('Admin manual referral credit');

            return $reward;
        });
    }

    /**
     * Get statistics for a specific user's referral dashboard.
     */
    public function getUserStats(User $user): array
    {
        $referralsCount = $user->referrals()->count();
        $activeReferralsCount = $user->referrals()->where('status', 'active')->count();

        // Total earnings grouped by currency
        $earnings = ReferralReward::where('referrer_id', $user->id)
            ->where('status', 'completed')
            ->with('currency')
            ->selectRaw('currency_id, SUM(amount) as total_amount, COUNT(*) as count')
            ->groupBy('currency_id')
            ->get()
            ->map(fn ($r) => [
                'currency_id' => $r->currency_id,
                'currency_code' => $r->currency?->code ?? 'USD',
                'currency_name' => $r->currency?->name ?? 'USD',
                'currency_symbol' => $r->currency?->symbol ?? '$',
                'total_amount' => (string) $r->total_amount,
                'count' => (int) $r->count,
            ]);

        // Referred friends list
        $friends = $user->referrals()
            ->select('id', 'name', 'username', 'created_at', 'status')
            ->withCount(['exchangeRequests' => fn ($q) => $q->where('status', 'completed')])
            ->orderByDesc('created_at')
            ->limit(30)
            ->get()
            ->map(fn ($f) => [
                'id' => $f->id,
                'name' => $f->name,
                'username' => $f->username,
                'joined_at' => $f->created_at?->toIso8601String(),
                'status' => $f->status,
                'completed_exchanges' => $f->exchange_requests_count,
            ]);

        // Recent reward history
        $rewards = ReferralReward::where('referrer_id', $user->id)
            ->with(['referred:id,username,name', 'currency:id,code,symbol', 'exchangeRequest:id,reference'])
            ->orderByDesc('created_at')
            ->limit(30)
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'amount' => (string) $r->amount,
                'currency_code' => $r->currency?->code ?? 'USD',
                'currency_symbol' => $r->currency?->symbol ?? '$',
                'commission_rate' => $r->commission_rate,
                'reward_type' => $r->reward_type,
                'calculation_basis' => $r->calculation_basis,
                'status' => $r->status,
                'notes' => $r->notes,
                'created_at' => $r->created_at?->toIso8601String(),
                'referred_username' => $r->referred?->username ?? 'N/A',
                'exchange_reference' => $r->exchangeRequest?->reference,
            ]);

        return [
            'referral_code' => $user->referral_code ?: $user->username,
            'referral_link' => $user->referral_link,
            'referrals_count' => $referralsCount,
            'active_referrals_count' => $activeReferralsCount,
            'commission_rate' => (float) SettingService::get('referral_commission_percent', 2.0),
            'earnings' => $earnings,
            'friends' => $friends,
            'rewards' => $rewards,
        ];
    }

    /**
     * Get system-wide referral overview statistics for admin.
     */
    public function getAdminOverview(): array
    {
        $totalReferrals = User::whereNotNull('referred_by')->count();
        $totalReferrers = ReferralReward::distinct('referrer_id')->count('referrer_id');
        $totalRewardsCount = ReferralReward::where('status', 'completed')->count();

        // Disbursed earnings by currency
        $earningsByCurrency = ReferralReward::where('status', 'completed')
            ->with('currency')
            ->selectRaw('currency_id, SUM(amount) as total_amount, COUNT(*) as tx_count')
            ->groupBy('currency_id')
            ->get()
            ->map(fn ($r) => [
                'currency_code' => $r->currency?->code ?? 'USD',
                'currency_symbol' => $r->currency?->symbol ?? '$',
                'total_amount' => (string) $r->total_amount,
                'tx_count' => (int) $r->tx_count,
            ]);

        // Top 10 referrers
        $topReferrers = User::has('referrals')
            ->select('id', 'name', 'username', 'email', 'status', 'created_at', 'referral_code')
            ->withCount('referrals')
            ->withCount(['referralRewards' => fn ($q) => $q->where('status', 'completed')])
            ->withSum(['referralRewards' => fn ($q) => $q->where('status', 'completed')], 'amount')
            ->orderByDesc('referrals_count')
            ->limit(10)
            ->get()
            ->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'username' => $u->username,
                'email' => $u->email,
                'referral_code' => $u->referral_code,
                'status' => $u->status,
                'referrals_count' => $u->referrals_count,
                'rewards_count' => $u->referral_rewards_count,
                'total_earned' => (string) ($u->referral_rewards_sum_amount ?? '0.00000000'),
                'created_at' => $u->created_at?->toIso8601String(),
            ]);

        return [
            'total_referrals' => $totalReferrals,
            'total_active_referrers' => $totalReferrers,
            'total_rewards_count' => $totalRewardsCount,
            'earnings_by_currency' => $earningsByCurrency,
            'top_referrers' => $topReferrers,
            'settings' => $this->getSettings(),
        ];
    }

    /**
     * Get all current referral settings.
     */
    public function getSettings(): array
    {
        return [
            'referral_enabled' => (bool) SettingService::get('referral_enabled', true),
            'referral_commission_type' => (string) SettingService::get('referral_commission_type', 'percentage'),
            'referral_calculation_basis' => (string) SettingService::get('referral_calculation_basis', 'amount_percentage'),
            'referral_commission_percent' => (float) SettingService::get('referral_commission_percent', 2.0),
            'referral_flat_reward_amount' => (float) SettingService::get('referral_flat_reward_amount', 5.0),
            'referral_min_trade_amount' => (float) SettingService::get('referral_min_trade_amount', 0.0),
            'referral_reward_event' => (string) SettingService::get('referral_reward_event', 'every_exchange'),
            'referral_auto_credit' => (bool) SettingService::get('referral_auto_credit', true),
        ];
    }

    /**
     * Update referral configuration settings.
     */
    public function updateSettings(array $validated, ?int $adminId = null): array
    {
        SettingService::update($validated, $adminId);

        return $this->getSettings();
    }
}
