<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b1;

use App\Exceptions\Fintech\InsufficientFundsException;
use App\Exceptions\Fintech\InvalidHoldTransitionException;
use App\Models\WalletHold;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('phase2b1')]
class HoldTerminalAndRetryTest extends HoldStorageTestCase
{
    private function terminate(WalletHold $hold, string $how): WalletHold
    {
        return match ($how) {
            'EXPIRED' => $this->service->expire($hold->fresh(), 'corr-exp'),
            'RELEASED' => $this->service->release($hold->id, 'test', 1, 'corr-rel'),
            'SETTLED' => $this->service->fullSettle($hold->id, 1, 'corr-set'),
        };
    }

    /** @return array<string, array{0:string}> */
    public static function terminalStates(): array
    {
        return ['expired' => ['EXPIRED'], 'released' => ['RELEASED'], 'settled' => ['SETTLED']];
    }

    #[DataProvider('terminalStates')]
    public function test_db_refuses_any_update_of_a_terminal_row(string $state): void
    {
        $hold = $this->terminate($this->reserve('10.000000000000000000', '9201'.$state), $state);
        $this->assertSame($state, $hold->state);

        foreach ([['state' => 'RESERVED'], ['released_reason' => 'tamper'], ['metadata' => json_encode(['a' => 1])]] as $change) {
            $threw = false;
            DB::beginTransaction();
            try {
                DB::table('balance_holds')->where('id', $hold->id)->update($change);
            } catch (QueryException $e) {
                $threw = str_contains($e->getMessage(), 'terminal state');
            }
            DB::rollBack();
            $this->assertTrue($threw, "terminal {$state} row must refuse ".json_encode(array_keys($change)));
        }
        $this->assertSame($state, DB::table('balance_holds')->where('id', $hold->id)->value('state'));
    }

    public function test_db_refuses_delete_truncate_and_identity_change_of_wallet_rows(): void
    {
        $hold = $this->reserve('10.000000000000000000', '9202');

        foreach ([
            fn () => DB::table('balance_holds')->where('id', $hold->id)->delete(),
            fn () => DB::table('balance_holds')->where('id', $hold->id)->update(['amount' => '11']),
            fn () => DB::table('balance_holds')->where('id', $hold->id)->update(['attempt' => 2]),
            fn () => DB::table('balance_holds')->where('id', $hold->id)->update(['reference_key' => 'other']),
            fn () => DB::table('balance_holds')->where('id', $hold->id)->update(['hold_kind' => 'ledger_account', 'ledger_account_id' => 1]),
            fn () => DB::statement('TRUNCATE balance_holds'),
        ] as $i => $op) {
            $threw = false;
            DB::beginTransaction();
            try {
                $op();
            } catch (QueryException) {
                $threw = true;
            }
            DB::rollBack();
            $this->assertTrue($threw, "operation #{$i} must be refused");
        }
        $this->assertSame('RESERVED', DB::table('balance_holds')->where('id', $hold->id)->value('state'));
    }

    public function test_application_refuses_to_transition_terminal_holds(): void
    {
        $hold = $this->terminate($this->reserve('10.000000000000000000', '9203'), 'EXPIRED');
        $this->expectException(InvalidHoldTransitionException::class);
        $this->service->release($hold->id, 'revive', 1, 'c');
    }

    public function test_retry_after_expiry_creates_a_new_attempt_and_never_touches_the_old_row(): void
    {
        $first = $this->reserve('100.000000000000000000', '9301');
        $this->service->expire($first->fresh(), 'corr-1');
        $oldSnapshot = (array) DB::table('balance_holds')->where('id', $first->id)->first();

        $second = $this->reserve('100.000000000000000000', '9301');

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(2, (int) $second->attempt);
        $this->assertSame('RESERVED', $second->state);
        $this->assertSame($oldSnapshot, (array) DB::table('balance_holds')->where('id', $first->id)->first(), 'expired attempt must be byte-identical');
        $this->assertSame('EXPIRED', DB::table('balance_holds')->where('id', $first->id)->value('state'));

        // Idempotent while the new attempt is active.
        $this->assertSame($second->id, $this->reserve('100.000000000000000000', '9301')->id);
        $this->assertSame(2, DB::table('balance_holds')->where('hold_kind', 'wallet')->where('reference_key', '9301')->count());

        // A third attempt after releasing the second.
        $this->service->release($second->id, 'user cancelled', 1, 'corr-2');
        $third = $this->reserve('100.000000000000000000', '9301');
        $this->assertSame(3, (int) $third->attempt);
    }

    public function test_retry_after_expiry_revalidates_funds_under_the_wallet_lock(): void
    {
        $first = $this->reserve('100.000000000000000000', '9302');
        $this->service->expire($first->fresh(), 'c');
        $this->reserve('950.000000000000000000', '9303'); // other reservation now holds most of the 1000.00 balance

        $this->expectException(InsufficientFundsException::class);
        try {
            $this->reserve('100.000000000000000000', '9302');
        } finally {
            $this->assertSame(1, DB::table('balance_holds')->where('hold_kind', 'wallet')->where('reference_key', '9302')->count(), 'no new attempt row on failed validation');
        }
    }

    public function test_settled_reference_cannot_get_a_new_attempt(): void
    {
        $this->terminate($this->reserve('10.000000000000000000', '9304'), 'SETTLED');
        $this->expectException(InvalidHoldTransitionException::class);
        $this->reserve('10.000000000000000000', '9304');
    }

    public function test_every_attempt_writes_audit_and_outbox_with_attempt_numbers(): void
    {
        $first = $this->reserve('10.000000000000000000', '9305');
        $this->service->expire($first->fresh(), 'c');
        $second = $this->reserve('10.000000000000000000', '9305');

        foreach ([[$first, 1, null], [$second, 2, $first->id]] as [$hold, $attempt, $previous]) {
            $audit = DB::table('financial_audit_entries')->where('entity_type', 'wallet_hold')->where('entity_id', (string) $hold->id)->where('action', 'hold.reserved')->get();
            $this->assertCount(1, $audit, "audit row for attempt {$attempt}");
            $after = json_decode((string) $audit[0]->after_state, true);
            $this->assertSame($attempt, $after['attempt']);
            $this->assertSame($previous, $after['previous_hold_id']);
            $this->assertSame(1, DB::table('outbox_events')->where('event_type', 'hold.reserved')->whereRaw("payload->'entity'->>'id' = ?", [(string) $hold->id])->count());
        }
    }

    public function test_database_allows_only_one_active_attempt_per_reference_and_unique_attempt_numbers(): void
    {
        $first = $this->reserve('10.000000000000000000', '9306');
        $row = (array) DB::table('balance_holds')->where('id', $first->id)->first();
        unset($row['id']);

        foreach ([['attempt' => 2], ['attempt' => 1, 'state' => 'RELEASED']] as $i => $override) {
            $threw = false;
            DB::beginTransaction();
            try {
                DB::table('balance_holds')->insert(array_merge($row, $override));
            } catch (QueryException) {
                $threw = true;
            }
            DB::rollBack();
            $this->assertTrue($threw, "duplicate #{$i} must be refused (second active attempt / duplicate attempt number)");
        }
    }
}
