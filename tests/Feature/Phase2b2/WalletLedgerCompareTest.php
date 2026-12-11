<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b2;

use App\Models\Currency;
use App\Models\LedgerAccount;
use App\Models\ReconciliationCase;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Fintech\WalletLedgerComparator;
use App\Services\Outbox\EventSchemaRegistry;
use App\Services\WalletLedgerService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Phase 2B-2 (O5): fintech:wallet-ledger-compare. Operational wallets.balance stays the source; the
 * command compares, never corrects, and opens one idempotent wallet_ledger_drift case per drifting wallet.
 * Flags are set per test only (the ledger flag is OFF by default and stays off in config).
 */
#[Group('phase2b2')]
class WalletLedgerCompareTest extends TestCase
{
    private int $seq = 0;

    private function currency(): Currency
    {
        return Currency::factory()->create([
            'code' => 'L'.strtoupper(Str::random(5)), 'type' => 'stablecoin', 'status' => 'active',
        ]);
    }

    /** @return array{0:User,1:Wallet} */
    private function wallet(Currency $currency, string $balance = '0'): array
    {
        $user = User::factory()->create([
            'name' => 'Secret Person '.(++$this->seq), 'email' => "p2b2-compare-{$this->seq}-".Str::random(6).'@example.test',
            'status' => 'active', 'kyc_status' => 'approved', 'country' => 'US',
        ]);
        $wallet = Wallet::create(['user_id' => $user->id, 'currency_id' => $currency->id, 'balance' => $balance, 'status' => 'active']);

        return [$user, $wallet];
    }

    /** Credit through the real wallet path, which mirrors the movement into the legacy customer_asset account. */
    private function mirroredCredit(Wallet $wallet, string $amount): void
    {
        app(WalletLedgerService::class)->credit($wallet, $amount, 'deposit', null, null, 'p2b2 compare fixture');
    }

    private function ledgerOn(): void
    {
        config(['fintech.ledger.enabled' => true]);
    }

    /** @return array{0:int,1:string,2:array<string,mixed>|null} exit, raw output, decoded JSON (when --json) */
    private function compare(array $args = []): array
    {
        $exit = Artisan::call('fintech:wallet-ledger-compare', $args);
        $out = Artisan::output();

        return [$exit, $out, ! empty($args['--json']) ? json_decode($out, true) : null];
    }

    /** @return array<string,mixed> */
    private function resultFor(array $json, Wallet $wallet): array
    {
        foreach ($json['results'] as $r) {
            if ($r['wallet_id'] === (int) $wallet->id) {
                return $r;
            }
        }
        $this->fail("wallet {$wallet->id} missing from the results");
    }

    private function fingerprint(): string
    {
        $parts = [];
        foreach (['wallets', 'wallet_transactions', 'ledger_postings', 'journal_entries', 'ledger_accounts', 'balance_holds'] as $t) {
            $parts[$t] = DB::table($t)->orderBy('id')->get()->toJson();
        }

        return md5(json_encode($parts));
    }

    private function driftCases(Wallet $wallet): int
    {
        return ReconciliationCase::where('case_type', 'wallet_ledger_drift')->where('internal_ref', 'wallet:'.$wallet->id)->count();
    }

    public function test_match_when_the_mirrored_legacy_account_equals_the_wallet(): void
    {
        $this->ledgerOn();
        $c = $this->currency();
        [, $wallet] = $this->wallet($c);
        $this->mirroredCredit($wallet, '125.50000000');
        $this->assertSame(1, DB::table('ledger_accounts')->where('owner_id', $wallet->user_id)->where('account_type', 'customer_asset')->count(), 'fixture: mirror account exists');

        [$exit, , $json] = $this->compare(['--wallet' => $wallet->id, '--json' => true]);

        $this->assertSame(0, $exit);
        $this->assertSame('passed', $json['outcome']);
        $r = $this->resultFor($json, $wallet);
        $this->assertSame('MATCH', $r['status']);
        $this->assertSame('125.5', $r['operational']);
        $this->assertSame('125.5', $r['ledger']);
        $this->assertSame('0', $r['difference']);
        $this->assertSame('legacy', $r['engine']);
        $this->assertSame(1, $json['compared']);
        $this->assertSame(0, $this->driftCases($wallet));
    }

