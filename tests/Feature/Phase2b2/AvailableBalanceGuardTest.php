<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b2;

use App\Exceptions\Fintech\InsufficientAvailableBalanceException;
use App\Models\Currency;
use App\Models\ExchangeRequest;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WithdrawRequest;
use App\Services\Fintech\AvailableBalanceGuard;
use App\Services\Fintech\HoldService;
use App\Services\Fintech\RepairWithdrawalHold;
use App\Services\WalletLedgerService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\WithdrawalHolds\WithdrawalHoldFixtures;
use Tests\TestCase;

/**
 * Phase 2B-2 (O2): every inventoried debit path respects available = total - reserved while
 * fintech.wallet.holds_enabled is true, and is unchanged while it is false.
 *
 *   D1 admin adjust (negative)       D2 registered-user exchange sell create
 *   D3 registered-user buy complete  D4 legacy (non-hold) withdrawal approve, single and bulk
 *   D5 hold-backed approve (exempt)  D6 O4 repair branch A (exempt)
 *
 * Numbers: wallet 100.00 with a 60.00 hold-backed withdrawal -> reserved 60.00, available 40.00.
 * Flags are set explicitly per test; nothing is enabled by default.
 */
#[Group('phase2b2')]
class AvailableBalanceGuardTest extends TestCase
{
    use WithdrawalHoldFixtures;

