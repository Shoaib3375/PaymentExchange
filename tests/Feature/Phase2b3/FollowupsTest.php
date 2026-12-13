<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b3;

use App\Http\Resources\WalletResource;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\WithdrawalHolds\WithdrawalHoldFixtures;
use Tests\TestCase;

/**
 * Phase 2B-3 Part C (2B-2 review follow-ups).
 *
 *   C2  the D4 legacy-approval pre-check emits fintech.available_balance_guard.refused (same line as
 *       AvailableBalanceGuard::assertCanDebit) and its HTTP behavior is unchanged.
 *   C3  the user and admin wallet INDEX endpoints compute balance views in one batch
 *       (WalletBalanceReader::operationalViews): one balance_holds query per page with holds on, none with
 *       holds off, and the JSON is identical to the per-wallet computation.
 *
 * Flags are set explicitly per test; nothing is enabled by default.
 */
#[Group('phase2b3-followups')]
class FollowupsTest extends TestCase
{
    use WithdrawalHoldFixtures;

    private const GUARD_MESSAGE = 'Insufficient available balance: part of the balance is reserved by pending operations.';

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->defaultAdmin();
    }

    // ── C2 guard log line from the D4 pre-check ──────────────────────────────

    public function test_c2_legacy_approval_precheck_logs_the_guard_refusal_line_and_keeps_the_response(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $this->submitOk($user, $currency, '60.00000000');
        $legacy = $this->legacyWithdrawal($user, $currency, '50.00000000');
        Log::spy();

        $res = $this->approve($legacy);

        $res->assertStatus(422);
        $this->assertSame([
            'message' => self::GUARD_MESSAGE,
            'errors' => ['amount' => [self::GUARD_MESSAGE]],
            'code' => 'INSUFFICIENT_AVAILABLE_BALANCE',
        ], $res->json());
        $this->assertSame('pending', $legacy->fresh()->status);

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context = []) use ($wallet): bool {
            return $message === 'fintech.available_balance_guard.refused'
                && $context['wallet_id'] === (int) $wallet->id
                && $context['context'] === 'withdrawal_approve_precheck'
                && bccomp($context['total'], '100', 8) === 0
                && bccomp($context['reserved'], '60', 8) === 0
                && bccomp($context['available'], '40', 8) === 0
                && bccomp($context['requested'], '50', 8) === 0;
        })->once();
    }

    public function test_c2_bulk_legacy_approval_precheck_logs_once_per_refused_item(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');
        $this->submitOk($user, $currency, '60.00000000');
        $tooBig = $this->legacyWithdrawal($user, $currency, '50.00000000');
        $fits = $this->legacyWithdrawal($user, $currency, '10.00000000');
        Log::spy();

        $res = $this->bulk([$tooBig->id, $fits->id], 'approve');

        $res->assertOk();
        $byId = collect($res->json('results'))->keyBy('id');
        $this->assertSame('INSUFFICIENT_AVAILABLE_BALANCE', $byId[$tooBig->id]['code']);
        $this->assertSame('approved', $byId[$fits->id]['status']);
        Log::shouldHaveReceived('warning')->withArgs(
            fn (string $message, array $context = []) => $message === 'fintech.available_balance_guard.refused'
                && $context['context'] === 'withdrawal_approve_precheck'
        )->once();
    }

    public function test_c2_precheck_logs_nothing_while_holds_are_off(): void
    {
        $this->holdsOff();
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');
        $legacy = $this->legacyWithdrawal($user, $currency, '50.00000000');
        Log::spy();

        $this->approve($legacy)->assertOk();

        Log::shouldNotHaveReceived('warning', fn (string $message) => $message === 'fintech.available_balance_guard.refused');
    }

    // ── C3 batch balance views on the wallet index endpoints ─────────────────

    /** A user with three wallets in three currencies; two of them carry an active withdrawal hold. @return array{0:User,1:array<int,Wallet>} */
    private function userWithThreeWallets(): array
    {
        $this->holdsOn();
        $c1 = $this->makeSellCurrency();
        $c2 = $this->makeSellCurrency();
        $c3 = $this->makeSellCurrency();
        [$user, $w1] = $this->userWithWallet($c1, '100.00000000');
        $w2 = Wallet::create(['user_id' => $user->id, 'currency_id' => $c2->id, 'balance' => '50.00000000', 'status' => 'active']);
        $w3 = Wallet::create(['user_id' => $user->id, 'currency_id' => $c3->id, 'balance' => '7.00000000', 'status' => 'active']);
        $this->submitOk($user, $c1, '60.00000000');
        $this->submitOk($user, $c2, '12.34567891');

        return [$user, [$w1, $w2, $w3]];
    }

    /** Counts SQL statements that read balance_holds while $fn runs. */
    private function holdQueryCount(callable $fn): int
    {
        $n = 0;
        DB::listen(function ($q) use (&$n) {
            if (str_contains($q->sql, 'balance_holds')) {
                $n++;
            }
        });
        $fn();

        return $n;
    }

    /** @return array<string,string> endpoint label => URL */
    private function indexEndpoints(User $user): array
    {
        return [
            'GET wallets' => '/api/v1/wallets',
            'GET admin/wallets' => '/api/v1/admin/wallets?user_id='.$user->id,
            'GET admin/users/{user}/wallets' => "/api/v1/admin/users/{$user->id}/wallets",
        ];
    }

    private function actAsFor(string $label, User $user): void
    {
        $this->actingAs(str_starts_with($label, 'GET admin') ? $this->defaultAdmin() : $user, 'sanctum');
    }

    public function test_c3_index_endpoints_issue_one_hold_query_per_page_with_holds_on(): void
    {
        [$user] = $this->userWithThreeWallets();

        foreach ($this->indexEndpoints($user) as $label => $url) {
            $this->actAsFor($label, $user);
            $count = $this->holdQueryCount(fn () => $this->getJson($url)->assertOk());
            $this->assertSame(1, $count, "{$label}: one batched reserved query for 3 wallets (was one per wallet)");
        }
    }

    public function test_c3_index_endpoints_issue_no_hold_query_with_holds_off(): void
    {
        [$user] = $this->userWithThreeWallets();
        $this->holdsOff();

        foreach ($this->indexEndpoints($user) as $label => $url) {
            $this->actAsFor($label, $user);
            $this->assertSame(0, $this->holdQueryCount(fn () => $this->getJson($url)->assertOk()), $label);
        }
    }

    public function test_c3_index_json_is_identical_to_the_per_wallet_computation(): void
    {
        [$user, $wallets] = $this->userWithThreeWallets();
        $request = Request::create('/');

        // Reference: today's per-wallet resource (no precomputed view).
        $perWallet = collect($user->wallets()->with('currency')->get())
            ->map(fn (Wallet $w) => (new WalletResource($w))->toArray($request))
            ->keyBy('id')->all();

        foreach ($this->indexEndpoints($user) as $label => $url) {
            $this->actAsFor($label, $user);
            $rows = collect($this->getJson($url)->assertOk()->json('data'))->keyBy('id')->all();
            $this->assertCount(3, $rows, $label);
            foreach ($perWallet as $id => $expected) {
                $actual = $rows[$id];
                if ($label !== 'GET wallets') {
                    // the admin index eager-loads user (unchanged); compare the WalletResource keys only
                    $actual = array_intersect_key($actual, $expected);
                }
                $this->assertSame(json_encode($expected), json_encode($actual), "{$label}: wallet #{$id} JSON byte-identical (keys, order, types, values)");
            }
        }

        $this->assertSame('60.00000000', $perWallet[$wallets[0]->id]['reserved_balance']);
        $this->assertSame('37.65432109', $perWallet[$wallets[1]->id]['available_balance']);
        $this->assertSame('0.00000000', $perWallet[$wallets[2]->id]['reserved_balance']);
    }

    public function test_c3_admin_index_keeps_the_paginator_shape(): void
    {
        [$user] = $this->userWithThreeWallets();
        $this->actingAs($this->defaultAdmin(), 'sanctum');

        $json = $this->getJson('/api/v1/admin/wallets?user_id='.$user->id.'&per_page=2')->assertOk()->json();

        $this->assertArrayHasKey('links', $json);
        $this->assertArrayHasKey('meta', $json);
        $this->assertCount(2, $json['data']);
        $this->assertSame(3, $json['meta']['total']);
        foreach ($json['data'] as $row) {
            $this->assertMatchesRegularExpression('/^-?\d+\.\d{8}$/', $row['available_balance']);
        }
    }
}
