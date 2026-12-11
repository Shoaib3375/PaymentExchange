<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b2;

use App\Models\Currency;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Fintech\WalletBalanceReader;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\WithdrawalHolds\WithdrawalHoldFixtures;
use Tests\TestCase;

/**
 * Phase 2B-2 (O5, fix 5): total_balance / reserved_balance / available_balance as decimal strings
 * (scale 8) on every wallet API, existing keys unchanged, and the withdrawal-currencies endpoint
 * under option (ii): available_balance corrected in place (identical while holds are off),
 * legacy_total_balance added (deprecated).
 */
#[Group('phase2b2')]
class WalletBalanceFieldsTest extends TestCase
{
    use WithdrawalHoldFixtures;

    private const DECIMAL = '/^-?\d+\.\d{8}$/';

    private const LEGACY_KEYS = ['id', 'currency', 'currency_id', 'balance', 'frozen_balance', 'pending_balance', 'status'];

    /** @param array<string,mixed> $row */
    private function assertStandardFields(array $row, string $total, string $reserved, string $available, string $where): void
    {
        foreach (['total_balance' => $total, 'reserved_balance' => $reserved, 'available_balance' => $available] as $key => $expected) {
            $this->assertArrayHasKey($key, $row, "{$where}: {$key} missing");
            $this->assertIsString($row[$key], "{$where}: {$key} must be a JSON string");
            $this->assertMatchesRegularExpression(self::DECIMAL, $row[$key], "{$where}: {$key} scale");
            $this->assertSame($expected, $row[$key], "{$where}: {$key}");
        }
    }

    /** @param array<string,mixed> $row */
    private function assertLegacyWalletKeys(array $row, Wallet $wallet, string $where): void
    {
        $this->assertSame(self::LEGACY_KEYS, array_slice(array_keys($row), 0, count(self::LEGACY_KEYS)), "{$where}: existing keys and order");
        $this->assertSame((int) $wallet->id, $row['id']);
        $fresh = $wallet->fresh();
        foreach (['balance', 'frozen_balance', 'pending_balance'] as $key) {
            $this->assertIsString($row[$key], "{$where}: {$key} type unchanged");
            $this->assertSame((string) $fresh->{$key}, $row[$key], "{$where}: {$key} value unchanged");
        }
        $this->assertSame($fresh->status, $row['status']);
    }

    /** Every wallet endpoint, as the given viewer. @return array<string,array<string,mixed>> */
    private function walletRows(User $user, Wallet $wallet, Currency $currency): array
    {
        $rows = [];
        $this->actingAs($user, 'sanctum');
        $rows['GET wallets'] = collect($this->getJson('/api/v1/wallets')->assertOk()->json('data'))->firstWhere('id', $wallet->id);
        $rows['GET wallets/{currency}'] = $this->getJson('/api/v1/wallets/'.$currency->code)->assertOk()->json('wallet');

        $this->actingAs($this->defaultAdmin(), 'sanctum');
        $rows['GET admin/wallets'] = collect($this->getJson('/api/v1/admin/wallets?user_id='.$user->id)->assertOk()->json('data'))->firstWhere('id', $wallet->id);
        $rows['GET admin/wallets/{wallet}'] = $this->getJson("/api/v1/admin/wallets/{$wallet->id}")->assertOk()->json('wallet');
        $rows['GET admin/users/{user}/wallets'] = collect($this->getJson("/api/v1/admin/users/{$user->id}/wallets")->assertOk()->json('data'))->firstWhere('id', $wallet->id);

        return $rows;
    }

    public function test_every_wallet_endpoint_returns_the_three_keys_identical_to_balance_while_holds_are_off(): void
    {
        $this->holdsOff();
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '123.45678901');

