<?php

namespace App\Services;

use App\Jobs\SendExchangeStatusNotification;
use App\Models\Currency;
use App\Models\ExchangeRequest;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\CacheService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ExchangeService
{
    public function __construct(
        private FeeCalculator $feeCalculator,
        private WalletLedgerService $ledger,
        private ReferralService $referralService,
    ) {}

    public function validateLimits(Currency $from, string $amount, string $type): void
    {
        $min = $type === 'buy' ? $from->min_buy : $from->min_sell;
        $max = $type === 'buy' ? $from->max_buy : $from->max_sell;

        if (bccomp($amount, (string) $min, 8) < 0) {
            throw new InvalidArgumentException("Amount is below minimum ({$min}).");
        }

        if (bccomp($amount, (string) $max, 8) > 0) {
            throw new InvalidArgumentException("Amount exceeds maximum ({$max}).");
        }
    }

    public function createForUser(User $user, array $data): ExchangeRequest
    {
        if (! $user->isActive()) {
            throw new InvalidArgumentException('Account is not active.');
        }

        if (SettingService::get('kyc_required_before_exchange', false) && $user->kyc_status !== 'approved') {
            throw new InvalidArgumentException('KYC approval required before exchanging.');
        }

        $from = Currency::active()->findOrFail($data['from_currency_id']);
        $to = Currency::active()->findOrFail($data['to_currency_id']);
        $amount = (string) $data['amount'];
        $type = $data['type'];

        $this->validateLimits($from, $amount, $type);

        if ($from->requires_kyc && $user->kyc_status !== 'approved') {
            throw new InvalidArgumentException('KYC required for this currency.');
        }

        $calc = $this->feeCalculator->calculate($from, $to, $amount, $type, null, null);

        if (! empty($data['idempotency_key'])) {
            $redisKey = CacheService::idempotencyKey($data['idempotency_key']);
            $existing = Cache::get($redisKey);
            if ($existing) {
                return ExchangeRequest::findOrFail($existing);
            }
        }

        return DB::transaction(function () use ($user, $data, $from, $to, $amount, $type, $calc) {
            if ($type === 'sell') {
                $wallet = $this->ledger->getOrCreateWallet($user, $from);
                $this->ledger->debit($wallet, $amount, 'exchange_debit', 'exchange_request', null, 'Pending exchange hold');
            }

            $exchange = ExchangeRequest::create([
                'reference'         => ReferenceGenerator::exchange(),
                'user_id'           => $user->id,
                'type'              => $type,
                'from_currency_id'  => $from->id,
                'to_currency_id'    => $to->id,
                'amount'            => $amount,
                'rate'              => $calc['rate'],
                'fee'               => $calc['fee'],
                'receive_amount'    => $calc['receive_amount'],
                'proof_path'        => $data['proof_path'] ?? null,
                'receiving_wallet_data' => $data['receiving_wallet_data'] ?? null,
                'transaction_reference' => $data['transaction_reference'] ?? null,
                'remarks'           => $data['remarks'] ?? null,
                'status'            => 'pending',
                'idempotency_key'   => $data['idempotency_key'] ?? null,
            ]);

            if (! empty($data['idempotency_key'])) {
                Cache::put(
                    CacheService::idempotencyKey($data['idempotency_key']),
                    $exchange->id,
                    CacheService::TTL_IDEMPOTENCY
                );
            }

            return $exchange;
        });
    }

    public function approve(ExchangeRequest $request, User $admin, ?string $notes = null): ExchangeRequest
    {
        if ($request->status !== 'pending') {
            throw new InvalidArgumentException('Only pending requests can be approved.');
        }

        $request->update([
            'status' => 'approved',
            'admin_notes' => $notes,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
        ]);

        $this->notifyUser($request, 'exchange_approved', 'Exchange approved', "Your exchange {$request->reference} was approved.");

        return $request->fresh(['fromCurrency', 'toCurrency', 'user']);
    }

    public function reject(ExchangeRequest $request, User $admin, ?string $notes = null): ExchangeRequest
    {
        if (! in_array($request->status, ['pending', 'approved'], true)) {
            throw new InvalidArgumentException('Request cannot be rejected in current status.');
        }

        return DB::transaction(function () use ($request, $admin, $notes) {
            if ($request->type === 'sell' && $request->user_id) {
                $wallet = $this->ledger->getOrCreateWallet($request->user, $request->fromCurrency);
                $this->ledger->credit(
                    $wallet,
                    (string) $request->amount,
                    'exchange_credit',
                    'exchange_request',
                    $request->id,
                    'Exchange rejected — funds returned'
                );
            }

            $request->update([
                'status' => 'rejected',
                'admin_notes' => $notes,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ]);

            $this->notifyUser($request, 'exchange_rejected', 'Exchange rejected', "Your exchange {$request->reference} was rejected.");

            return $request->fresh(['fromCurrency', 'toCurrency', 'user']);
        });
    }

    public function complete(ExchangeRequest $request, User $admin): ExchangeRequest
    {
        if ($request->status !== 'approved') {
            throw new InvalidArgumentException('Only approved requests can be completed.');
        }

        return DB::transaction(function () use ($request, $admin) {
            if ($request->user_id) {
                $toWallet = $this->ledger->getOrCreateWallet($request->user, $request->toCurrency);
                $this->ledger->credit(
                    $toWallet,
                    (string) $request->receive_amount,
                    'exchange_credit',
                    'exchange_request',
                    $request->id,
                    'Exchange completed'
                );

                if ($request->type === 'buy') {
                    $fromWallet = $this->ledger->getOrCreateWallet($request->user, $request->fromCurrency);
                    $this->ledger->debit(
                        $fromWallet,
                        (string) $request->amount,
                        'exchange_debit',
                        'exchange_request',
                        $request->id,
                        'Exchange completed'
                    );
                }
            }

            $request->update([
                'status' => 'completed',
                'completed_at' => now(),
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ]);

            // Process referral commission reward
            $this->referralService->processExchangeReward($request);

            $this->notifyUser($request, 'system', 'Exchange completed', "Your exchange {$request->reference} has been completed.");

            return $request->fresh(['fromCurrency', 'toCurrency', 'user']);
        });
    }

    private function notifyUser(ExchangeRequest $request, string $type, string $title, string $body): void
    {
        SendExchangeStatusNotification::dispatch($request, $type, $title, $body);
    }
}
