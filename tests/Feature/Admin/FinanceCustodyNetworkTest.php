<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AssetNetwork;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\LedgerPosting;
use App\Models\Network;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 1 hardening, item 7: custody_assets_by_asset reports a network derived
 * read-only from the asset registry. Balances are never split or combined.
 */
class FinanceCustodyNetworkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function network(string $identifier): Network
    {
        return Network::factory()->create(['identifier' => $identifier]);
    }

    private function register(Currency $currency, Network $network): void
    {
        AssetNetwork::create(['currency_id' => $currency->id, 'network_id' => $network->id, 'decimals' => 6]);
    }

    /** Creates a platform_treasury account holding $credit of the currency. */
    private function custody(Currency $currency, string $credit, ?string $purpose = null): LedgerAccount
    {
        $account = LedgerAccount::create([
            'code'         => 'TEST-CUSTODY-' . $currency->id . '-' . ($purpose ?? 'none'),
            'name'         => 'Custody test',
            'owner_type'   => 'platform',
            'owner_id'     => null,
            'currency_id'  => $currency->id,
            'account_type' => 'platform_treasury',
            'active'       => true,
            'purpose'      => $purpose,
        ]);

        $journal = JournalEntry::create([
            'reference_type' => 'test',
            'reference_id'   => $account->id,
            'description'    => 'custody seed',
            'status'         => 'posted',
            'actor_type'     => 'system',
        ]);

        LedgerPosting::create([
            'journal_entry_id'  => $journal->id,
            'ledger_account_id' => $account->id,
            'currency_id'       => $currency->id,
            'debit'             => '0.00000000',
            'credit'            => $credit,
        ]);

        return $account;
    }

    /** @return array<int, array{asset_code: string, network: ?string, total: string}> */
    private function custodyRows(string $assetCode): array
    {
        $rows = $this->actingAs($this->makeAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/finance/summary')
            ->assertOk()
            ->json('custody_assets_by_asset');

        return array_values(array_filter($rows, fn ($r) => $r['asset_code'] === $assetCode));
    }

    public function test_asset_on_a_single_network_reports_that_network(): void
    {
        $btc = Currency::factory()->create(['code' => 'CSTBTC', 'status' => 'active']);
        $this->register($btc, $this->network('CSTBTCNET'));
        $this->custody($btc, '2.50000000');

        $rows = $this->custodyRows('CSTBTC');

        $this->assertCount(1, $rows);
        $this->assertSame('CSTBTCNET', $rows[0]['network']);
        $this->assertSame('2.50000000', $rows[0]['total']);
        $this->assertSame(['asset_code', 'network', 'total'], array_keys($rows[0]));
    }

    public function test_usdt_on_two_networks_is_reported_as_two_separate_rows(): void
    {
        $usdt = Currency::factory()->create(['code' => 'CSTUSDT', 'status' => 'active']);
        $this->register($usdt, $this->network('CSTTRC'));
        $this->register($usdt, $this->network('CSTERC'));
        $this->custody($usdt, '100.00000000', 'cst_trc');
        $this->custody($usdt, '40.50000000', 'custody_cst_erc');

        $rows = collect($this->custodyRows('CSTUSDT'))->keyBy('network');

        $this->assertCount(2, $rows);
        $this->assertSame('100.00000000', $rows['CSTTRC']['total']);
        $this->assertSame('40.50000000', $rows['CSTERC']['total']);
    }

    public function test_multi_network_asset_without_per_network_account_has_null_network(): void
    {
        $usdt = Currency::factory()->create(['code' => 'CSTAMB', 'status' => 'active']);
        $this->register($usdt, $this->network('CSTAMB1'));
        $this->register($usdt, $this->network('CSTAMB2'));
        $this->custody($usdt, '75.00000000');

        $rows = $this->custodyRows('CSTAMB');

        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]['network']);
        $this->assertSame('75.00000000', $rows[0]['total']);
    }

    public function test_unrecognised_purpose_never_invents_a_network(): void
    {
        $usdt = Currency::factory()->create(['code' => 'CSTUNK', 'status' => 'active']);
        $this->register($usdt, $this->network('CSTUNK1'));
        $this->register($usdt, $this->network('CSTUNK2'));
        $this->custody($usdt, '10.00000000', 'cold_wallet');

        $this->assertNull($this->custodyRows('CSTUNK')[0]['network']);
    }

    public function test_asset_with_no_registered_network_has_null_network(): void
    {
        $fiat = Currency::factory()->create(['code' => 'CSTFIAT', 'status' => 'active']);
        $this->custody($fiat, '5.00000000');

        $rows = $this->custodyRows('CSTFIAT');

        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]['network']);
        $this->assertIsString($rows[0]['total']);
    }
}
