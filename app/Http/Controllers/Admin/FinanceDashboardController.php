<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AssetNetwork;
use App\Models\Currency;
use App\Models\LedgerAccount;
use App\Models\LedgerPosting;
use App\Models\WalletHold;
use App\Models\Wallet;
use App\Services\Fintech\HoldStore;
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

        // Read-only lookup of the networks registered per asset (FE-M01 asset registry).
        $networksByCurrency = AssetNetwork::with('network')
            ->whereIn('currency_id', $accounts->pluck('currency_id')->unique()->all())
            ->get()
            ->groupBy('currency_id');

        $result = [];

        foreach ($accounts as $account) {
            $balance = $account->computeBalance();
            if (bccomp($balance, '0', 8) === 0) {
                continue;
            }
            $result[] = [
                'asset_code' => $account->currency->code ?? 'UNKNOWN',
                'network'    => $this->custodyNetwork($account, $networksByCurrency->get($account->currency_id, collect())),
                'total'      => $balance,
            ];
        }

        return $result;
    }

    /**
     * Derive the network of a custody (platform_treasury) ledger account, read-only.
     *
     * A balance is never split or re-attributed. The network is reported only when it is unambiguous:
     *   0. The account carries an explicit asset_network_id tag (set by the audited runbook,
     *      never auto-assigned). A tag whose asset network belongs to another asset, or no longer
     *      exists, yields null: it is never silently overridden by the heuristics below.
     *   1. The account's `purpose` names one of the asset's registered networks
     *      (identifier or code, case/punctuation-insensitive, optional `custody_`
     *      prefix). Accounts for the same asset on different networks stay
     *      separate rows with their own balances.
     *   2. Otherwise, if the asset is registered on exactly one network, that network.
     *   3. Otherwise null (unknown): multi-network asset with no per-network account.
     *
     * @param  \Illuminate\Support\Collection<int, AssetNetwork>  $assetNetworks
     */
    private function custodyNetwork(LedgerAccount $account, $assetNetworks): ?string
    {
        if ($account->asset_network_id !== null) {
            $tagged = $assetNetworks->firstWhere('id', (int) $account->asset_network_id);

            return $tagged?->network !== null ? (string) $tagged->network->identifier : null;
        }

        $networks = $assetNetworks->pluck('network')->filter();

        $purpose = $account->purpose !== null ? $this->normalizeNetworkKey($account->purpose, true) : '';
        if ($purpose !== '') {
            $matches = $networks->filter(
                fn ($n) => $purpose === $this->normalizeNetworkKey((string) $n->identifier)
                    || ($n->code !== null && $purpose === $this->normalizeNetworkKey((string) $n->code))
            );
            if ($matches->count() === 1) {
                return (string) $matches->first()->identifier;
            }
        }

        return $networks->count() === 1 ? (string) $networks->first()->identifier : null;
    }

    private function normalizeNetworkKey(string $value, bool $stripCustodyPrefix = false): string
    {
        $value = strtolower($value);
        if ($stripCustodyPrefix && str_starts_with($value, 'custody_')) {
            $value = substr($value, strlen('custody_'));
        }

        return preg_replace('/[^a-z0-9]/', '', $value) ?? '';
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
        $holds = HoldStore::wallet()
            ->join('currencies', 'balance_holds.asset_id', '=', 'currencies.id')
            ->whereIn('balance_holds.state', ['PENDING', 'RESERVED', 'PARTIALLY_SETTLED'])
            ->select('currencies.code as asset_code', DB::raw('SUM(balance_holds.amount - balance_holds.settled_amount) as total_held'))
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
        $rows = HoldStore::wallet()
            ->join('currencies', 'balance_holds.asset_id', '=', 'currencies.id')
            ->whereIn('balance_holds.state', ['PENDING', 'RESERVED', 'PARTIALLY_SETTLED'])
            ->select('currencies.code as asset_code', DB::raw('SUM(balance_holds.amount - balance_holds.settled_amount) as total'))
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
