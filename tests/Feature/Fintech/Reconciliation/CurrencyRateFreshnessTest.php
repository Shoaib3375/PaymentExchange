<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech\Reconciliation;

use App\Models\Currency;
use App\Services\Reconciliation\AssetUsdRateResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Phase 1b D5: currencies.rate_updated_at is the rate freshness signal, not updated_at.
 */
class CurrencyRateFreshnessTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2027_01_23_000001_add_rate_updated_at_to_currencies.php');
    }

    private function usdt(array $attrs = []): Currency
    {
        return Currency::factory()->create(array_merge(['code' => 'USDT', 'type' => 'stablecoin'], $attrs));
    }

    public function test_timestamp_is_set_on_create_and_on_rate_change(): void
    {
        $c = $this->usdt();
        $this->assertNotNull($c->fresh()->rate_updated_at);

        DB::table('currencies')->where('id', $c->id)->update(['rate_updated_at' => now()->subDays(5)]);
        $c = Currency::find($c->id);
        $c->update(['conversion_rate' => '1.00100000']);
        $this->assertTrue($c->fresh()->rate_updated_at->gt(now()->subMinute()));

        DB::table('currencies')->where('id', $c->id)->update(['rate_updated_at' => now()->subDays(5)]);
        Currency::find($c->id)->update(['rate_to_base' => '1.00200000']);
        $this->assertTrue($c->fresh()->rate_updated_at->gt(now()->subMinute()));
    }

    public function test_unrelated_edit_moves_updated_at_but_not_rate_updated_at(): void
    {
        $c = $this->usdt();
        $old = now()->subDays(40)->startOfSecond();
        DB::table('currencies')->where('id', $c->id)->update(['rate_updated_at' => $old, 'updated_at' => $old]);

        Currency::find($c->id)->update(['name' => 'Renamed', 'min_buy' => '11.00000000']);

        $fresh = $c->fresh();
        $this->assertTrue($fresh->updated_at->gt(now()->subMinute()), 'updated_at moves on any edit');
        $this->assertTrue($fresh->rate_updated_at->equalTo($old), 'rate_updated_at must not move');
    }

    public function test_saving_the_same_rate_value_does_not_move_the_timestamp(): void
    {
        $c = $this->usdt();
        $old = now()->subDays(3)->startOfSecond();
        DB::table('currencies')->where('id', $c->id)->update(['rate_updated_at' => $old]);

        Currency::find($c->id)->update(['conversion_rate' => '1.00000000']);

        $this->assertTrue($c->fresh()->rate_updated_at->equalTo($old));
    }

    public function test_resolver_trusts_a_fresh_rate_timestamp(): void
    {
        $this->usdt();
        $r = AssetUsdRateResolver::fromConfig()->resolve('USDT');

        $this->assertTrue($r['ok']);
        $this->assertNotNull($r['timestamp']);
    }

    public function test_resolver_ignores_a_fresh_updated_at_when_the_rate_is_old(): void
    {
        $c = $this->usdt();
        DB::table('currencies')->where('id', $c->id)->update([
            'rate_updated_at' => now()->subDays(90),
            'updated_at' => now(),
        ]);

        $r = AssetUsdRateResolver::fromConfig()->resolve('USDT');

        $this->assertFalse($r['ok']);
        $this->assertSame('rate_stale', $r['reason']);
    }

    public function test_null_rate_timestamp_is_stale(): void
    {
        $c = $this->usdt();
        DB::table('currencies')->where('id', $c->id)->update(['rate_updated_at' => null, 'updated_at' => now()]);

        $r = AssetUsdRateResolver::fromConfig()->resolve('USDT');

        $this->assertFalse($r['ok']);
        $this->assertSame('rate_stale', $r['reason']);
        $this->assertNull($r['timestamp']);
    }

    public function test_max_age_is_respected(): void
    {
        $c = $this->usdt();
        $now = Carbon::parse('2030-01-10 12:00:00');
        DB::table('currencies')->where('id', $c->id)->update(['rate_updated_at' => $now->copy()->subHours(10)]);

        $within = (new AssetUsdRateResolver(['max_age_hours' => 24], $now))->resolve('USDT');
        $beyond = (new AssetUsdRateResolver(['max_age_hours' => 5], $now))->resolve('USDT');

        $this->assertTrue($within['ok']);
        $this->assertFalse($beyond['ok']);
        $this->assertSame('rate_stale', $beyond['reason']);
    }

    public function test_migration_up_is_idempotent_and_backfills_only_from_rate_history(): void
    {
        $withHistory = $this->usdt();
        $noHistory = Currency::factory()->create(['code' => 'USDC', 'type' => 'stablecoin']);
        $recorded = now()->subDays(12)->startOfSecond();
        DB::table('exchange_rate_history')->insert([
            ['currency_id' => $withHistory->id, 'rate' => '1.00000000', 'recorded_at' => $recorded->copy()->subDays(2)],
            ['currency_id' => $withHistory->id, 'rate' => '1.00100000', 'recorded_at' => $recorded],
        ]);
        DB::table('currencies')->whereIn('id', [$withHistory->id, $noHistory->id])->update(['rate_updated_at' => null]);

        $m = $this->migration();
        $m->up();
        $m->up(); // idempotent

        $this->assertTrue(Schema::hasColumn('currencies', 'rate_updated_at'));
        $this->assertTrue(Currency::find($withHistory->id)->rate_updated_at->equalTo($recorded));
        $this->assertNull(Currency::find($noHistory->id)->rate_updated_at, 'no history: stays NULL, never copied from updated_at');
    }

    public function test_migration_up_does_not_overwrite_an_existing_value(): void
    {
        $c = $this->usdt();
        $kept = now()->subDays(1)->startOfSecond();
        DB::table('currencies')->where('id', $c->id)->update(['rate_updated_at' => $kept]);
        DB::table('exchange_rate_history')->insert(['currency_id' => $c->id, 'rate' => '1', 'recorded_at' => now()->subDays(30)]);

        $this->migration()->up();

        $this->assertTrue($c->fresh()->rate_updated_at->equalTo($kept));
    }

    public function test_migration_down_drops_only_the_new_column_and_is_repeatable(): void
    {
        $c = $this->usdt();
        $before = DB::table('currencies')->where('id', $c->id)->value('conversion_rate');

        $m = $this->migration();
        $m->down();
        $m->down();

        $this->assertFalse(Schema::hasColumn('currencies', 'rate_updated_at'));
        $this->assertSame($before, DB::table('currencies')->where('id', $c->id)->value('conversion_rate'));
        $this->assertSame(1, DB::table('currencies')->where('code', 'USDT')->count());

        $m->up(); // restore for the rest of the transaction-less schema
        $this->assertTrue(Schema::hasColumn('currencies', 'rate_updated_at'));
    }
}