        foreach ($this->walletRows($user, $wallet, $currency) as $where => $row) {
            $this->assertNotNull($row, $where);
            $this->assertLegacyWalletKeys($row, $wallet, $where);
            $this->assertStandardFields($row, '123.45678901', '0.00000000', '123.45678901', $where);
            $this->assertSame($row['balance'], $row['available_balance'], "{$where}: numbers identical with holds off");
        }
    }

    public function test_every_wallet_endpoint_reports_available_as_total_minus_reserved_while_holds_are_on(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $this->submitOk($user, $currency, '60.00000000');

        foreach ($this->walletRows($user, $wallet, $currency) as $where => $row) {
            $this->assertLegacyWalletKeys($row, $wallet, $where);
            $this->assertStandardFields($row, '100.00000000', '60.00000000', '40.00000000', $where);
            $this->assertSame('100.00000000', $row['balance'], "{$where}: balance keeps its meaning (total)");
        }
    }

    public function test_admin_write_responses_carry_the_standard_fields(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $this->submitOk($user, $currency, '60.00000000');
        $this->actingAs($this->defaultAdmin(), 'sanctum');

        $this->assertStandardFields($this->postJson("/api/v1/admin/wallets/{$wallet->id}/adjust", ['amount' => '10'])->assertOk()->json('wallet'), '110.00000000', '60.00000000', '50.00000000', 'adjust');
        $this->assertStandardFields($this->postJson("/api/v1/admin/wallets/{$wallet->id}/freeze")->assertOk()->json('data'), '110.00000000', '60.00000000', '50.00000000', 'freeze');
        $this->assertStandardFields($this->postJson("/api/v1/admin/wallets/{$wallet->id}/unfreeze")->assertOk()->json('data'), '110.00000000', '60.00000000', '50.00000000', 'unfreeze');
    }

    public function test_total_is_the_operational_balance_even_when_the_ledger_is_enabled(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        config(['fintech.ledger.enabled' => true]); // no ledger postings exist for this wallet

        $this->actingAs($user, 'sanctum');
        $row = collect($this->getJson('/api/v1/wallets')->assertOk()->json('data'))->firstWhere('id', $wallet->id);

        $this->assertStandardFields($row, '100.00000000', '0.00000000', '100.00000000', 'ledger on');
    }

    public function test_a_newly_created_wallet_reports_zero_strings(): void
    {
        $this->holdsOff();
        $currency = $this->makeSellCurrency();
        $user = User::factory()->create(['status' => 'active', 'kyc_status' => 'approved', 'country' => 'US']);
        $this->actingAs($user, 'sanctum');

        $row = $this->getJson('/api/v1/wallets/'.$currency->code)->assertOk()->json('wallet');

        $this->assertStandardFields($row, '0.00000000', '0.00000000', '0.00000000', 'new wallet');
    }

    // ── withdrawal-currencies (fix 5, option ii) ─────────────────────────────

    /** @return array<string,mixed> */
    private function currencyRow(User $user, Currency $currency): array
    {
        $this->actingAs($user, 'sanctum');
        $row = collect($this->getJson('/api/v1/withdrawal/currencies')->assertOk()->json('currencies'))->firstWhere('id', $currency->id);
        $this->assertNotNull($row);

        return $row;
    }

    public function test_withdrawal_currencies_available_balance_is_byte_identical_to_the_old_value_while_holds_are_off(): void
    {
        $this->holdsOff();
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '75.12345678');

        $row = $this->currencyRow($user, $currency);

        $old = (string) $wallet->fresh()->balance; // what the endpoint returned before Phase 2B-2
        $this->assertSame($old, $row['available_balance']);
        $this->assertSame($old, $row['legacy_total_balance']);
        $this->assertStandardFields($row, '75.12345678', '0.00000000', '75.12345678', 'currencies, holds off');
        $this->assertFalse($row['wallet_frozen']);
        $this->assertTrue($row['has_wallet']);
        foreach (['id', 'code', 'name', 'symbol', 'type', 'min_sell', 'max_sell', 'sell_fixed_charge', 'sell_percent_charge', 'available_balance', 'wallet_frozen', 'has_wallet', 'image_path', 'instruction'] as $key) {
            $this->assertArrayHasKey($key, $row, "existing key {$key} kept");
        }
    }

    public function test_withdrawal_currencies_available_balance_means_total_minus_reserved_while_holds_are_on(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '100.00000000');
        $this->submitOk($user, $currency, '60.00000000');

        $row = $this->currencyRow($user, $currency);

        $this->assertStandardFields($row, '100.00000000', '60.00000000', '40.00000000', 'currencies, holds on');
        $this->assertSame('100.00000000', $row['legacy_total_balance'], 'deprecated key keeps the old meaning (total)');
    }

    public function test_withdrawal_currencies_without_a_wallet_report_zero_everywhere(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        $user = User::factory()->create(['status' => 'active', 'kyc_status' => 'approved', 'country' => 'US']);

        $row = $this->currencyRow($user, $currency);

        $this->assertStandardFields($row, '0.00000000', '0.00000000', '0.00000000', 'no wallet');
        $this->assertSame('0.00000000', $row['legacy_total_balance']);
        $this->assertFalse($row['has_wallet']);
    }

    public function test_withdrawal_currencies_issues_no_hold_query_while_holds_are_off_and_one_while_on(): void
    {
        $currency = $this->makeSellCurrency();
        $second = $this->makeSellCurrency();
        [$user] = $this->userWithWallet($currency, '10.00000000');
        Wallet::create(['user_id' => $user->id, 'currency_id' => $second->id, 'balance' => '5.00000000', 'status' => 'active']);

        $count = function () use ($user): int {
            $n = 0;
            DB::listen(function ($q) use (&$n) {
                if (str_contains($q->sql, 'balance_holds')) {
                    $n++;
                }
            });
            $this->actingAs($user, 'sanctum');
            $this->getJson('/api/v1/withdrawal/currencies')->assertOk();

            return $n;
        };

        $this->holdsOff();
        $this->assertSame(0, $count());
        $this->holdsOn();
        $this->assertSame(1, $count(), 'one grouped query for all wallets (no N+1)');
    }

    public function test_reader_view_and_batch_view_agree(): void
    {
        $this->holdsOn();
        $currency = $this->makeSellCurrency();
        [$user, $wallet] = $this->userWithWallet($currency, '100.00000000');
        $this->submitOk($user, $currency, '33.33333333');
        $reader = app(WalletBalanceReader::class);

        $single = $reader->operationalView((int) $wallet->id, (int) $currency->id);
        $batch = $reader->operationalViews([$wallet->fresh()])[(int) $wallet->id];

        $this->assertSame(['total_balance' => '100.00000000', 'reserved_balance' => '33.33333333', 'available_balance' => '66.66666667'], $single);
        $this->assertSame($single, $batch);
    }
}