    public function test_drift_opens_one_case_with_evidence_and_an_outbox_event_and_corrects_nothing(): void
    {
        $this->ledgerOn();
        $c = $this->currency();
        [$user, $wallet] = $this->wallet($c);
        $this->mirroredCredit($wallet, '100.00000000');
        // Injected drift: the operational balance changes without a ledger posting.
        DB::table('wallets')->where('id', $wallet->id)->update(['balance' => '130.00000000']);
        $before = $this->fingerprint();
        $events = DB::table('outbox_events')->where('event_type', 'wallet.ledger_drift_detected')->count();

        [$exit, , $json] = $this->compare(['--wallet' => $wallet->id, '--json' => true]);

        $this->assertSame(1, $exit);
        $this->assertSame('failed', $json['outcome']);
        $r = $this->resultFor($json, $wallet);
        $this->assertSame('DRIFT', $r['status']);
        $this->assertSame('130', $r['operational']);
        $this->assertSame('100', $r['ledger']);
        $this->assertSame('30', $r['difference']);
        $this->assertSame($before, $this->fingerprint(), 'no wallet, posting, journal, account or hold may change');
        $this->assertSame('130.00000000', (string) $wallet->fresh()->balance, 'never auto-corrected');

        $case = ReconciliationCase::where('case_type', 'wallet_ledger_drift')->where('internal_ref', 'wallet:'.$wallet->id)->sole();
        $this->assertSame($case->id, $r['case_id']);
        $this->assertSame('open', $case->status);
        $this->assertContains($case->severity, ['high', 'critical']);
        $this->assertSame('wallet', $case->source_a);
        $this->assertSame('ledger', $case->source_b);
        $this->assertSame(0, bccomp((string) $case->amount_a, '130', 8));
        $this->assertSame(0, bccomp((string) $case->amount_b, '100', 8));
        $this->assertSame(0, bccomp((string) $case->difference_amount, '30', 8));
        $this->assertSame((int) $wallet->id, $case->evidence['wallet_id']);
        $this->assertSame($r['ledger_account_id'], $case->evidence['ledger_account_id']);
        $this->assertSame('fintech:wallet-ledger-compare', $case->evidence['command']);
        $this->assertStringNotContainsString($user->email, json_encode($case->toArray()));

        $this->assertSame($events + 1, DB::table('outbox_events')->where('event_type', 'wallet.ledger_drift_detected')->count());
        $event = DB::table('outbox_events')->where('event_type', 'wallet.ledger_drift_detected')->orderByDesc('id')->first();
        $data = json_decode($event->payload, true)['data'];
        $schema = config('outbox_schemas')['wallet.ledger_drift_detected'];
        $this->assertSame(['case_id', 'wallet_id', 'currency', 'operational', 'ledger', 'difference'], $schema['required_fields']);
        foreach ($schema['required_fields'] as $field) {
            $this->assertArrayHasKey($field, $data);
        }
        $this->assertSame((int) $case->id, $data['case_id']);
        $this->assertTrue(EventSchemaRegistry::isCompatible('wallet.ledger_drift_detected', '1.0'));
    }

    public function test_a_rerun_reports_the_same_case_and_writes_nothing(): void
    {
        $this->ledgerOn();
        $c = $this->currency();
        [, $wallet] = $this->wallet($c);
        $this->mirroredCredit($wallet, '100.00000000');
        DB::table('wallets')->where('id', $wallet->id)->update(['balance' => '90.00000000']);

        [, , $first] = $this->compare(['--wallet' => $wallet->id, '--json' => true]);
        $cases = ReconciliationCase::count();
        $events = DB::table('outbox_events')->count();
        // The drift grows; the open case is not modified and no second case or event is written.
        DB::table('wallets')->where('id', $wallet->id)->update(['balance' => '80.00000000']);
        [$exit, , $second] = $this->compare(['--wallet' => $wallet->id, '--json' => true]);

        $this->assertSame(1, $exit);
        $this->assertSame(1, $first['cases_opened']);
        $this->assertSame(0, $second['cases_opened']);
        $this->assertSame($this->resultFor($first, $wallet)['case_id'], $this->resultFor($second, $wallet)['case_id']);
        $this->assertSame('-20', $this->resultFor($second, $wallet)['difference'], 'the run shows the current figures');
        $this->assertSame($cases, ReconciliationCase::count());
        $this->assertSame($events, DB::table('outbox_events')->count());
        $this->assertSame(1, $this->driftCases($wallet));
        $case = ReconciliationCase::where('internal_ref', 'wallet:'.$wallet->id)->sole();
        $this->assertSame(0, bccomp((string) $case->difference_amount, '-10', 8), 'the case keeps the evidence it was opened with');

        // A resolved case is history: a later drift opens a new one.
        $case->update(['status' => 'resolved']);
        [, , $third] = $this->compare(['--wallet' => $wallet->id, '--json' => true]);
        $this->assertSame(1, $third['cases_opened']);
        $this->assertSame(2, $this->driftCases($wallet));
    }

