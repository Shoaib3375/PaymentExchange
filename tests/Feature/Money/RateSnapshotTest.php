<?php

namespace Tests\Feature\Money;

use App\Domain\Money\AssetId;
use App\Domain\Money\Fx\CustomerQuote;
use App\Domain\Money\Fx\Direction;
use App\Domain\Money\Fx\Rate;
use App\Domain\Money\Fx\RateSnapshotRecorder;
use App\Domain\Money\Money;
use App\Domain\Money\RoundingMode;
use App\Models\RateSnapshot;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * FE-M01 part A rate snapshots. Traceability: AT-M01-04 (immutable snapshot, executed
 * values never recomputed with a later rate). Runs on paymentexchange_test only
 * (DatabaseTransactions from Tests\TestCase).
 */
class RateSnapshotTest extends TestCase
{
    private AssetId $usdt;
    private AssetId $bdt;
    private DateTimeImmutable $t0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usdt = AssetId::of('TRON:TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', 6);
        $this->bdt = AssetId::of('fiat:BDT', 2);
        $this->t0 = new DateTimeImmutable('2026-11-21 10:00:00.123456', new DateTimeZone('UTC'));
    }

    private function quote(string $bid = '120.10', string $ask = '121.30', string $amount = '10.123456'): CustomerQuote
    {
        return CustomerQuote::create(
            Rate::of($this->usdt, $this->bdt, $bid, $ask, 'unit-test', $this->t0, null, '120.70'),
            Direction::SELL,
            Money::of($this->usdt, $amount),
            RoundingMode::FLOOR,
            $this->t0,
            60,
        );
    }

    #[Group('AT-M01-04')]
    public function test_table_exists_without_touching_existing_tables(): void
    {
        $this->assertTrue(Schema::hasTable('rate_snapshots'));
        $this->assertFalse(Schema::hasColumn('exchange_requests', 'rate_snapshot_id'));
        $this->assertFalse(Schema::hasColumn('orders', 'rate_snapshot_id'));
    }

    #[Group('AT-M01-04')]
    public function test_record_and_rehydrate_returns_stored_values_not_a_recalculation(): void
    {
        $recorder = new RateSnapshotRecorder();
        $original = $this->quote();
        $row = $recorder->record($original, 'exchange_request', 42, 'idem-1', ['note' => 'fixture']);

        $this->assertSame('1215.82', $row->quote_amount);
        $this->assertSame('1215.82706560', $row->exact_quote_amount);
        $this->assertSame('120.10', $row->customer_rate);
        $this->assertSame(['note' => 'fixture'], $row->payload);

        $fresh = RateSnapshot::query()->findOrFail($row->id);
        $restored = $recorder->toQuote($fresh);

        $this->assertSame('1215.82', $restored->quoteAmount->toString());
        $this->assertTrue($original->rounding->exact->equals($restored->rounding->exact));
        $this->assertTrue($original->rounding->residual->equals($restored->rounding->residual));
        $this->assertSame('SELL', $restored->direction->value);
        // Rates are numerically equal after the round trip; trailing zeros are not significant.
        $this->assertTrue(\Brick\Math\BigDecimal::of('120.10')->isEqualTo($restored->customerRate()));
        $this->assertSame('v1', $restored->pricingVersion);
        $this->assertEquals(
            $original->expiresAt->format('Y-m-d H:i:s.u'),
            $restored->expiresAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')
        );

        // A later, different market rate does not change the stored quote.
        $recorder->record($this->quote('130.00', '131.00'), 'exchange_request', 43, 'idem-2');
        $again = $recorder->toQuote(RateSnapshot::query()->findOrFail($row->id));
        $this->assertSame('1215.82', $again->quoteAmount->toString());
    }

    #[Group('AT-M01-04')]
    public function test_idempotency_key_returns_first_row(): void
    {
        $recorder = new RateSnapshotRecorder();
        $a = $recorder->record($this->quote(), null, null, 'same-key');
        $b = $recorder->record($this->quote('130.00', '131.00'), null, null, 'same-key');

        $this->assertSame($a->id, $b->id);
        $this->assertSame('120.10', $b->customer_rate);
        $this->assertSame(1, RateSnapshot::query()->where('idempotency_key', 'same-key')->count());
    }

    #[Group('AT-M01-04')]
    public function test_precision_survives_postgres_numeric(): void
    {
        $eth = AssetId::of('ETH:native', 18);
        $quote = CustomerQuote::create(
            Rate::of($eth, $this->usdt, '3000.123456789012345678', '3000.123456789012345679', 'unit-test', $this->t0),
            Direction::SELL,
            Money::ofMinorUnits($eth, '1000000000000000001'),
            RoundingMode::HALF_EVEN,
            $this->t0,
            60,
        );
        $recorder = new RateSnapshotRecorder();
        $row = $recorder->record($quote);
        $restored = $recorder->toQuote(RateSnapshot::query()->findOrFail($row->id));

        $this->assertSame('3000.123457', $restored->quoteAmount->toString());
        $this->assertTrue($quote->rounding->exact->equals($restored->rounding->exact));
        $this->assertSame('1.000000000000000001', $restored->baseAmount->toString());
    }

    #[Group('AT-M01-04')]
    public function test_model_refuses_update_and_delete(): void
    {
        $row = (new RateSnapshotRecorder())->record($this->quote());

        try {
            $row->update(['source' => 'changed']);
            $this->fail('update must be refused');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(LogicException::class);
        $row->delete();
    }

    #[Group('AT-M01-04')]
    public function test_database_trigger_blocks_update_and_delete(): void
    {
        $row = (new RateSnapshotRecorder())->record($this->quote());

        foreach (['update' => fn () => DB::table('rate_snapshots')->where('id', $row->id)->update(['source' => 'x']),
            'delete' => fn () => DB::table('rate_snapshots')->where('id', $row->id)->delete()] as $name => $op) {
            DB::statement('SAVEPOINT immut');
            try {
                $op();
                $this->fail("{$name} was not blocked by the trigger");
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertStringContainsString('immutable', $e->getMessage());
            }
            DB::statement('ROLLBACK TO SAVEPOINT immut');
        }
        $this->assertSame('unit-test', DB::table('rate_snapshots')->where('id', $row->id)->value('source'));
    }

    #[Group('AT-M01-04')]
    public function test_check_constraints_reject_inconsistent_rows(): void
    {
        $row = (new RateSnapshotRecorder())->record($this->quote());
        $values = (array) DB::table('rate_snapshots')->where('id', $row->id)->first();
        unset($values['id']);
        $values['idempotency_key'] = null;

        foreach ([['bid' => '0'], ['direction' => 'HOLD'], ['expires_at' => $values['quoted_at']]] as $i => $patch) {
            DB::statement('SAVEPOINT chk');
            try {
                DB::table('rate_snapshots')->insert(array_merge($values, $patch));
                $this->fail("constraint case {$i} accepted");
            } catch (\Illuminate\Database\QueryException) {
                $this->addToAssertionCount(1);
            }
            DB::statement('ROLLBACK TO SAVEPOINT chk');
        }
    }
}
