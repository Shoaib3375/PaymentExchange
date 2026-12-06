<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Models\AssetNetwork;
use App\Models\LedgerAccount;
use Illuminate\Console\Command;

/**
 * fintech:custody-untagged-accounts
 *
 * Read-only. Lists custody (platform_treasury) ledger accounts whose asset is registered on
 * more than one network but which carry no asset_network_id tag (or carry a tag that belongs
 * to another asset). Nothing is written or auto-assigned: the owner tags accounts through the
 * audited runbook in docs/fintech/CUSTODY_NETWORK_TAGGING.md.
 */
class CustodyUntaggedAccountsCommand extends Command
{
    protected $signature = 'fintech:custody-untagged-accounts
                            {--include-inactive : Also list inactive accounts}
                            {--json : Print JSON instead of a table}';

    protected $description = 'List custody accounts of multi-network assets without a valid network tag (read-only).';

    public function handle(): int
    {
        $query = LedgerAccount::query()->with('currency')->where('account_type', 'platform_treasury')->orderBy('id');
        if (! $this->option('include-inactive')) {
            $query->where('active', true);
        }
        $accounts = $query->get();

        $networksByCurrency = AssetNetwork::with('network')
            ->whereIn('currency_id', $accounts->pluck('currency_id')->unique()->all())
            ->get()
            ->groupBy('currency_id');

        $rows = [];
        foreach ($accounts as $account) {
            $options = $networksByCurrency->get($account->currency_id, collect());
            if ($options->count() < 2) {
                continue; // single/no network assets never need a tag
            }

            $problem = null;
            if ($account->asset_network_id === null) {
                $problem = 'untagged';
            } elseif ($options->firstWhere('id', (int) $account->asset_network_id) === null) {
                $problem = 'invalid_tag';
            }
            if ($problem === null) {
                continue;
            }

            $rows[] = [
                'account_id' => $account->id,
                'code' => $account->code,
                'asset' => $account->currency->code ?? 'UNKNOWN',
                'purpose' => $account->purpose,
                'problem' => $problem,
                'balance' => $account->computeBalance(),
                'asset_network_options' => $options
                    ->map(fn (AssetNetwork $an) => ['asset_network_id' => $an->id, 'network' => $an->network?->identifier])
                    ->values()->all(),
            ];
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($rows, JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        if ($rows === []) {
            $this->info('No custody accounts need a network tag.');

            return self::SUCCESS;
        }

        $this->table(
            ['account_id', 'code', 'asset', 'purpose', 'problem', 'balance', 'asset_network options (id=network)'],
            array_map(fn (array $r) => [
                $r['account_id'], $r['code'], $r['asset'], $r['purpose'] ?? '-', $r['problem'], $r['balance'],
                implode(', ', array_map(fn ($o) => "{$o['asset_network_id']}={$o['network']}", $r['asset_network_options'])),
            ], $rows)
        );
        $this->line(count($rows).' account(s) listed. Nothing was changed. See docs/fintech/CUSTODY_NETWORK_TAGGING.md.');

        return self::SUCCESS;
    }
}
