<?php

namespace App\Console\Commands;

use App\Domain\Assets\AssetRegistry;
use App\Domain\Assets\Exceptions\AssetRegistryException;
use App\Models\AssetNetwork;
use App\Models\Currency;
use App\Models\Network;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FE-M01 part B, S0/S2 planning: DRY-RUN ONLY report of what a registry backfill would do.
 *
 * It reads `networks`, `currencies`, `asset_networks` and (read-only counts) `wallets`,
 * and prints proposed network codes, normalised contracts, asset keys, collisions,
 * failures and pooled-currency candidates. It never writes: there is no apply mode.
 * Applying a backfill needs owner approval (Q22, G1), a fresh backup and restore test,
 * and a separate change. Balances are never read for rewriting and never modified.
 *
 * Run on the test database only unless the owner authorises otherwise:
 *   docker exec -e DB_DATABASE=paymentexchange_test payment-exchange-app php artisan fintech:assets-backfill-plan
 */
class AssetRegistryBackfillPlan extends Command
{
    protected $signature = 'fintech:assets-backfill-plan {--json : Print the report as JSON} {--apply : Not supported; refused}';

    protected $description = 'FE-M01: dry-run report of the asset registry backfill (no writes, no apply mode)';

    public function handle(AssetRegistry $registry): int
    {
        if ($this->option('apply')) {
            $this->error('Refused: this command is dry-run only. A backfill needs owner approval and a separate change.');

            return self::FAILURE;
        }

        if (! Schema::hasColumn('asset_networks', 'contract_address_normalized')) {
            $this->error('Registry columns are missing. Run the FE-M01 part B migration on the test database first.');

            return self::FAILURE;
        }

        $report = [
            'database' => DB::connection()->getDatabaseName(),
            'writes' => 'none',
            'networks' => [],
            'deployments' => [],
            'collisions' => [],
            'failures' => [],
            'pooled_candidates' => [],
        ];

        foreach (Network::query()->orderBy('id')->get() as $network) {
            try {
                $meta = $registry->networkMeta($network);
                $report['networks'][] = ['id' => $network->id, 'identifier' => $network->identifier, 'proposed_code' => $meta['code'], 'proposed_family' => $meta['family']->value];
            } catch (AssetRegistryException $e) {
                $report['failures'][] = ['type' => 'network', 'id' => $network->id, 'reason' => $e->getMessage()];
            }
        }

        $byKey = [];
        foreach (AssetNetwork::query()->with(['currency', 'network'])->orderBy('id')->get() as $row) {
            $entry = [
                'asset_network_id' => $row->id,
                'currency' => $row->currency->code,
                'network' => $row->network->identifier,
                'raw_contract' => $row->contract_address,
                'decimals' => $row->decimals,
                'display_decimals' => $row->currency->decimal_places,
            ];
            try {
                $derived = $registry->derive($row->network, $row->contract_address);
                $entry += ['proposed_contract' => $derived['contract'], 'proposed_is_native' => $derived['contract'] === null, 'proposed_asset_key' => $derived['asset_key']];
                $byKey[$derived['asset_key']][] = $row->id;
                if ($derived['contract'] === null && $row->contract_address === null && $row->currency->type !== 'crypto') {
                    $entry['note'] = 'No contract: treated as native only if the owner confirms; stablecoin/fiat rows need manual mapping';
                }
                if ((int) $row->currency->decimal_places !== (int) $row->decimals) {
                    $entry['note'] = trim(($entry['note'] ?? '').' decimals differ from currencies.decimal_places (display hint)');
                }
            } catch (AssetRegistryException $e) {
                $report['failures'][] = ['type' => 'deployment', 'asset_network_id' => $row->id, 'reason' => $e->getMessage()];
            }
            $report['deployments'][] = $entry;
        }

        foreach ($byKey as $key => $ids) {
            if (count($ids) > 1) {
                $report['collisions'][] = ['asset_key' => $key, 'asset_network_ids' => $ids];
            }
        }

        $hasBalance = Schema::hasColumn('wallets', 'balance');
        $pooled = AssetNetwork::query()
            ->select('currency_id', DB::raw('count(*) as networks'))
            ->groupBy('currency_id')
            ->havingRaw('count(*) > 1')
            ->get();
        foreach ($pooled as $p) {
            $currency = Currency::find($p->currency_id);
            $wallets = DB::table('wallets')->where('currency_id', $p->currency_id);
            $report['pooled_candidates'][] = [
                'currency' => $currency?->code,
                'networks' => (int) $p->networks,
                'wallet_rows' => (clone $wallets)->count(),
                'total_balance' => $hasBalance ? (string) ((clone $wallets)->sum('balance')) : 'NEEDS_VERIFICATION',
                'action' => 'would flag legacy_pooled = true after owner approval (Q22); balances are not touched',
            ];
        }

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info("Database: {$report['database']} | writes: none");
            $this->line('Networks: '.count($report['networks']).' | deployments: '.count($report['deployments']));
            $this->line('Collisions: '.count($report['collisions']).' | failures: '.count($report['failures']).' | pooled candidates: '.count($report['pooled_candidates']));
            foreach ($report['failures'] as $f) {
                $this->warn(json_encode($f));
            }
            foreach ($report['collisions'] as $c) {
                $this->warn(json_encode($c));
            }
            foreach ($report['pooled_candidates'] as $p) {
                $this->line(json_encode($p));
            }
        }

        return self::SUCCESS;
    }
}
