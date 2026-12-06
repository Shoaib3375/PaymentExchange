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
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Phase 1b D6c: explicit asset_network_id tag on custody accounts, the read-only listing
 * command, and the migration. Untagged accounts keep the earlier read-only derivation.
 */
class CustodyNetworkTagTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function usdtOnTwoNetworks(string $code = 'TAGUSDT'): array
    {
        $usdt = Currency::factory()->create(['code' => $code, 'status' => 'active']);
        $trc = AssetNetwork::create(['currency_id' => $usdt->id, 'network_id' => Network::factory()->create(['identifier' => $code.'TRC'])->id, 'decimals' => 6]);
        $erc = AssetNetwork::create(['currency_id' => $usdt->id, 'network_id' => Network::factory()->create(['identifier' => $code.'ERC'])->id, 'decimals' => 6]);

        return [$usdt, $trc, $erc];
    }

    private function custody(Currency $currency, string $credit, string $suffix, ?string $purpose = null, ?AssetNetwork $tag = null): LedgerAccount
    {
        $account = LedgerAccount::create([
            'code' => "TAG-CUSTODY-{$currency->id}-{$suffix}", 'name' => 'Custody tag test', 'owner_type' => 'platform',
            'owner_id' => null, 'currency_id' => $currency->id, 'account_type' => 'platform_treasury',
            'active' => true, 'purpose' => $purpose,
        ]);
        if ($tag !== null) {
            $this->tag($account, $tag);
        }
        $journal = JournalEntry::create([
            'reference_type' => 'test', 'reference_id' => $account->id, 'description' => 'custody seed',
            'status' => 'posted', 'actor_type' => 'system',
        ]);
        LedgerPosting::create([
            'journal_entry_id' => $journal->id, 'ledger_account_id' => $account->id, 'currency_id' => $currency->id,
            'debit' => '0.00000000', 'credit' => $credit,
        ]);

        return $account;
    }

    /** Same effect as the runbook UPDATE (the column is deliberately not mass-assignable). */
    private function tag(LedgerAccount $account, AssetNetwork $tag): void
    {
        DB::table('ledger_accounts')->where('id', $account->id)->update(['asset_network_id' => $tag->id]);
    }

    private function rows(string $assetCode): array
    {
        $rows = $this->actingAs($this->makeAdmin(), 'sanctum')->getJson('/api/v1/admin/finance/summary')
            ->assertOk()->json('custody_assets_by_asset');

        return array_values(array_filter($rows, fn ($r) => $r['asset_code'] === $assetCode));
    }

    public function test_usdt_on_two_networks_with_tags_yields_two_rows_even_with_no_usable_purpose(): void
    {
        [$usdt, $trc, $erc] = $this->usdtOnTwoNetworks();
        $this->custody($usdt, '100.00000000', 'a', 'hot_wallet', $trc);
        $this->custody($usdt, '40.50000000', 'b', null, $erc);

        $rows = collect($this->rows('TAGUSDT'))->keyBy('network');

        $this->assertCount(2, $rows);
        $this->assertSame('100.00000000', $rows['TAGUSDTTRC']['total']);
        $this->assertSame('40.50000000', $rows['TAGUSDTERC']['total']);
        $this->assertSame(['asset_code', 'network', 'total'], array_keys($rows['TAGUSDTTRC']));
    }

    public function test_tag_wins_over_a_conflicting_purpose(): void
    {
        [$usdt, $trc, $erc] = $this->usdtOnTwoNetworks();
        $this->custody($usdt, '5.00000000', 'a', 'custody_'.strtolower('TAGUSDTERC'), $trc);

        $this->assertSame('TAGUSDTTRC', $this->rows('TAGUSDT')[0]['network']);
    }

    public function test_untagged_account_of_a_multi_network_asset_stays_null_and_is_never_combined(): void
    {
        [$usdt, $trc] = $this->usdtOnTwoNetworks();
        $this->custody($usdt, '10.00000000', 'tagged', null, $trc);
        $this->custody($usdt, '20.00000000', 'u1');
        $this->custody($usdt, '30.00000000', 'u2');

        $rows = $this->rows('TAGUSDT');

        $this->assertCount(3, $rows, 'one row per account, nothing merged');
        $totals = collect($rows)->map(fn ($r) => [$r['network'], $r['total']])->sortBy(fn ($r) => $r[1])->values()->all();
        $this->assertSame([['TAGUSDTTRC', '10.00000000'], [null, '20.00000000'], [null, '30.00000000']], $totals);
    }

    public function test_untagged_single_network_and_purpose_fallbacks_still_work(): void
    {
        [$usdt, $trc, $erc] = $this->usdtOnTwoNetworks();
        $this->custody($usdt, '7.00000000', 'p', 'custody_tagusdterc');
        $this->assertSame('TAGUSDTERC', $this->rows('TAGUSDT')[0]['network']);

        $btc = Currency::factory()->create(['code' => 'TAGBTC', 'status' => 'active']);
        AssetNetwork::create(['currency_id' => $btc->id, 'network_id' => Network::factory()->create(['identifier' => 'TAGBTCNET'])->id, 'decimals' => 8]);
        $this->custody($btc, '1.00000000', 'x');
        $this->assertSame('TAGBTCNET', $this->rows('TAGBTC')[0]['network']);
    }

    public function test_a_tag_pointing_at_another_assets_network_is_not_trusted(): void
    {
        [$usdt] = $this->usdtOnTwoNetworks();
        [, $otherTrc] = $this->usdtOnTwoNetworks('TAGOTH');
        $this->custody($usdt, '9.00000000', 'bad', 'custody_tagusdttrc', $otherTrc);

        $rows = $this->rows('TAGUSDT');

        $this->assertNull($rows[0]['network'], 'invalid tag yields null, no fallback guess');
        $this->assertSame('9.00000000', $rows[0]['total']);
    }

    public function test_command_lists_untagged_and_invalid_accounts_only_and_changes_nothing(): void
    {
        [$usdt, $trc] = $this->usdtOnTwoNetworks();
        [, $otherTrc] = $this->usdtOnTwoNetworks('TAGOTH');
        $untagged = $this->custody($usdt, '20.00000000', 'u');
        $tagged = $this->custody($usdt, '10.00000000', 't', null, $trc);
        $invalid = $this->custody($usdt, '3.00000000', 'i', null, $otherTrc);
        $btc = Currency::factory()->create(['code' => 'TAGBTC', 'status' => 'active']);
        AssetNetwork::create(['currency_id' => $btc->id, 'network_id' => Network::factory()->create()->id, 'decimals' => 8]);
        $single = $this->custody($btc, '1.00000000', 's');

        $before = [DB::table('ledger_accounts')->get()->toJson(), DB::table('ledger_postings')->count(), DB::table('ledger_audit_events')->count()];

        $this->artisan('fintech:custody-untagged-accounts', ['--json' => true])->assertExitCode(0);
        $out = $this->listing();

        $byId = collect($out)->keyBy('account_id');
        $this->assertEqualsCanonicalizing([$untagged->id, $invalid->id], $byId->keys()->all());
        $this->assertSame('untagged', $byId[$untagged->id]['problem']);
        $this->assertSame('invalid_tag', $byId[$invalid->id]['problem']);
        $this->assertCount(2, $byId[$untagged->id]['asset_network_options']);
        $this->assertArrayNotHasKey($tagged->id, $byId->all());
        $this->assertArrayNotHasKey($single->id, $byId->all());

        $after = [DB::table('ledger_accounts')->get()->toJson(), DB::table('ledger_postings')->count(), DB::table('ledger_audit_events')->count()];
        $this->assertSame($before, $after, 'command is read-only');
    }

    public function test_command_reports_when_nothing_needs_tagging(): void
    {
        $this->artisan('fintech:custody-untagged-accounts')
            ->expectsOutputToContain('No custody accounts need a network tag.')
            ->assertExitCode(0);
    }

    public function test_documented_runbook_sql_works_with_the_ledger_guards_and_is_audited(): void
    {
        [$usdt, $trc] = $this->usdtOnTwoNetworks();
        $account = $this->custody($usdt, '12.00000000', 'rb');

        DB::transaction(function () use ($account, $trc): void {
            $changed = DB::update(
                'UPDATE ledger_accounts SET asset_network_id = ?, updated_at = now()
                 WHERE id = ? AND account_type = \'platform_treasury\' AND asset_network_id IS NULL
                   AND currency_id = (SELECT currency_id FROM asset_networks WHERE id = ?)',
                [$trc->id, $account->id, $trc->id]
            );
            $this->assertSame(1, $changed);
            DB::insert(
                'INSERT INTO ledger_audit_events (event, actor_type, actor_id, approver_type, approver_id, reason, meta, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?::json, now())',
                ['custody_network_tag', 'user', 1, 'user', 2, 'TICKET-1 tag custody account', json_encode(['ledger_account_id' => $account->id, 'asset_network_id' => $trc->id, 'previous' => null])]
            );
        });

        $this->assertSame('TAGUSDTTRC', $this->rows('TAGUSDT')[0]['network']);
        $this->assertSame(1, DB::table('ledger_audit_events')->where('event', 'custody_network_tag')->count());
        $this->assertSame('12.00000000', LedgerAccount::find($account->id)->computeBalance());
    }

    public function test_tagged_account_is_not_deletable_through_its_asset_network(): void
    {
        [$usdt, $trc] = $this->usdtOnTwoNetworks();
        $this->custody($usdt, '1.00000000', 'fk', null, $trc);

        $this->expectException(QueryException::class);
        DB::transaction(fn () => DB::table('asset_networks')->where('id', $trc->id)->delete());
    }

    public function test_migration_is_additive_idempotent_and_down_drops_only_the_column(): void
    {
        [$usdt, $trc] = $this->usdtOnTwoNetworks();
        $account = $this->custody($usdt, '4.00000000', 'm', 'keep_me', $trc);
        $migration = require database_path('migrations/2027_01_23_000002_add_asset_network_id_to_ledger_accounts.php');

        $migration->up(); // already applied: no-op
        $this->assertTrue(Schema::hasColumn('ledger_accounts', 'asset_network_id'));

        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('ledger_accounts', 'asset_network_id'));
        $this->assertSame('keep_me', DB::table('ledger_accounts')->where('id', $account->id)->value('purpose'));
        $this->assertSame(1, DB::table('ledger_postings')->where('ledger_account_id', $account->id)->count());

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumn('ledger_accounts', 'asset_network_id'));
        $this->assertNull(DB::table('ledger_accounts')->where('id', $account->id)->value('asset_network_id'), 'no backfill');
    }

    /** @return list<array<string, mixed>> */
    private function listing(): array
    {
        Artisan::call('fintech:custody-untagged-accounts', ['--json' => true]);

        return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    }
}