    private const GUARD_MESSAGE = 'Insufficient available balance: part of the balance is reserved by pending operations.';

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Storage::fake('local');
        $this->defaultAdmin();
    }

    /** Wallet 100.00 with an active 60.00 withdrawal hold (holds on). @return array{0:User,1:Wallet,2:Currency,3:WithdrawRequest} */
    private function reservedWallet(string $balance = '100.00000000', string $held = '60.00000000'): array
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, $balance);
        $w = $this->submitOk($user, $currency, $held);

        return [$user, $wallet, $currency, $w];
    }

    private function adjust(Wallet $wallet, string $amount): TestResponse
    {
        $this->actingAs($this->defaultAdmin(), 'sanctum');

        return $this->postJson("/api/v1/admin/wallets/{$wallet->id}/adjust", ['amount' => $amount, 'note' => 'phase2b2']);
    }

    private function sell(User $user, Currency $from, Currency $to, string $amount): TestResponse
    {
        $this->actingAs($user, 'sanctum');

        return $this->post('/api/v1/exchange-requests', [
            'type' => 'sell', 'from_currency_id' => $from->id, 'to_currency_id' => $to->id, 'amount' => $amount,
            'proof' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json']);
    }

    private function approvedBuy(User $user, Currency $from, Currency $to, string $amount): ExchangeRequest
    {
        return ExchangeRequest::create([
            'reference' => 'EX-P2B2-'.Str::upper(Str::random(8)), 'user_id' => $user->id, 'type' => 'buy',
            'from_currency_id' => $from->id, 'to_currency_id' => $to->id, 'amount' => $amount,
            'rate' => '1.00000000', 'fee' => '0.00000000', 'receive_amount' => $amount, 'status' => 'approved',
        ]);
    }

    private function complete(ExchangeRequest $req): TestResponse
    {
        $this->actingAs($this->defaultAdmin(), 'sanctum');

        return $this->postJson("/api/v1/admin/exchange-requests/{$req->id}/complete");
    }

    private function balanceOf(Wallet $wallet): string
    {
        return (string) DB::table('wallets')->where('id', $wallet->id)->value('balance');
    }

    private function txCount(Wallet $wallet): int
    {
        return DB::table('wallet_transactions')->where('wallet_id', $wallet->id)->count();
    }

    /** @return array<string,int> */
    private function writes(): array
    {
        return [
            'wallet_transactions' => DB::table('wallet_transactions')->count(),
            'journal_entries' => DB::table('journal_entries')->count(),
            'activity_log' => DB::table('activity_log')->count(),
            'exchange_requests' => DB::table('exchange_requests')->count(),
            'withdraw_requests' => DB::table('withdraw_requests')->count(),
            'balance_holds' => DB::table('balance_holds')->count(),
            'outbox_events' => DB::table('outbox_events')->count(),
        ];
    }

    /** Runs $fn and returns the SQL statements that touched balance_holds. */
    private function holdQueries(callable $fn): array
    {
        $seen = [];
        DB::listen(function ($q) use (&$seen) {
            if (str_contains($q->sql, 'balance_holds')) {
                $seen[] = $q->sql;
            }
        });
        $fn();

        return $seen;
    }

    // ── D1 admin adjust ──────────────────────────────────────────────────────

    public function test_d1_negative_adjust_that_spends_reserved_funds_is_refused_with_a_stable_code(): void
    {
        [, $wallet] = $this->reservedWallet();
        $before = $this->writes();

        $res = $this->adjust($wallet, '-50');

        $res->assertStatus(422);
        $this->assertSame(['message' => self::GUARD_MESSAGE, 'code' => 'INSUFFICIENT_AVAILABLE_BALANCE'], $res->json());
        $this->assertSame($before, $this->writes(), 'no wallet transaction, journal, activity log or hold change');
        $this->assertSame('100.00000000', $this->balanceOf($wallet));
        $this->assertBalances($wallet, '100', '60', '40', 'refused adjust');
    }

    public function test_d1_negative_adjust_within_available_succeeds_and_leaves_available_at_zero(): void
    {
        [, $wallet] = $this->reservedWallet();

        $this->adjust($wallet, '-40')->assertOk()
            ->assertJsonPath('wallet.balance', '60.00000000')
            ->assertJsonPath('wallet.reserved_balance', '60.00000000')
            ->assertJsonPath('wallet.available_balance', '0.00000000');
        $this->assertBalances($wallet, '60', '60', '0', 'adjust within available');
    }

    public function test_d1_existing_errors_keep_their_precedence_and_messages_with_holds_on(): void
    {
        [, $wallet] = $this->reservedWallet();

        // Total would go negative: the existing message wins over the guard.
        $this->adjust($wallet, '-150')->assertStatus(422)->assertExactJson(['message' => 'Insufficient wallet balance.']);

        $wallet->update(['status' => 'frozen']);
        $this->adjust($wallet, '-50')->assertStatus(422)->assertExactJson(['message' => 'Wallet is frozen.']);

        // Credits are never guarded.
        $wallet->update(['status' => 'active']);
        $this->adjust($wallet, '25')->assertOk()->assertJsonPath('wallet.available_balance', '65.00000000');
    }

    public function test_d1_holds_off_characterization_is_unchanged_and_reads_no_holds(): void
    {
        $this->holdsOff();
        $currency = $this->makeSellCurrency();
        [, $wallet] = $this->userWithWallet($currency, '100.00000000');

        $queries = $this->holdQueries(function () use ($wallet) {
            $this->adjust($wallet, '-90')->assertOk()->assertJsonPath('wallet.balance', '10.00000000')
                ->assertJsonPath('transaction.amount', '-90.00000000');
            $this->adjust($wallet, '-20')->assertStatus(422)->assertExactJson(['message' => 'Insufficient wallet balance.']);
        });

        $this->assertSame([], $queries, 'holds off: the guard issues no balance_holds query');
        $this->assertSame('10.00000000', $this->balanceOf($wallet));
        $this->assertSame(1, $this->txCount($wallet));
    }

    public function test_d1_holds_off_ignores_leftover_active_holds_exactly_as_today(): void
    {
        [, $wallet] = $this->reservedWallet();
        $this->holdsOff();

        // Today's behavior with holds off: only the total is checked.
        $this->adjust($wallet, '-90')->assertOk()->assertJsonPath('wallet.balance', '10.00000000');
    }

    // ── D2 registered-user exchange sell (create) ────────────────────────────

    public function test_d2_sell_that_spends_reserved_funds_is_refused_in_the_existing_shape_and_leaves_no_request(): void
    {
        [$user, $wallet, $currency] = $this->reservedWallet();
        $to = $this->makeSellCurrency();
        $before = $this->writes();

        $res = $this->sell($user, $currency, $to, '50');

        $res->assertStatus(422);
        $this->assertSame(['message' => self::GUARD_MESSAGE], $res->json(), 'existing {message} shape, no new key');
        $this->assertSame($before, $this->writes(), 'transaction rolled back: no exchange request, no wallet transaction');
        $this->assertSame('100.00000000', $this->balanceOf($wallet));
    }

    public function test_d2_refusal_ends_in_the_same_state_as_todays_insufficient_funds_path(): void
    {
        [$user, $wallet, $currency] = $this->reservedWallet();
        $to = $this->makeSellCurrency();

        $before = $this->writes();
        $today = $this->sell($user, $currency, $to, '150'); // total insufficient (existing path)
        $afterToday = $this->writes();
        $guard = $this->sell($user, $currency, $to, '50');  // available insufficient (new guard)
        $afterGuard = $this->writes();

        $this->assertSame(422, $today->status());
        $this->assertSame(422, $guard->status());
        $this->assertSame(array_keys($today->json()), array_keys($guard->json()));
        $this->assertSame($before, $afterToday);
        $this->assertSame($afterToday, $afterGuard);
        $this->assertSame('100.00000000', $this->balanceOf($wallet));
    }

    public function test_d2_sell_within_available_succeeds(): void
    {
        [$user, $wallet, $currency] = $this->reservedWallet();
        $to = $this->makeSellCurrency();

        $this->sell($user, $currency, $to, '40')->assertCreated();
        $this->assertBalances($wallet, '60', '60', '0', 'sell within available');
        $this->assertSame(1, ExchangeRequest::where('user_id', $user->id)->count());
    }

    public function test_d2_holds_off_characterization_is_unchanged_and_reads_no_holds(): void
    {
        $this->holdsOff();
        $currency = $this->makeSellCurrency();
        $to = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');

        $queries = $this->holdQueries(function () use ($user, $currency, $to) {
            $this->sell($user, $currency, $to, '90')->assertCreated();
            $this->sell($user, $currency, $to, '20')->assertStatus(422)->assertExactJson(['message' => 'Insufficient wallet balance.']);
        });

        $this->assertSame([], $queries);
        $this->assertSame('10.00000000', $this->balanceOf($wallet));
        $this->assertSame(1, ExchangeRequest::where('user_id', $user->id)->count());
    }

    // ── D3 registered-user buy completion ────────────────────────────────────

    public function test_d3_buy_completion_that_spends_reserved_funds_is_refused_and_the_request_stays_approved(): void
    {
        [$user, $wallet, $currency] = $this->reservedWallet();
        $to = $this->makeSellCurrency();
        $req = $this->approvedBuy($user, $currency, $to, '50.00000000');
        $before = $this->writes();

        $res = $this->complete($req);

        $res->assertStatus(422);
        $this->assertSame(['message' => self::GUARD_MESSAGE], $res->json());
        $this->assertSame('approved', $req->fresh()->status, 'same end state as today\'s insufficient path');
        $this->assertNull($req->fresh()->completed_at);
        $this->assertSame(0, Wallet::where('user_id', $user->id)->where('currency_id', $to->id)->where('balance', '>', 0)->count(), 'the to-wallet credit rolled back');
        $this->assertSame($before['wallet_transactions'], $this->writes()['wallet_transactions']);
        $this->assertSame($before['journal_entries'], $this->writes()['journal_entries']);
        $this->assertSame('100.00000000', $this->balanceOf($wallet));
    }

    public function test_d3_refusal_matches_todays_insufficient_funds_end_state(): void
    {
        [$user, , $currency] = $this->reservedWallet();
        $to = $this->makeSellCurrency();
        $today = $this->approvedBuy($user, $currency, $to, '150.00000000');
        $guard = $this->approvedBuy($user, $currency, $to, '50.00000000');

        $r1 = $this->complete($today);
        $r2 = $this->complete($guard);

        $this->assertSame([422, 422], [$r1->status(), $r2->status()]);
        $this->assertSame('Insufficient wallet balance.', $r1->json('message'));
        $this->assertSame(array_keys($r1->json()), array_keys($r2->json()));
        $this->assertSame(['approved', 'approved'], [$today->fresh()->status, $guard->fresh()->status]);
    }

    public function test_d3_buy_completion_within_available_succeeds(): void
    {
        [$user, $wallet, $currency] = $this->reservedWallet();
        $to = $this->makeSellCurrency();
        $req = $this->approvedBuy($user, $currency, $to, '40.00000000');

        $this->complete($req)->assertOk();
        $this->assertSame('completed', $req->fresh()->status);
        $this->assertBalances($wallet, '60', '60', '0', 'buy completion within available');
    }

    public function test_d3_holds_off_characterization_is_unchanged_and_reads_no_holds(): void
    {
        $this->holdsOff();
        $currency = $this->makeSellCurrency();
        $to = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $req = $this->approvedBuy($user, $currency, $to, '90.00000000');

        $queries = $this->holdQueries(fn () => $this->complete($req)->assertOk());

        $this->assertSame([], $queries);
        $this->assertSame('completed', $req->fresh()->status);
        $this->assertSame('10.00000000', $this->balanceOf($wallet));
    }

    // ── D4 legacy withdrawal approval ────────────────────────────────────────

    public function test_d4_legacy_approval_that_spends_reserved_funds_is_refused_with_code_and_writes_nothing(): void
    {
        [$user, $wallet, $currency] = $this->reservedWallet();
        $legacy = $this->legacyWithdrawal($user, $currency, '50.00000000');
        $before = $this->writes();

        $res = $this->approve($legacy);

        $res->assertStatus(422);
        $this->assertSame([
            'message' => self::GUARD_MESSAGE,
            'errors' => ['amount' => [self::GUARD_MESSAGE]],
            'code' => 'INSUFFICIENT_AVAILABLE_BALANCE',
        ], $res->json());
        $this->assertSame('pending', $legacy->fresh()->status);
        $this->assertSame($before, $this->writes());
        $this->assertBalances($wallet, '100', '60', '40', 'legacy approve refused');
    }

    public function test_d4_bulk_legacy_approval_reports_the_code_per_item_and_isolates_the_failure(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        // Lower id first: bulk processes ascending ids, so the legacy item meets reserved = 60.
        $tooBig = $this->legacyWithdrawal($user, $currency, '50.00000000');
        $held = $this->submitOk($user, $currency, '60.00000000');

        $res = $this->bulk([$held->id, $tooBig->id], 'approve');

        $res->assertOk()->assertJsonPath('partial_failure', true);
        $byId = collect($res->json('results'))->keyBy('id');
        $this->assertSame('failed', $byId[$tooBig->id]['status']);
        $this->assertSame('INSUFFICIENT_AVAILABLE_BALANCE', $byId[$tooBig->id]['code']);
        $this->assertSame(self::GUARD_MESSAGE, $byId[$tooBig->id]['message']);
        $this->assertSame('approved', $byId[$held->id]['status'], 'the hold-backed item is exempt and unaffected');
        $this->assertBalances($wallet, '40', '0', '40', 'bulk');
        $this->assertSame('pending', $tooBig->fresh()->status);
        $this->assertSame(1, $this->debits($wallet));
    }

    public function test_d4_legacy_approval_within_available_succeeds(): void
    {
        [$user, $wallet, $currency] = $this->reservedWallet();
        $legacy = $this->legacyWithdrawal($user, $currency, '40.00000000');

        $this->approve($legacy)->assertOk();
        $this->assertSame('approved', $legacy->fresh()->status);
        $this->assertBalances($wallet, '60', '60', '0', 'legacy approve within available');
    }

    public function test_d4_holds_off_characterization_is_unchanged_and_reads_no_holds(): void
    {
        $this->holdsOff();
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $ok = $this->legacyWithdrawal($user, $currency, '90.00000000');
        $tooBig = $this->legacyWithdrawal($user, $currency, '20.00000000');

        $queries = $this->holdQueries(function () use ($ok, $tooBig) {
            $this->approve($ok)->assertOk();
            $this->approve($tooBig)->assertStatus(422)
                ->assertJsonPath('errors.amount.0', 'User has insufficient balance for this withdrawal')
                ->assertJsonMissingPath('code');
        });

        $this->assertSame([], $queries);
        $this->assertSame('10.00000000', $this->balanceOf($wallet));
    }

    // ── D5 / D6 exempt paths ─────────────────────────────────────────────────

    public function test_d5_hold_backed_approval_consumes_its_own_hold_even_when_available_is_zero(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $w1 = $this->submitOk($user, $currency, '50.00000000');
        $w2 = $this->submitOk($user, $currency, '50.00000000');
        $this->assertBalances($wallet, '100', '100', '0', 'fully reserved');

        $this->approve($w1)->assertOk();
        $this->assertBalances($wallet, '50', '50', '0', 'w1 settled');
        $this->approve($w2)->assertOk();
        $this->assertBalances($wallet, '0', '0', '0', 'w2 settled');
        $this->assertSame('SETTLED', $this->holdOf($w1)->state);
        $this->assertSame('SETTLED', $this->holdOf($w2)->state);
        $this->assertSame(2, $this->debits($wallet));
    }

    public function test_d6_repair_branch_a_is_exempt_and_settles_while_another_hold_reserves_the_rest(): void
    {
        $this->holdsOn();
        config(['fintech.audit.enabled' => true, 'fintech.wallet.withdrawal_holds.repair_enabled' => true]);
        Permission::firstOrCreate(['name' => 'repair-wallet-hold', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $maker = $this->makeAdmin();
        $checker = $this->makeAdmin();
        $maker->givePermissionTo('repair-wallet-hold');
        $checker->givePermissionTo('repair-wallet-hold');

        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '200.00000000');
        $w1 = $this->submitOk($user, $currency, '100.00000000');
        $this->submitOk($user, $currency, '100.00000000');
        DB::table('withdraw_requests')->where('id', $w1->id)->update(['status' => 'approved']);
        $this->assertBalances($wallet, '200', '200', '0', 'before repair');

        $svc = app(RepairWithdrawalHold::class);
        $req = $svc->submit($maker->id, $w1->id, $w1->reference, 'Approved withdrawal still holds funds');
        $done = $svc->approveAndExecute((string) $req->id, $checker->id, 'Verified no debit exists');

        $this->assertSame('SETTLED_WITH_DEBIT', $done['result']['outcome']);
        $this->assertBalances($wallet, '100', '100', '0', 'after repair A');
        $this->assertSame(1, $this->debits($wallet));
    }

    // ── debitConsumingHold verification ──────────────────────────────────────

    public function test_debit_consuming_hold_refuses_a_missing_foreign_terminal_or_mismatched_hold(): void
    {
        [, $wallet, , $w] = $this->reservedWallet();
        $hold = $this->holdOf($w);
        [, $otherWallet, , $otherW] = $this->reservedWallet();
        $foreign = $this->holdOf($otherW);
        $svc = app(WalletLedgerService::class);
        $before = $this->writes();

        $cases = [
            'missing' => fn () => $svc->debitConsumingHold($wallet, '60', 999999999, 'withdrawal'),
            'foreign wallet' => fn () => $svc->debitConsumingHold($wallet, '60', (int) $foreign->id, 'withdrawal'),
            'amount mismatch' => fn () => $svc->debitConsumingHold($wallet, '59', (int) $hold->id, 'withdrawal'),
        ];
        foreach ($cases as $name => $fn) {
            try {
                $fn();
                $this->fail("{$name}: expected a refusal");
            } catch (LogicException $e) {
                $this->assertStringContainsString('does not consume active wallet hold', $e->getMessage(), $name);
            }
        }

        app(HoldService::class)->release((int) $hold->id, 'phase2b2 terminal', 0, (string) Str::uuid());
        $released = $this->writes();
        try {
            $svc->debitConsumingHold($wallet, '60', (int) $hold->id, 'withdrawal');
            $this->fail('terminal hold: expected a refusal');
        } catch (LogicException) {
        }

        $this->assertSame('100.00000000', $this->balanceOf($wallet));
        $this->assertSame($before['wallet_transactions'], $released['wallet_transactions']);
        $this->assertSame($released, $this->writes());
        $this->assertSame('100.00000000', $this->balanceOf($otherWallet));
    }

    public function test_guard_exception_is_an_invalid_argument_with_decimal_figures_and_no_user_data(): void
    {
        [, $wallet] = $this->reservedWallet();

        try {
            app(WalletLedgerService::class)->debit($wallet, '41', 'exchange_debit');
            $this->fail('expected a refusal');
        } catch (InsufficientAvailableBalanceException $e) {
            $this->assertInstanceOf(\InvalidArgumentException::class, $e);
            $this->assertSame('INSUFFICIENT_AVAILABLE_BALANCE', $e::CODE);
            $this->assertSame(0, bccomp($e->total, '100', 18));
            $this->assertSame(0, bccomp($e->reserved, '60', 18));
            $this->assertSame(0, bccomp($e->available, '40', 18));
            $this->assertSame(0, bccomp($e->requested, '41', 18));
            $this->assertSame(self::GUARD_MESSAGE, $e->getMessage());
        }

        // Exactly the available amount passes (boundary).
        app(WalletLedgerService::class)->debit($wallet, '40', 'exchange_debit');
        $this->assertBalances($wallet, '60', '60', '0', 'boundary');
    }

    public function test_guard_shortfall_is_null_while_holds_are_off(): void
    {
        [, $wallet] = $this->reservedWallet();
        $guard = app(AvailableBalanceGuard::class);
        $locked = Wallet::findOrFail($wallet->id);

        $this->assertNotNull($guard->shortfall($locked, '41'));
        $this->assertNull($guard->shortfall($locked, '40'));
        $this->holdsOff();
        $this->assertNull($guard->shortfall($locked, '41'));
    }
}
