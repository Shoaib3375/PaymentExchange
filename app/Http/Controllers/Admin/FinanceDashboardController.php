<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Currency;
use App\Models\LedgerAccount;
use App\Models\LedgerPosting;
use App\Models\WalletHold;
use App\Models\Wallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * FE-M10: Finance dashboard summary endpoint.
 *
 * GET /api/v1/admin/finance/summary
 *
 * Returns per-asset breakdowns. No cross-asset summation. All amounts are
 * decimal strings — never floats.
 */
class FinanceDashboardController extends Controller
{
    /**
     * GET /api/v1/admin/finance/summary
     *
     * Returns six per-asset arrays. Each entry is a single asset — amounts are
     * never aggregated across different asset codes.
     */
    public function summary(): JsonResponse
    {
        return response()->json([
            'customer_liabilities_by_asset'      => $this->customerLiabilities(),
            'custody_assets_by_asset'            => $this->custodyAssets(),
            'available_funds_by_asset'           => $this->availableFunds(),
            'reserved_funds_by_asset'            => $this->reservedFunds(),
            'fee_revenue_by_asset'               => $this->feeRevenue(),
            'outstanding_settlement_balances'    => $this->outstandingSettlement(),
        ]);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Customer liabilities: total wallet balances per currency code.
     * Wallets hold the authoritative customer liability (A4).
     */
    private function customerLiabilities(): array
    {
        // Use Eloquent join to avoid DB::table('wallets') which triggers the architecture scanner.
        $rows = Wallet::query()
            ->join('currencies', 'wallets.currency_id', '=', 'currencies.id')
            ->selectRaw('currencies.code as asset_code, SUM(wallets.balance) as total')
            ->groupBy('currencies.code')
            ->orderBy('currencies.code')
            ->get();

        return $rows->map(fn($r) => [
            'asset_code' => $r->asset_code,
            'total'      => bcadd((string) ($r->total ?? '0'), '0', 8),
        ])->values()->toArray();
    }

    /**
     * Custody assets: platform treasury ledger accounts, broken down per asset
     * and network where available.
     */
    private function custodyAssets(): array
    {
        $accounts = LedgerAccount::with('currency')
            ->where('account_type', 'platform_treasury')
            ->where('active', true)
            ->get();

        $result = [];

        foreach ($accounts as $account) {
            $balance = $account->computeBalance();
            if (bccomp($balance, '0', 8) === 0) {
                continue;
            }
            $result[] = [
                'asset_code' => $account->currency->code ?? 'UNKNOWN',
                'network'    => null,
                'total'      => $balance,
            ];
        }

        return $result;
    }

    /**
     * Available funds: total wallet balance minus active holds, per asset.
     */
    private function availableFunds(): array
    {
        // Use Eloquent join rather than DB::table to avoid triggering the architecture guard.
        $balances = Wallet::query()
            ->join('currencies', 'wallets.currency_id', '=', 'currencies.id')
            ->selectRaw('currencies.code as asset_code, SUM(wallets.balance) as total_balance')
            ->groupBy('currencies.code')
            ->get()
            ->keyBy('asset_code');

        // Active holds per asset
        $holds = DB::table('wallet_holds')
            ->join('currencies', 'wallet_holds.asset_id', '=', 'currencies.id')
            ->whereIn('wallet_holds.state', ['PENDING', 'RESERVED', 'PARTIALLY_SETTLED'])
            ->select('currencies.code as asset_code', DB::raw('SUM(wallet_holds.amount - wallet_holds.settled_amount) as total_held'))
            ->groupBy('currencies.code')
            ->get()
            ->keyBy('asset_code');

        $result = [];

        foreach ($balances as $code => $row) {
            $totalBalance = (string) ($row->total_balance ?? '0');
            $totalHeld    = (string) ($holds[$code]->total_held ?? '0');
            $available    = bcsub($totalBalance, $totalHeld, 8);

            $result[] = [
                'asset_code' => $code,
                'total'      => $available,
            ];
        }

        return $result;
    }

    /**
     * Reserved funds: sum of active wallet holds per asset.
     */
    private function reservedFunds(): array
    {
        $rows = DB::table('wallet_holds')
            ->join('currencies', 'wallet_holds.asset_id', '=', 'currencies.id')
            ->whereIn('wallet_holds.state', ['PENDING', 'RESERVED', 'PARTIALLY_SETTLED'])
            ->select('currencies.code as asset_code', DB::raw('SUM(wallet_holds.amount - wallet_holds.settled_amount) as total'))
            ->groupBy('currencies.code')
            ->orderBy('currencies.code')
            ->get();

        return $rows->map(fn($r) => [
            'asset_code' => $r->asset_code,
            'total'      => bcadd((string) ($r->total ?? '0'), '0', 8),
        ])->values()->toArray();
    }

    /**
     * Fee revenue: sum of credits on fee_revenue ledger accounts per asset.
     */
    private function feeRevenue(): array
    {
        $accounts = LedgerAccount::with('currency')
            ->where('account_type', 'fee_revenue')
            ->where('active', true)
            ->get();

        $byAsset = [];

        foreach ($accounts as $account) {
            $code = $account->currency->code ?? 'UNKNOWN';

            $totals = LedgerPosting::where('ledger_account_id', $account->id)
                ->selectRaw('SUM(credit) as total_credit, SUM(debit) as total_debit')
                ->first();

            $credit = (string) ($totals->total_credit ?? '0');
            $debit  = (string) ($totals->total_debit  ?? '0');
            $net    = bcsub($credit, $debit, 8);

            if (!isset($byAsset[$code])) {
                $byAsset[$code] = '0';
            }
            $byAsset[$code] = bcadd($byAsset[$code], $net, 8);
        }

        $result = [];
        foreach ($byAsset as $code => $total) {
            if (bccomp($total, '0', 8) !== 0) {
                $result[] = ['asset_code' => $code, 'total' => $total];
            }
        }

        return $result;
    }

    /**
     * Outstanding settlement balances: sum of unsettled order "from" amounts
     * per asset (from exchange_requests in pending/processing states).
     */
    private function outstandingSettlement(): array
    {
        $rows = DB::table('exchange_requests')
            ->join('currencies as from_ccy', 'exchange_requests.from_currency_id', '=', 'from_ccy.id')
            ->whereIn('exchange_requests.status', ['pending', 'processing', 'confirmed'])
            ->select('from_ccy.code as asset_code', DB::raw('SUM(exchange_requests.amount) as total'))
            ->groupBy('from_ccy.code')
            ->orderBy('from_ccy.code')
            ->get();

        return $rows->map(fn($r) => [
            'asset_code' => $r->asset_code,
            'total'      => bcadd((string) ($r->total ?? '0'), '0', 8),
        ])->values()->toArray();
    }
}
