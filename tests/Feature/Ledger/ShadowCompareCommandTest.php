<?php

namespace Tests\Feature\Ledger;

use App\Models\JournalEntry;
use App\Models\LedgerPosting;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** AT-M02-11: dry-run backfill plan. Read-only, refuses --apply. */
class ShadowCompareCommandTest extends LedgerTestCase
{
    private function wallet(int $userId, int $currencyId, string $balance): void
    {
        DB::table('wallets')->insert([
            'user_id' => $userId, 'currency_id' => $currencyId, 'balance' => $balance,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_reports_a_difference_and_a_proposed_opening_balance_without_writing(): void
    {
        $user = $this->makeUser();
        $this->wallet($user->id, $this->bdt->id, '100.00');
        $before = [JournalEntry::query()->count(), LedgerPosting::query()->count(), DB::table('outbox_events')->count(), DB::table('wallets')->sum('balance')];

        $code = Artisan::call('fintech:ledger-shadow-compare', ['--json' => true]);
        $report = json_decode(Artisan::output(), true);

        $this->assertSame(0, $code);
        $this->assertSame('none', $report['writes']);
        $diff = collect($report['differences'])->firstWhere('user_id', $user->id);
        $this->assertSame('100', $diff['difference']);
        $this->assertSame('opening_balance', $diff['proposed_opening_balance']['entry_kind']);
        $this->assertSame('C', $diff['proposed_opening_balance']['customer_side']);
        $this->assertStringContainsString('NOT APPLIED', $diff['proposed_opening_balance']['status']);
        $this->assertSame($before, [JournalEntry::query()->count(), LedgerPosting::query()->count(), DB::table('outbox_events')->count(), DB::table('wallets')->sum('balance')]);
    }

    public function test_a_matching_wallet_is_not_reported(): void
    {
        $user = $this->makeUser();
        $this->wallet($user->id, $this->bdt->id, '25.00');
        $this->ledger->post($this->depositDraft($this->customer($this->bdt, $user->id), $this->custody($this->bdt), $this->bdt, '25.00'));

        Artisan::call('fintech:ledger-shadow-compare', ['--json' => true]);
        $report = json_decode(Artisan::output(), true);

        $this->assertNull(collect($report['differences'])->firstWhere('user_id', $user->id));
        $this->assertGreaterThanOrEqual(1, $report['wallets_matching']);
    }

    public function test_pooled_legacy_wallets_are_listed_separately(): void
    {
        $user = $this->makeUser();
        $pooled = $this->fiat('POOL', 6);
        DB::table('currencies')->where('id', $pooled->id)->update(['legacy_pooled' => true]);
        $this->wallet($user->id, $pooled->id, '9.000000');

        Artisan::call('fintech:ledger-shadow-compare', ['--json' => true]);
        $report = json_decode(Artisan::output(), true);

        $this->assertNull(collect($report['differences'])->firstWhere('user_id', $user->id));
        $this->assertSame('9', collect($report['pooled_legacy'])->firstWhere('user_id', $user->id)['wallet_balance']);
    }

    public function test_apply_is_refused(): void
    {
        $before = JournalEntry::query()->count();
        $this->assertSame(1, Artisan::call('fintech:ledger-shadow-compare', ['--apply' => true]));
        $this->assertStringContainsString('dry-run only', Artisan::output());
        $this->assertSame($before, JournalEntry::query()->count());
    }
}