    public function test_ledger_disabled_makes_every_wallet_not_comparable_and_skips_with_exit_3(): void
    {
        config(['fintech.ledger.enabled' => false]);
        $c = $this->currency();
        [, $wallet] = $this->wallet($c, '50.00000000');
        $cases = ReconciliationCase::count();

        [$exit, $out] = $this->compare(['--wallet' => $wallet->id]);
        $this->assertSame(3, $exit, $out);
        $this->assertStringStartsWith('SKIPPED: ', ltrim($out), 'first line');
        $this->assertStringContainsString('ledger_disabled=1', $out);
        $this->assertStringContainsString('NOT_COMPARABLE', $out);
        $this->assertStringNotContainsString('OUTCOME: PASSED', $out);

        [$exit, , $json] = $this->compare(['--wallet' => $wallet->id, '--json' => true]);
        $this->assertSame(3, $exit);
        $this->assertSame('skipped', $json['outcome']);
        $this->assertNotEmpty($json['skip_reason']);
        $this->assertSame('NOT_COMPARABLE', $this->resultFor($json, $wallet)['status']);
        $this->assertSame('ledger_disabled', $this->resultFor($json, $wallet)['reason']);

        [$exit, $out] = $this->compare(['--wallet' => $wallet->id, '--allow-skip' => true]);
        $this->assertSame(0, $exit, '--allow-skip turns SKIPPED into exit 0');
        $this->assertStringStartsWith('SKIPPED: ', ltrim($out));
        $this->assertStringContainsString('allowed by --allow-skip', $out);

        $this->assertSame($cases, ReconciliationCase::count(), 'no case without a comparison');
    }

    public function test_wallet_without_ledger_account_is_not_comparable_and_never_passes(): void
    {
        $this->ledgerOn();
        $c = $this->currency();
        [, $wallet] = $this->wallet($c, '50.00000000');

        [$exit, , $json] = $this->compare(['--wallet' => $wallet->id, '--json' => true]);

        $this->assertSame(3, $exit);
        $this->assertSame('skipped', $json['outcome']);
        $r = $this->resultFor($json, $wallet);
        $this->assertSame('NOT_COMPARABLE', $r['status']);
        $this->assertSame('no_ledger_account', $r['reason']);
        $this->assertNull($r['ledger']);
        $this->assertSame(0, $this->driftCases($wallet));
    }

    public function test_ambiguous_mapping_is_not_comparable_and_opens_no_case(): void
    {
        $this->ledgerOn();
        $c = $this->currency();
        [$user, $wallet] = $this->wallet($c);
        $this->mirroredCredit($wallet, '10.00000000');
        // A second legacy customer account for the same user and currency (the tool must not guess).
        LedgerAccount::create([
            'code' => 'USER-'.$user->id.'-CCY'.$c->id.'-CUSTOMER-ASSET-DUP', 'name' => 'dup', 'owner_type' => 'user',
            'owner_id' => $user->id, 'currency_id' => $c->id, 'account_type' => 'customer_asset', 'allow_negative' => false, 'active' => true,
        ]);

        [$exit, , $json] = $this->compare(['--wallet' => $wallet->id, '--json' => true]);

        $this->assertSame(3, $exit);
        $r = $this->resultFor($json, $wallet);
        $this->assertSame('NOT_COMPARABLE', $r['status']);
        $this->assertSame('ambiguous_ledger_mapping', $r['reason']);
        $this->assertSame(0, $this->driftCases($wallet));
    }

