<?php

declare(strict_types=1);

namespace Tests\Feature\WithdrawalHolds;

use App\Models\WithdrawRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Characterization: with fintech.wallet.withdrawal_holds.enabled=false (the default) the withdrawal
 * flow behaves exactly as at the Phase 2 base commit: same responses, same rows, no holds, and not a
 * single wallet_holds query on submit/approve/reject/bulk.
 */
#[Group('withdrawal-holds')]
class FlagOffCharacterizationTest extends TestCase
{
    use WithdrawalHoldFixtures;

    public function test_config_defaults_are_off(): void
    {
        $this->assertFalse(config('fintech.wallet.holds_enabled'));
        $this->assertFalse(config('fintech.wallet.withdrawal_holds.enabled'));
        $this->assertNull(config('fintech.wallet.withdrawal_holds.ttl_minutes'));
        $this->assertFalse((bool) config('fintech.governance.enforce'));
    }

    /** @return list<string> */
    private function captureHoldQueries(callable $fn): array
    {
        $hits = [];
        DB::listen(function ($q) use (&$hits) {
            if (str_contains($q->sql, 'balance_holds')) {
                $hits[] = $q->sql;
            }
        });
        $fn();

        return $hits;
    }

    public function test_submit_flag_off_response_rows_and_no_hold_queries(): void
    {
        $this->holdsOff();
        $currency = $this->makeSellCurrency(['sell_fixed_charge' => '2.00000000']);
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');

        $hits = $this->captureHoldQueries(function () use ($user, $currency, &$res) {
            $res = $this->submitWithdrawal($user, $currency, '60.00000000');
        });

        $res->assertStatus(201);
        $this->assertSame([], $hits, 'flag off must not touch balance_holds');
        $this->assertSame(['success', 'message', 'withdraw_request'], array_keys($res->json()));
        $this->assertSame(
            ['reference', 'currency', 'amount', 'fee_amount', 'net_amount', 'status', 'created_at'],
            array_keys($res->json('withdraw_request'))
        );
        $this->assertArrayNotHasKey('hold_reserved', $res->json());
        $w = WithdrawRequest::where('reference', $res->json('withdraw_request.reference'))->firstOrFail();
        $this->assertNull($w->funds_reserved_at);
        $this->assertSame('pending', $w->status);
        $this->assertSame(0, \App\Services\Fintech\HoldStore::wallet()->count());
        // Old check: balance (not available) is the limit, and nothing is reserved.
        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '100', 8));
        $this->submitWithdrawal($user, $currency, '60.00000000')->assertStatus(201); // 2 x 60 > 100 still allowed (legacy)
        $this->submitWithdrawal($user, $currency, '101.00000000')->assertStatus(422)->assertJsonValidationErrors('amount');
    }

    public function test_holds_master_flag_on_but_withdrawal_flag_off_is_legacy(): void
    {
        $this->holdsOn(false);
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');

        $w = $this->submitOk($user, $currency, '60.00000000');

        $this->assertNull($w->funds_reserved_at);
        $this->assertNull($this->holdOf($w));
        $this->assertSame(0, \App\Services\Fintech\HoldStore::wallet()->count());
    }

    public function test_approve_reject_and_bulk_flag_off_behave_as_before_with_no_hold_queries(): void
    {
        $this->holdsOff();
        $currency = $this->makeSellCurrency();
        [$u1, $w1] = $this->userWithWallet($currency, '1000.00000000');
        [$u2, $w2] = $this->userWithWallet($currency, '1000.00000000');
        [$u3, $w3] = $this->userWithWallet($currency, '1000.00000000');
        $a = $this->legacyWithdrawal($u1, $currency, '100.00000000');
        $r = $this->legacyWithdrawal($u2, $currency, '100.00000000');
        $b = $this->legacyWithdrawal($u3, $currency, '100.00000000');
        $admin = $this->makeAdmin();

        $hits = $this->captureHoldQueries(function () use ($a, $r, $b, $admin, &$resA, &$resR, &$again, &$bulk) {
            $resA = $this->approve($a, $admin);
            $again = $this->approve($a, $admin);
            $resR = $this->reject($r, $admin);
            $bulk = $this->bulk([$b->id], 'approve', $admin);
        });

        $this->assertSame([], $hits, 'flag off must not touch balance_holds');
        $resA->assertOk()->assertJsonPath('message', 'Withdrawal approved successfully. Funds have been debited from user wallet.');
        $again->assertOk()->assertJsonPath('already_approved', true);
        $resR->assertOk()->assertJsonPath('message', 'Withdrawal rejected successfully');
        $bulk->assertOk();
        $this->assertSame(['requested' => 1, 'approved' => 1, 'already_approved' => 0, 'rejected' => 0, 'failed' => 0, 'skipped' => 0], $bulk->json('counts'));
        $this->assertSame(0, bccomp((string) $w1->fresh()->balance, '900', 8));
        $this->assertSame(0, bccomp((string) $w2->fresh()->balance, '1000', 8));
        $this->assertSame(0, bccomp((string) $w3->fresh()->balance, '900', 8));
        $this->assertSame(0, \App\Services\Fintech\HoldStore::wallet()->count());
    }

    public function test_flag_off_reject_of_approved_withdrawal_still_refunds(): void
    {
        $this->holdsOff();
        $currency = $this->makeSellCurrency();
        [$u, $w] = $this->userWithWallet($currency, '500.00000000');
        $wd = $this->legacyWithdrawal($u, $currency, '200.00000000');

        $this->approve($wd)->assertOk();
        $this->assertSame(0, bccomp((string) $w->fresh()->balance, '300', 8));
        $this->reject($wd)->assertOk();
        $this->assertSame(0, bccomp((string) $w->fresh()->balance, '500', 8));
        $this->assertSame(0, \App\Services\Fintech\HoldStore::wallet()->count());
    }

    public function test_wallet_resource_json_is_identical_when_holds_are_off(): void
    {
        $this->holdsOff();
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');
        $this->actingAs($user, 'sanctum');

        $res = $this->getJson('/api/v1/wallets');
        $res->assertOk();
        $row = $res->json('data.0');
        // Phase 2B-2 (O5, intended additive change): the pre-existing keys keep their order, values
        // and types; the three standardized balance keys are appended, equal to balance / 0 while holds are off.
        $this->assertSame(
            ['id', 'currency', 'currency_id', 'balance', 'frozen_balance', 'pending_balance', 'status', 'total_balance', 'reserved_balance', 'available_balance'],
            array_keys($row),
        );
        $this->assertSame('100.00000000', $row['balance']);
        $this->assertSame('100.00000000', $row['total_balance']);
        $this->assertSame('0.00000000', $row['reserved_balance']);
        $this->assertSame('100.00000000', $row['available_balance']);
    }

    public function test_marker_column_exists_and_is_null_for_every_legacy_row(): void
    {
        $this->assertTrue(Schema::hasColumn('withdraw_requests', 'funds_reserved_at'));
        $currency = $this->makeSellCurrency();
        [$u] = $this->userWithWallet($currency, '10.00000000');
        $w = $this->legacyWithdrawal($u, $currency, '5.00000000');
        $this->assertNull($w->fresh()->funds_reserved_at);
    }
}
