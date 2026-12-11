<?php

declare(strict_types=1);

namespace App\Http\Resources\Concerns;

use App\Services\Fintech\WalletBalanceReader;

/**
 * Phase 2B-2 (O5): the one presenter of standardized wallet balance fields.
 *
 *   total_balance     operational wallets.balance
 *   reserved_balance  active wallet-kind holds ('0.00000000' while fintech.wallet.holds_enabled is false)
 *   available_balance total_balance - reserved_balance
 *
 * Always decimal strings at scale 8 (the wallets.balance storage scale), never JSON numbers.
 * Values come from WalletBalanceReader::operationalView()/operationalViews(); see
 * docs/fintech/API_BALANCE_FIELDS.md.
 */
trait PresentsWalletBalances
{
    /**
     * @param  array{total_balance:string, reserved_balance:string, available_balance:string}|null  $view  precomputed (batch) view
     * @return array{total_balance:string, reserved_balance:string, available_balance:string}
     */
    protected function walletBalanceFields(int $walletId, int $currencyId, ?string $walletBalance, ?array $view = null): array
    {
        $view ??= app(WalletBalanceReader::class)->operationalView($walletId, $currencyId, $walletBalance);

        return [
            'total_balance' => $view['total_balance'],
            'reserved_balance' => $view['reserved_balance'],
            'available_balance' => $view['available_balance'],
        ];
    }

    /** Standardized fields for a user that has no wallet in a currency. */
    protected function emptyWalletBalanceFields(): array
    {
        return [
            'total_balance' => '0.00000000',
            'reserved_balance' => '0.00000000',
            'available_balance' => '0.00000000',
        ];
    }
}
