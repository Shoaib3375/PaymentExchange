<?php

namespace App\Domain\Ledger;

use App\Domain\Money\AssetId;
use App\Domain\Money\Money;
use App\Models\LedgerAccount;
use Illuminate\Support\Facades\DB;

/**
 * Read-only account balance computed from immutable postings. Signed by the account's normal
 * side (v2) or credit minus debit (legacy accounts). Holds are never read (INV-HOLD-1).
 */
class LedgerBalanceReader
{
    public function __construct(private readonly LedgerAssetResolver $assets = new LedgerAssetResolver())
    {
    }

    public function balance(LedgerAccount $account, ?AssetId $asset = null): Money
    {
        $asset ??= $this->assets->assetIdFor($account->currency);
        $totals = DB::table('ledger_postings')
            ->where('ledger_account_id', $account->id)
            ->selectRaw('COALESCE(SUM(debit), 0) AS d, COALESCE(SUM(credit), 0) AS c')
            ->first();
        $debit = LedgerAmounts::fromStored($asset, $totals->d);
        $credit = LedgerAmounts::fromStored($asset, $totals->c);

        return ($account->normal_side ?? 'C') === 'D' ? $debit->subtract($credit) : $credit->subtract($debit);
    }
}