    public function test_v2_user_liability_account_is_mapped(): void
    {
        $this->ledgerOn();
        if (! DB::table('ledger_account_types')->where('code', 'USER_LIABILITY')->exists()) {
            $this->markTestSkipped('ledger_account_types has no USER_LIABILITY row in this database.');
        }
        $c = $this->currency();
        [$user, $wallet] = $this->wallet($c, '0');
        $account = LedgerAccount::create([
            'code' => 'V2-USER-'.$user->id.'-CCY'.$c->id, 'name' => 'v2 liability', 'owner_type' => 'user', 'owner_id' => $user->id,
            'currency_id' => $c->id, 'account_type' => 'customer_liability', 'allow_negative' => false, 'active' => true,
            'engine' => 'v2', 'account_type_code' => 'USER_LIABILITY', 'account_class' => 'LIABILITY', 'normal_side' => 'C',
        ]);

        [$exit, , $json] = $this->compare(['--wallet' => $wallet->id, '--json' => true]);

        $this->assertSame(0, $exit);
        $r = $this->resultFor($json, $wallet);
        $this->assertSame('MATCH', $r['status']);
        $this->assertSame('v2', $r['engine']);
        $this->assertSame((int) $account->id, $r['ledger_account_id']);
    }

    public function test_mixed_run_exit_codes_and_the_wallet_filter(): void
    {
        $this->ledgerOn();
        $c = $this->currency();
        [, $match] = $this->wallet($c);
        $this->mirroredCredit($match, '10.00000000');
        [, $drift] = $this->wallet($c);
        $this->mirroredCredit($drift, '10.00000000');
        DB::table('wallets')->where('id', $drift->id)->update(['balance' => '11.00000000']);
        [, $none] = $this->wallet($c, '5.00000000');

        [$exit, , $json] = $this->compare(['--json' => true]);
        $this->assertSame(1, $exit, 'any DRIFT fails the whole run');
        $this->assertSame('MATCH', $this->resultFor($json, $match)['status']);
        $this->assertSame('DRIFT', $this->resultFor($json, $drift)['status']);
        $this->assertSame('NOT_COMPARABLE', $this->resultFor($json, $none)['status']);

        [$exit, , $json] = $this->compare(['--wallet' => $match->id, '--json' => true]);
        $this->assertSame(0, $exit, 'one compared wallet that matches passes');
        $this->assertCount(1, $json['results']);

        $this->assertSame(2, Artisan::call('fintech:wallet-ledger-compare', ['--wallet' => 'abc']), 'usage');
        $this->assertSame(2, Artisan::call('fintech:wallet-ledger-compare', ['--wallet' => '0']), 'usage');
        $this->assertSame(2, Artisan::call('fintech:wallet-ledger-compare', ['--wallet' => (string) (Wallet::max('id') + 1000)]), 'unknown wallet');
    }

    public function test_text_and_json_output_carry_no_pii(): void
    {
        $this->ledgerOn();
        $c = $this->currency();
        [$user, $wallet] = $this->wallet($c);
        $this->mirroredCredit($wallet, '10.00000000');
        DB::table('wallets')->where('id', $wallet->id)->update(['balance' => '12.00000000']);

        [, $text] = $this->compare(['--wallet' => $wallet->id]);
        [, $raw] = $this->compare(['--wallet' => $wallet->id, '--json' => true]);

        foreach ([$text, $raw] as $out) {
            $this->assertStringNotContainsString($user->email, $out);
            $this->assertStringNotContainsString($user->name, $out);
            $this->assertStringNotContainsString('"user_id"', $out);
        }
        $this->assertStringContainsString('OUTCOME: FAILED', $text);
        $this->assertStringContainsString('DRIFT', $text);
    }

    public function test_comparator_never_writes_outside_drift_cases_and_is_not_scheduled(): void
    {
        $this->ledgerOn();
        $c = $this->currency();
        [, $wallet] = $this->wallet($c);
        $this->mirroredCredit($wallet, '10.00000000');
        $before = $this->fingerprint();
        $cases = ReconciliationCase::count();

        $results = app(WalletLedgerComparator::class)->compare((int) $wallet->id);

        $this->assertSame('MATCH', $results[0]['status']);
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame($cases, ReconciliationCase::count());
        $this->assertStringNotContainsString('wallet-ledger-compare', (string) file_get_contents(base_path('routes/console.php')), 'scheduling is an owner/ops decision');
        $this->assertFalse((bool) config('fintech.ledger.authoritative'), 'the ledger is not authoritative');
    }
}
