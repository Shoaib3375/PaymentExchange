<?php

namespace App\Services;

use App\Models\Currency;
use App\Models\ExchangeRateHistory;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class WalletLedgerService
{
    public function getOrCreateWallet(User $user, Currency $currency): Wallet
    {
        return Wallet::firstOrCreate(
            ['user_id' => $user->id, 'currency_id' => $currency->id],
            ['balance' => 0, 'frozen_balance' => 0, 'pending_balance' => 0, 'status' => 'active']
        );
    }

    /**
     * @param  array{type: string, amount: string, reference_type?: string, reference_id?: int, note?: string, created_by?: int}  $data
     */
    public function record(Wallet $wallet, array $data): WalletTransaction
    {
        return DB::transaction(function () use ($wallet, $data) {
            /** @var Wallet $locked */
            $locked = Wallet::whereKey($wallet->id)->lockForUpdate()->firstOrFail();

            $amount = $data['amount'];
            $newBalance = bcadd((string) $locked->balance, $amount, 8);

            if (bccomp($newBalance, '0', 8) < 0) {
                throw new InvalidArgumentException('Insufficient wallet balance.');
            }

            if ($locked->status === 'frozen' && bccomp($amount, '0', 8) < 0) {
                throw new InvalidArgumentException('Wallet is frozen.');
            }

            $locked->update(['balance' => $newBalance]);

            return WalletTransaction::create([
                'wallet_id' => $locked->id,
                'type' => $data['type'],
                'amount' => $amount,
                'balance_after' => $newBalance,
                'reference_type' => $data['reference_type'] ?? null,
                'reference_id' => $data['reference_id'] ?? null,
                'note' => $data['note'] ?? null,
                'created_by' => $data['created_by'] ?? null,
                'created_at' => now(),
            ]);
        });
    }

    public function credit(Wallet $wallet, string $amount, string $type, ?string $refType = null, ?int $refId = null, ?string $note = null, ?int $createdBy = null): WalletTransaction
    {
        return $this->record($wallet, [
            'type' => $type,
            'amount' => $amount,
            'reference_type' => $refType,
            'reference_id' => $refId,
            'note' => $note,
            'created_by' => $createdBy,
        ]);
    }

    public function debit(Wallet $wallet, string $amount, string $type, ?string $refType = null, ?int $refId = null, ?string $note = null, ?int $createdBy = null): WalletTransaction
    {
        $negative = bcsub('0', $this->normalize($amount), 8);

        return $this->record($wallet, [
            'type' => $type,
            'amount' => $negative,
            'reference_type' => $refType,
            'reference_id' => $refId,
            'note' => $note,
            'created_by' => $createdBy,
        ]);
    }

    public function adjust(Wallet $wallet, string $amount, int $adminId, ?string $note = null): WalletTransaction
    {
        return $this->record($wallet, [
            'type' => 'adjustment',
            'amount' => $amount,
            'reference_type' => 'admin_adjustment',
            'note' => $note,
            'created_by' => $adminId,
        ]);
    }

    public function freeze(Wallet $wallet): Wallet
    {
        $wallet->update(['status' => 'frozen']);

        return $wallet->fresh();
    }

    public function unfreeze(Wallet $wallet): Wallet
    {
        $wallet->update(['status' => 'active']);

        return $wallet->fresh();
    }

    public function snapshotRate(Currency $currency, string $rate): void
    {
        ExchangeRateHistory::create([
            'currency_id' => $currency->id,
            'rate' => $rate,
            'recorded_at' => now(),
        ]);
    }

    private function normalize(string $value): string
    {
        return rtrim(rtrim($value, '0'), '.') ?: '0';
    }
}
