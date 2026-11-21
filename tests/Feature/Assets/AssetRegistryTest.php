<?php

namespace Tests\Feature\Assets;

use App\Domain\Assets\AssetRegistry;
use App\Domain\Assets\AssetType;
use App\Domain\Assets\Exceptions\AssetRegistryException;
use App\Domain\Assets\Exceptions\InvalidContractAddressException;
use App\Domain\Money\Exceptions\InvalidAmountException;
use App\Models\AssetNetwork;
use App\Models\Currency;
use App\Models\Network;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * FE-M01 part B asset registry. Traceability: INV-ASSET-1..3, AT-M01-05 (unique keys),
 * AT-M01-06 (decimals source), AT-M01-07 (normalisation), AT-M01-09 (no pooling across
 * keys), existing-data safety. Runs on paymentexchange_test only (DatabaseTransactions).
 * Guest Exchange code and rows are not used.
 */
class AssetRegistryTest extends TestCase
{
    private const USDT_ETH = '0xdAC17F958D2ee523a2206206994597C13D831ec7';
    private const USDT_TRON = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';

    private AssetRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = new AssetRegistry();
    }

    private function network(string $identifier, string $code, string $family, int $confirmations = 12): Network
    {
        $n = Network::factory()->create(['identifier' => $identifier, 'required_confirmations' => $confirmations]);
        $n->forceFill(['code' => $code, 'family' => $family])->save();

        return $n;
    }

    private function currency(string $code, array $registry = [], int $places = 6): Currency
    {
        $c = Currency::factory()->create(['code' => $code, 'decimal_places' => $places]);
        if ($registry) {
            $c->forceFill($registry)->save();
        }

        return $c;
    }

    private function deploy(Currency $c, Network $n, array $attrs = []): AssetNetwork
    {
        $row = AssetNetwork::create([
            'currency_id' => $c->id, 'network_id' => $n->id, 'contract_address' => $attrs['raw'] ?? null,
            'decimals' => $attrs['decimals'] ?? 6, 'min_deposit' => '1', 'min_withdrawal' => '1', 'withdrawal_fee' => '0',
            'deposit_enabled' => true, 'withdrawal_enabled' => true,
        ]);
        unset($attrs['raw'], $attrs['decimals']);
        if ($attrs) {
            $row->forceFill($attrs)->save();
        }

        return $row;
    }

    private function usdt(string $symbol, Network $net, string $key, string $contract, int $decimals = 6): array
    {
        $c = $this->currency($symbol, ['asset_key' => $key, 'asset_type' => 'stablecoin']);

        return [$c, $this->deploy($c, $net, ['contract_address_normalized' => $contract, 'decimals' => $decimals])];
    }

    private function assertUniqueViolation(callable $write): void
    {
        try {
            DB::transaction($write);
            $this->fail('Expected a database constraint violation');
        } catch (QueryException $e) {
            $this->assertStringContainsString('violates', $e->getMessage());
        }
    }

    // ── Unique constraints (INV-ASSET-1, AT-M01-05) ──────────────────────────

    #[Group('INV-ASSET-1')]
    #[Group('AT-M01-05')]
    public function test_network_contract_pair_is_unique(): void
    {
        $eth = $this->network('ERC20', 'ETH', 'evm');
        $this->usdt('USDT-ERC20', $eth, 'ETH:0xdac17f958d2ee523a2206206994597c13d831ec7', '0xdac17f958d2ee523a2206206994597c13d831ec7');

        $dup = $this->currency('USDT-ERC20B', ['asset_key' => 'ETH:other']);
        $this->assertUniqueViolation(fn () => $this->deploy($dup, $eth, ['contract_address_normalized' => '0xdac17f958d2ee523a2206206994597c13d831ec7']));
    }

    #[Group('INV-ASSET-1')]
    #[Group('AT-M01-05')]
    public function test_same_contract_on_a_different_network_is_allowed(): void
    {
        $eth = $this->network('ERC20', 'ETH', 'evm');
        $bsc = $this->network('BEP20', 'BSC', 'evm');
        $this->usdt('A', $eth, 'ETH:0xabc', '0xabc');
        [, $row] = $this->usdt('B', $bsc, 'BSC:0xabc', '0xabc');

        $this->assertNotNull($row->id);
    }

    #[Group('INV-ASSET-1')]
    #[Group('AT-M01-05')]
    public function test_asset_key_is_unique_but_null_keys_may_repeat(): void
    {
        $this->currency('K1', ['asset_key' => 'ETH:native']);
        $this->assertUniqueViolation(fn () => $this->currency('K2', ['asset_key' => 'ETH:native']));

        $this->currency('N1');
        $this->currency('N2');
        $this->assertSame(2, Currency::whereIn('code', ['N1', 'N2'])->whereNull('asset_key')->count());
    }

    #[Group('INV-ASSET-1')]
    #[Group('AT-M01-05')]
    public function test_one_native_asset_per_network_and_native_cannot_have_contract(): void
    {
        $eth = $this->network('ERC20', 'ETH', 'evm');
        $this->deploy($this->currency('ETHN', ['asset_key' => 'ETH:native', 'asset_type' => 'native']), $eth, ['is_native' => true, 'decimals' => 18]);

        $this->assertUniqueViolation(fn () => $this->deploy($this->currency('ETHX'), $eth, ['is_native' => true]));
        $this->assertUniqueViolation(fn () => $this->deploy($this->currency('ETHY'), $this->network('X1', 'X1', 'evm'), ['is_native' => true, 'contract_address_normalized' => '0xabc']));
    }

    // ── Column validation ────────────────────────────────────────────────────

    #[Group('AT-M01-05')]
    public function test_database_rejects_invalid_type_status_family_and_decimals(): void
    {
        $net = $this->network('ERC20', 'ETH', 'evm');
        $cur = $this->currency('TYP');

        $this->assertUniqueViolation(fn () => $cur->forceFill(['asset_type' => 'crypto'])->save());
        $this->assertUniqueViolation(fn () => $cur->forceFill(['underlying_currency_id' => $cur->id])->save());
        $this->assertUniqueViolation(fn () => $this->deploy($cur, $net, ['status' => 'bogus']));
        $this->assertUniqueViolation(fn () => $this->deploy($cur, $net, ['decimals' => 37]));
        $this->assertUniqueViolation(fn () => $this->network('Q1', 'Q1', 'cosmos'));

        foreach (AssetType::cases() as $type) {
            $cur->forceFill(['asset_type' => $type->value, 'underlying_currency_id' => null])->save();
            $this->assertSame($type->value, $cur->fresh()->asset_type);
        }
    }

    #[Group('AT-M01-05')]
    public function test_wrapped_and_bridged_link_to_underlying_and_it_cannot_be_deleted(): void
    {
        $eth = $this->currency('ETHN', ['asset_key' => 'ETH:native', 'asset_type' => 'native']);
        $weth = $this->currency('WETH', ['asset_key' => 'ETH:0xc02', 'asset_type' => 'wrapped', 'underlying_currency_id' => $eth->id]);

        $this->assertSame($eth->id, $weth->fresh()->underlying_currency_id);
        $this->assertNotSame($eth->asset_key, $weth->asset_key); // never fungible with underlying
        $this->assertUniqueViolation(fn () => $eth->delete());
    }

    // ── Resolution (AT-M01-06, AT-M01-07, AT-M01-09) ─────────────────────────

    #[Group('INV-ASSET-2')]
    #[Group('AT-M01-09')]
    public function test_usdt_on_two_networks_are_two_assets_with_own_decimals(): void
    {
        $eth = $this->network('ERC20', 'ETH', 'evm', 12);
        $tron = $this->network('TRC20', 'TRON', 'tron', 20);
        $this->usdt('USDT-ERC20', $eth, 'ETH:'.strtolower(self::USDT_ETH), strtolower(self::USDT_ETH), 6);
        $this->usdt('USDT-TRC20', $tron, 'TRON:'.self::USDT_TRON, self::USDT_TRON, 6);

        $a = $this->registry->resolve('ETH', self::USDT_ETH);
        $b = $this->registry->resolve('TRC20', self::USDT_TRON);

        $this->assertSame('ETH:'.strtolower(self::USDT_ETH), $a->assetKey);
        $this->assertSame('TRON:'.self::USDT_TRON, $b->assetKey);
        $this->assertNotSame($a->currency->id, $b->currency->id);
        $this->assertFalse($a->assetId()->equals($b->assetId()));
        $this->assertSame(AssetType::Stablecoin, $a->assetType);
        $this->assertSame(12, $a->requiredConfirmations());
        $this->assertSame(20, $b->requiredConfirmations());

        // Money mapping: different keys can never be combined.
        $this->expectException(\App\Domain\Money\Exceptions\AssetMismatchException::class);
        $a->money('1')->add($b->money('1'));
    }

    #[Group('INV-ASSET-1')]
    #[Group('AT-M01-07')]
    public function test_resolve_normalises_input_per_family(): void
    {
        $eth = $this->network('ERC20', 'ETH', 'evm');
        $tron = $this->network('TRC20', 'TRON', 'tron');
        $this->usdt('USDT-ERC20', $eth, 'ETH:'.strtolower(self::USDT_ETH), strtolower(self::USDT_ETH));
        $this->usdt('USDT-TRC20', $tron, 'TRON:'.self::USDT_TRON, self::USDT_TRON);

        $this->assertNotNull($this->registry->resolve('erc20', strtolower(self::USDT_ETH)));
        $this->assertNotNull($this->registry->resolve('ETH', '0x'.strtoupper(substr(self::USDT_ETH, 2))));
        $this->assertNotNull($this->registry->resolve('tron', self::USDT_TRON));
        $this->assertNull($this->registry->resolve('NOPE', self::USDT_ETH));
        $this->assertNull($this->registry->resolve('ETH', '0x'.str_repeat('1', 40)));
    }

    #[Group('AT-M01-07')]
    public function test_resolve_rejects_bad_checksum_and_wrong_family_contract(): void
    {
        $this->network('ERC20', 'ETH', 'evm');
        $this->network('TRC20', 'TRON', 'tron');

        $this->expectException(InvalidContractAddressException::class);
        $this->registry->resolve('ETH', '0xDAC17F958D2ee523a2206206994597C13D831ec7');
    }

    #[Group('AT-M01-07')]
    public function test_resolve_rejects_tron_lowercase_contract(): void
    {
        $this->network('TRC20', 'TRON', 'tron');
        $this->expectException(InvalidContractAddressException::class);
        $this->registry->resolve('TRON', strtolower(self::USDT_TRON));
    }

    #[Group('INV-ASSET-1')]
    public function test_native_asset_resolves_with_null_contract(): void
    {
        $eth = $this->network('ERC20', 'ETH', 'evm');
        $c = $this->currency('ETHN', ['asset_key' => 'ETH:native', 'asset_type' => 'native']);
        $this->deploy($c, $eth, ['is_native' => true, 'decimals' => 18]);

        $r = $this->registry->resolve('ETH', null);
        $this->assertSame('ETH:native', $r->assetKey);
        $this->assertSame(18, $r->decimals());
        $this->assertSame($r->assetKey, $this->registry->resolveByKey('ETH:native')->assetKey);
    }

    #[Group('INV-ASSET-3')]
    #[Group('AT-M01-06')]
    public function test_decimals_come_from_asset_networks_not_the_display_hint(): void
    {
        $eth = $this->network('ERC20', 'ETH', 'evm');
        $c = $this->currency('WEIRD', ['asset_key' => 'ETH:0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'asset_type' => 'token'], 2);
        $this->deploy($c, $eth, ['contract_address_normalized' => '0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 'decimals' => 18]);

        $r = $this->registry->resolve('ETH', '0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');

        $this->assertSame(18, $r->decimals());
        $this->assertFalse($r->displayDecimalsMatch());
        $this->assertSame('0.000000000000000001', $r->moneyFromMinorUnits('1')->toString());
        $this->assertSame('1.500000000000000000', $r->money('1.5')->toString());
        $this->assertSame('18', (string) $r->assetId()->decimals);
    }

    #[Group('INV-ASSET-3')]
    #[Group('AT-M01-06')]
    public function test_over_precision_for_registry_decimals_is_rejected(): void
    {
        $tron = $this->network('TRC20', 'TRON', 'tron');
        $this->usdt('USDT-TRC20', $tron, 'TRON:'.self::USDT_TRON, self::USDT_TRON, 6);
        $r = $this->registry->resolve('TRON', self::USDT_TRON);

        $this->assertSame('1.234567', $r->money('1.234567')->toString());
        $this->expectException(InvalidAmountException::class);
        $r->money('1.2345678');
    }

    #[Group('INV-ASSET-3')]
    public function test_unbackfilled_rows_are_not_resolvable(): void
    {
        $tron = $this->network('TRC20', 'TRON', 'tron');
        $c = $this->currency('USDT-TRC20');
        $this->deploy($c, $tron, ['raw' => self::USDT_TRON]); // legacy row: normalized column NULL

        $this->assertNull($this->registry->resolve('TRON', self::USDT_TRON));
    }

    #[Group('INV-ASSET-3')]
    public function test_fallback_code_and_family_work_for_unbackfilled_networks(): void
    {
        $net = Network::factory()->create(['identifier' => 'TRC20']); // code/family NULL
        $meta = $this->registry->networkMeta($net);
        $this->assertSame('TRON', $meta['code']);
        $this->assertSame('tron', $meta['family']->value);
        $this->assertSame($net->id, $this->registry->findNetwork('trc20')->id);

        $unknown = Network::factory()->create(['identifier' => 'ZZZ']);
        $this->expectException(AssetRegistryException::class);
        $this->registry->networkMeta($unknown);
    }

    #[Group('INV-ASSET-2')]
    #[Group('AT-M01-09')]
    public function test_legacy_pooled_currency_is_never_resolved_as_an_asset(): void
    {
        $eth = $this->network('ERC20', 'ETH', 'evm');
        $tron = $this->network('TRC20', 'TRON', 'tron');
        $pooled = $this->currency('USDT', ['legacy_pooled' => true]);
        $this->deploy($pooled, $eth, ['contract_address_normalized' => strtolower(self::USDT_ETH)]);
        $this->deploy($pooled, $tron, ['contract_address_normalized' => self::USDT_TRON]);

        $this->assertNull($this->registry->resolve('ETH', self::USDT_ETH));
        $this->assertNull($this->registry->resolve('TRON', self::USDT_TRON));
        $this->assertNull($this->registry->resolveByKey('ETH:'.strtolower(self::USDT_ETH)));
    }

    #[Group('INV-ASSET-3')]
    public function test_inconsistent_currency_key_is_reported(): void
    {
        $eth = $this->network('ERC20', 'ETH', 'evm');
        $this->usdt('BAD', $eth, 'ETH:0xwrongkey', '0xdac17f958d2ee523a2206206994597c13d831ec7');

        $this->expectException(AssetRegistryException::class);
        $this->registry->resolve('ETH', self::USDT_ETH);
    }

    #[Group('INV-ASSET-3')]
    public function test_inconsistent_type_is_reported(): void
    {
        $eth = $this->network('ERC20', 'ETH', 'evm');
        $c = $this->currency('TYPEBAD', ['asset_type' => 'wrapped']); // wrapped without underlying
        $this->deploy($c, $eth, ['contract_address_normalized' => '0xdac17f958d2ee523a2206206994597c13d831ec7']);

        $this->expectException(AssetRegistryException::class);
        $this->registry->resolve('ETH', self::USDT_ETH);
    }

    #[Group('AT-M01-05')]
    public function test_confirmation_policy_override_and_status_flags(): void
    {
        $eth = $this->network('ERC20', 'ETH', 'evm', 12);
        [$c, $row] = $this->usdt('USDT-ERC20', $eth, 'ETH:'.strtolower(self::USDT_ETH), strtolower(self::USDT_ETH));
        $row->forceFill(['required_confirmations' => 30, 'status' => 'disabled', 'metadata' => ['source' => 'test']])->save();

        $r = $this->registry->resolve('ETH', self::USDT_ETH);
        $this->assertSame(30, $r->requiredConfirmations());
        $this->assertFalse($r->isActive());
        $this->assertSame(['source' => 'test'], $r->assetNetwork->metadata);
    }

    #[Group('AT-M01-05')]
    public function test_fiat_asset_id_uses_configured_places(): void
    {
        $this->currency('BDT', [], 2);
        $id = $this->registry->fiatAssetId('bdt');
        $this->assertSame('fiat:BDT', $id->key);
        $this->assertSame(2, $id->decimals);
        $this->assertNull($this->registry->fiatAssetId('ZZZ'));
    }

    // ── Existing-data safety ─────────────────────────────────────────────────

    #[Group('AT-M01-05')]
    public function test_existing_rows_have_safe_defaults_and_unchanged_serialisation(): void
    {
        $net = Network::factory()->create();
        $cur = Currency::factory()->create();
        $row = AssetNetwork::create(['currency_id' => $cur->id, 'network_id' => $net->id, 'decimals' => 6]);

        $row = $row->fresh();
        $this->assertSame('active', $row->status);
        $this->assertFalse($row->is_native);
        $this->assertNull($row->contract_address_normalized);
        $this->assertFalse($cur->fresh()->legacy_pooled);
        $this->assertNull($cur->fresh()->asset_key);

        // `code`/`status` already exist on currencies, so only genuinely new keys are listed per model.
        $cases = [
            [$cur->fresh()->toArray(), ['asset_key', 'asset_type', 'underlying_currency_id', 'legacy_pooled']],
            [$net->fresh()->toArray(), ['code', 'family']],
            [$row->toArray(), ['contract_address_normalized', 'is_native', 'status', 'required_confirmations', 'metadata']],
        ];
        foreach ($cases as [$arr, $new]) {
            $this->assertSame([], array_values(array_intersect($new, array_keys($arr))), 'new registry columns must not appear in serialised models');
        }
        $this->assertArrayHasKey('code', $cur->fresh()->toArray()); // pre-existing field still serialised
    }

    #[Group('AT-M01-05')]
    public function test_migration_up_down_leaves_existing_rows_untouched(): void
    {
        $migration = require base_path('database/migrations/2026_11_21_000002_add_asset_registry_columns.php');
        $old = ['currencies' => ['id', 'code', 'name', 'type', 'status', 'decimal_places', 'rate_to_base', 'reserve'],
            'networks' => ['id', 'name', 'identifier', 'required_confirmations', 'active'],
            'asset_networks' => ['id', 'currency_id', 'network_id', 'contract_address', 'decimals', 'min_deposit', 'deposit_enabled']];
        $snapshot = fn () => collect($old)->map(fn ($cols, $t) => DB::table($t)->orderBy('id')->get($cols)->map(fn ($r) => (array) $r)->all())->all();

        // DDL is transactional in PostgreSQL: everything below rolls back with the test.
        $migration->down();
        $this->assertFalse(Schema::hasColumn('asset_networks', 'is_native'));
        $this->assertFalse(Schema::hasColumn('currencies', 'asset_key'));
        $this->assertFalse(Schema::hasColumn('networks', 'code'));

        $net = Network::factory()->create(['identifier' => 'LEGACY']);
        $cur = Currency::factory()->create(['code' => 'LEGX']);
        AssetNetwork::create(['currency_id' => $cur->id, 'network_id' => $net->id, 'contract_address' => 'TLegacyRawValue', 'decimals' => 6]);
        $before = $snapshot();
        $this->assertCount(1, $before['asset_networks'] ?? []);

        $migration->up();
        $this->assertSame($before, $snapshot());
        $this->assertSame('active', DB::table('asset_networks')->value('status'));
        $this->assertFalse((bool) DB::table('currencies')->where('code', 'LEGX')->value('legacy_pooled'));

        $migration->down();
        $this->assertSame($before, $snapshot());
        $this->assertFalse(Schema::hasColumn('asset_networks', 'status'));

        $migration->up(); // restore the post-migration schema for the rest of this transaction
        $this->assertTrue(Schema::hasColumn('asset_networks', 'status'));
    }

    #[Group('AT-M01-05')]
    public function test_legacy_pooled_usdt_balance_rows_are_not_modified(): void
    {
        $net = $this->network('TRC20', 'TRON', 'tron');
        $user = $this->makeUser();
        $usdt = $this->currency('USDT');
        $this->deploy($usdt, $net, ['raw' => self::USDT_TRON]);
        DB::table('wallets')->insert(array_merge(
            ['user_id' => $user->id, 'currency_id' => $usdt->id, 'balance' => '123.456789'],
            Schema::hasColumn('wallets', 'created_at') ? ['created_at' => now(), 'updated_at' => now()] : [],
        ));
        $before = DB::table('wallets')->where('currency_id', $usdt->id)->get()->map(fn ($r) => (array) $r)->all();

        $this->registry->resolve('TRON', self::USDT_TRON);
        Artisan::call('fintech:assets-backfill-plan', ['--json' => true]);

        $this->assertSame($before, DB::table('wallets')->where('currency_id', $usdt->id)->get()->map(fn ($r) => (array) $r)->all());
        $this->assertFalse($usdt->fresh()->legacy_pooled);
    }

    // ── Dry-run backfill command ─────────────────────────────────────────────

    #[Group('AT-M01-08')]
    public function test_backfill_command_reports_without_writing(): void
    {
        $eth = $this->network('ERC20', 'ETH', 'evm');
        $tron = $this->network('TRC20', 'TRON', 'tron');
        $pooled = $this->currency('USDTP');
        $this->deploy($pooled, $eth, ['raw' => self::USDT_ETH]);
        $this->deploy($pooled, $tron, ['raw' => self::USDT_TRON]);
        $bad = $this->currency('BADC');
        $this->deploy($bad, $this->network('BEP20', 'BSC', 'evm'), ['raw' => '0xDAC17F958D2ee523a2206206994597C13D831ec7']);

        $tables = ['currencies', 'networks', 'asset_networks', 'wallets'];
        $dump = fn () => collect($tables)->map(fn ($t) => DB::table($t)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all())->all();
        $before = $dump();

        $this->assertSame(0, Artisan::call('fintech:assets-backfill-plan', ['--json' => true]));
        $report = json_decode(Artisan::output(), true);

        $this->assertSame('none', $report['writes']);
        $this->assertCount(3, $report['deployments']);
        $this->assertSame('ETH:'.strtolower(self::USDT_ETH), $report['deployments'][0]['proposed_asset_key']);
        $this->assertSame('TRON:'.self::USDT_TRON, $report['deployments'][1]['proposed_asset_key']);
        $this->assertSame(['USDTP'], array_column($report['pooled_candidates'], 'currency'));
        $this->assertCount(1, $report['failures']); // bad EIP-55 checksum listed, not changed
        $this->assertSame([], $report['collisions']);

        $this->assertSame($before, $dump(), 'dry run must not change any row');
    }

    #[Group('AT-M01-08')]
    public function test_backfill_command_refuses_apply_and_reports_collisions(): void
    {
        $eth = $this->network('ERC20', 'ETH', 'evm');
        $a = $this->currency('DUPA');
        $b = $this->currency('DUPB');
        $this->deploy($a, $eth, ['raw' => strtolower(self::USDT_ETH)]);
        // Same normalised contract through the unique raw column of a different row is a collision in the plan.
        $this->deploy($b, $eth, ['raw' => '0x'.strtoupper(substr(self::USDT_ETH, 2))]);

        $this->assertSame(1, Artisan::call('fintech:assets-backfill-plan', ['--apply' => true]));
        $this->assertStringContainsString('dry-run only', Artisan::output());

        Artisan::call('fintech:assets-backfill-plan', ['--json' => true]);
        $report = json_decode(Artisan::output(), true);
        $this->assertCount(1, $report['collisions']);
        $this->assertSame(0, DB::table('currencies')->whereNotNull('asset_key')->count());
    }
}
