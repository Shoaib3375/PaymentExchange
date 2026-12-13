<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\BuildsPrivateSendRows;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class MigrationsTest extends TestCase
{
    use BuildsPrivateSendRows;
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    public function test_all_five_tables_exist(): void
    {
        foreach (['quotes', 'transfers', 'transfer_events', 'provider_events', 'reconciliation_records'] as $t) {
            $this->assertNotNull(DB::selectOne('SELECT to_regclass(?) AS t', ["private_send_{$t}"])->t, $t);
        }
    }

    public function test_quote_requires_exactly_one_owner(): void
    {
        $this->expectException(QueryException::class);
        $this->makeQuoteRow(['user_id' => null, 'access_token_hash' => null]);
    }

    public function test_one_transfer_per_quote(): void
    {
        $quote = $this->makeQuoteRow();
        $this->makeTransferRow($quote);

        $this->expectException(QueryException::class);
        $this->makeTransferRow($quote);
    }

    public function test_awaiting_deposit_requires_provider_id_and_payin(): void
    {
        $quote = $this->makeQuoteRow();

        $this->expectException(QueryException::class);
        $this->makeTransferRow($quote, ['state' => 'awaiting_deposit']);
    }

    public function test_unknown_state_is_rejected(): void
    {
        $quote = $this->makeQuoteRow();

        $this->expectException(QueryException::class);
        $this->makeTransferRow($quote, ['state' => 'bogus']);
    }

    public function test_fee_amount_is_generated(): void
    {
        $quote = $this->makeQuoteRow()->refresh();

        $this->assertSame('10.013365000000000000', $quote->fee_amount);
    }

    public function test_transfer_events_are_append_only_at_database_level(): void
    {
        $transfer = $this->makeTransferRow($this->makeQuoteRow());
        DB::table('private_send_transfer_events')->insert([
            'transfer_id' => $transfer->id, 'seq' => 1, 'to_state' => 'create_requested', 'event_type' => 'create_intent',
            'source' => 'internal', 'dedupe_key' => str_repeat('a', 64), 'occurred_at' => now(),
        ]);

        $this->assertSqlState('P0001', fn () => DB::table('private_send_transfer_events')->update(['reason_code' => 'x']));
        $this->assertSqlState('P0001', fn () => DB::table('private_send_transfer_events')->delete());
        $this->assertSqlState('P0001', fn () => DB::unprepared('TRUNCATE private_send_transfer_events'));
    }

    public function test_provider_events_are_append_only_at_database_level(): void
    {
        DB::table('private_send_provider_events')->insert([
            'operation' => 'estimate', 'provider_mode' => 'mock', 'outcome' => 'success',
        ]);

        $this->assertSqlState('P0001', fn () => DB::table('private_send_provider_events')->update(['error_kind' => 'x']));
        $this->assertSqlState('P0001', fn () => DB::table('private_send_provider_events')->delete());
        $this->assertSqlState('P0001', fn () => DB::unprepared('TRUNCATE private_send_provider_events'));
    }

    public function test_open_reconciliation_record_is_deduplicated_per_kind(): void
    {
        $transfer = $this->makeTransferRow($this->makeQuoteRow());
        $row = ['transfer_id' => $transfer->id, 'kind' => 'create_unknown', 'severity' => 'critical'];
        DB::table('private_send_reconciliation_records')->insert($row);

        $this->assertSqlState('23505', fn () => DB::table('private_send_reconciliation_records')->insert($row));

        DB::table('private_send_reconciliation_records')->update(['status' => 'resolved']);
        DB::table('private_send_reconciliation_records')->insert($row);
        $this->assertSame(2, DB::table('private_send_reconciliation_records')->count());
    }

    public function test_down_refuses_while_rows_exist(): void
    {
        $this->makeQuoteRow();
        $migration = require base_path('database/migrations/2027_07_01_000001_create_private_send_quotes_table.php');

        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    private function assertSqlState(string $state, callable $fn): void
    {
        try {
            // A nested transaction becomes a savepoint, so the aborted statement does not poison the test transaction.
            DB::transaction($fn);
            $this->fail("Expected SQLSTATE {$state}");
        } catch (QueryException $e) {
            $this->assertSame($state, $e->getCode());
        }
    }
}
