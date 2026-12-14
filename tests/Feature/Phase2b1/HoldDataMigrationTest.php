<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b1;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\HoldFixtureBypass;

#[Group('phase2b1')]
class HoldDataMigrationTest extends HoldStorageTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['fintech.wallet.holds_enabled' => false]); // the copy requires a quiet table
    }

    private function seedLegacyRows(): void
    {
        $rows = [
            ['RESERVED', '100.000000000000000000', '0', 'r1'],
            ['PARTIALLY_SETTLED', '50.500000000000000000', '20.250000000000000000', 'r2'],
            ['SETTLED', '30.000000000000000000', '30.000000000000000000', 'r3'],
            ['RELEASED', '12.000000000000000000', '0', 'r4'],
            ['EXPIRED', '7.123456789012345678', '0', 'r5'],
        ];
        foreach ($rows as [$state, $amount, $settled, $ref]) {
            DB::table('wallet_holds')->insert([
                'wallet_id' => $this->walletId, 'user_id' => $this->userId, 'asset_id' => $this->assetId,
                'amount' => $amount, 'settled_amount' => $settled, 'purpose' => 'WITHDRAWAL',
                'reference_type' => 'withdraw_request', 'reference_id' => $ref, 'state' => $state,
                'expires_at' => now()->addDay(), 'metadata' => json_encode(['k' => $ref]),
                'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
            ]);
        }
    }

    private function migratedRows(): Collection
    {
        return DB::table('balance_holds')->where('hold_kind', 'wallet')->whereNotNull('source_wallet_hold_id')->orderBy('source_wallet_hold_id')->get();
    }

    public function test_dry_run_is_the_default_and_writes_nothing(): void
    {
        $this->seedLegacyRows();
        $exit = Artisan::call('fintech:holds-migrate-storage');
        $out = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('mode=DRY-RUN', $out);
        $this->assertStringContainsString('to_copy=5', $out);
        $this->assertCount(0, $this->migratedRows());
    }

    public function test_execute_copies_rows_verbatim_and_sums_per_state_match(): void
    {
        $this->seedLegacyRows();
        $before = DB::table('balance_holds')->where('hold_kind', 'ledger_account')->count();

        $exit = Artisan::call('fintech:holds-migrate-storage', ['--execute' => true]);
        $out = Artisan::output();

        $this->assertSame(0, $exit, $out);
        $this->assertStringContainsString('Verified', $out);
        $src = DB::table('wallet_holds')->orderBy('id')->get();
        $dst = $this->migratedRows();
        $this->assertCount(5, $dst);
        foreach ($src as $i => $s) {
            $d = $dst[$i];
            $this->assertSame((int) $s->id, (int) $d->source_wallet_hold_id, 'source id recorded');
            $this->assertSame($s->state, $d->state);
            $this->assertSame($s->reference_id, $d->reference_key);
            $this->assertSame(0, bccomp((string) $s->amount, (string) $d->amount, 18));
            $this->assertSame(0, bccomp((string) $s->settled_amount, (string) $d->settled_amount, 18));
            $this->assertSame((int) $s->wallet_id, (int) $d->wallet_id);
            $this->assertSame(1, (int) $d->attempt);
            $this->assertNull($d->ledger_account_id);
            $this->assertSame(json_decode((string) $s->metadata, true), json_decode((string) $d->metadata, true));
        }
        $this->assertSame($before, DB::table('balance_holds')->where('hold_kind', 'ledger_account')->count(), 'legacy rows untouched');
        $this->assertSame(5, DB::table('wallet_holds')->count(), 'wallet_holds is never deleted from');
        $this->assertSame(0, bccomp(
            (string) DB::table('wallet_holds')->sum('amount'),
            (string) DB::table('balance_holds')->where('hold_kind', 'wallet')->whereNotNull('source_wallet_hold_id')->sum('amount'),
            18,
        ));
    }

    public function test_second_execute_is_a_no_op(): void
    {
        $this->seedLegacyRows();
        Artisan::call('fintech:holds-migrate-storage', ['--execute' => true]);
        $ids = $this->migratedRows()->pluck('id')->all();

        $exit = Artisan::call('fintech:holds-migrate-storage', ['--execute' => true]);
        $out = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('to_copy=0 already_migrated=5', $out);
        $this->assertSame($ids, $this->migratedRows()->pluck('id')->all());
    }

    public function test_execute_is_refused_while_holds_are_enabled(): void
    {
        $this->seedLegacyRows();
        config(['fintech.wallet.holds_enabled' => true]);

        $this->assertSame(1, Artisan::call('fintech:holds-migrate-storage', ['--execute' => true]));
        $this->assertStringContainsString('REFUSED', Artisan::output());
        $this->assertCount(0, $this->migratedRows());
    }

    public function test_reports_a_mismatch_with_exit_1_when_a_destination_row_was_altered(): void
    {
        $this->seedLegacyRows();
        Artisan::call('fintech:holds-migrate-storage', ['--execute' => true]);
        HoldFixtureBypass::run(fn () => DB::table('balance_holds')->where('source_wallet_hold_id', DB::table('wallet_holds')->min('id'))->update(['state' => 'DISPUTED']));

        $this->assertSame(1, Artisan::call('fintech:holds-migrate-storage', ['--execute' => true]));
        $this->assertStringContainsString('DIFF', Artisan::output());
    }
}
