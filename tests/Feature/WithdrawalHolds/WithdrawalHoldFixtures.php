<?php

declare(strict_types=1);

namespace Tests\Feature\WithdrawalHolds;

use App\Models\Currency;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletHold;
use App\Models\WithdrawRequest;
use App\Services\Fintech\WalletBalanceReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Shared fixtures for the Phase 2 withdrawal-hold tests. Money is always a decimal string.
 * Flags are only ever enabled explicitly inside a test (never by config defaults or .env).
 */
trait WithdrawalHoldFixtures
{
    private int $whSeq = 0;

    protected function holdsOn(bool $withdrawalFlag = true): void
    {
        config([
            'fintech.wallet.holds_enabled' => true,
            'fintech.wallet.withdrawal_holds.enabled' => $withdrawalFlag,
            'fintech.ledger.enabled' => false,
        ]);
    }

    protected function holdsOff(): void
    {
        config(['fintech.wallet.holds_enabled' => false, 'fintech.wallet.withdrawal_holds.enabled' => false]);
    }

    protected function makeSellCurrency(array $overrides = []): Currency
    {
        return Currency::factory()->create(array_merge([
            'code' => 'H'.strtoupper(Str::random(5)),
            'type' => 'stablecoin',
            'status' => 'active',
            'available_for_sell' => true,
            'min_sell' => '1.00000000',
            'max_sell' => '100000.00000000',
            'sell_fixed_charge' => '0.00000000',
            'sell_percent_charge' => 0.0,
        ], $overrides));
    }

    /** @return array{0:User,1:Wallet} */
    protected function userWithWallet(Currency $currency, string $balance): array
    {
        $user = User::factory()->create(['status' => 'active', 'kyc_status' => 'approved', 'country' => 'US']);
        $wallet = Wallet::create([
            'user_id' => $user->id, 'currency_id' => $currency->id, 'balance' => $balance, 'status' => 'active',
        ]);

        return [$user, $wallet];
    }

    protected function submitWithdrawal(User $user, Currency $currency, string $amount): TestResponse
    {
        $this->actingAs($user, 'sanctum');

        return $this->postJson('/api/v1/withdrawal/withdraw', [
            'currency_id' => $currency->id,
            'amount' => $amount,
            'withdrawal_address' => 'TAddr'.str_pad((string) ++$this->whSeq, 8, '0', STR_PAD_LEFT).Str::random(6),
        ]);
    }

    /** Submit and return the persisted withdrawal; asserts the 201. */
    protected function submitOk(User $user, Currency $currency, string $amount): WithdrawRequest
    {
        $res = $this->submitWithdrawal($user, $currency, $amount);
        $res->assertStatus(201);

        return WithdrawRequest::where('reference', $res->json('withdraw_request.reference'))->firstOrFail();
    }

    /** A pending withdrawal created the OLD way (no hold, marker NULL). */
    protected function legacyWithdrawal(User $user, Currency $currency, string $amount, string $status = 'pending'): WithdrawRequest
    {
        return WithdrawRequest::create([
            'reference' => 'WD-H-'.Str::upper(Str::random(10)),
            'user_id' => $user->id, 'currency_id' => $currency->id,
            'amount' => $amount, 'fee_amount' => '0', 'net_amount' => $amount,
            'withdrawal_address' => 'TLegacy'.str_pad((string) ++$this->whSeq, 8, '0', STR_PAD_LEFT),
            'status' => $status,
        ]);
    }

    private ?User $whDefaultAdmin = null;

    /** Created once and early so "no write" row counts are not polluted by admin creation. */
    protected function defaultAdmin(): User
    {
        return $this->whDefaultAdmin ??= $this->makeAdmin();
    }

    protected function adminCall(string $action, WithdrawRequest $w, ?User $admin = null, array $body = []): TestResponse
    {
        $this->actingAs($admin ?? $this->defaultAdmin(), 'sanctum');

        return $this->postJson("/api/v1/admin/withdraw-requests/{$w->id}/{$action}", $body + ['admin_notes' => 'phase2 test']);
    }

    protected function approve(WithdrawRequest $w, ?User $admin = null): TestResponse
    {
        return $this->adminCall('approve', $w, $admin);
    }

    protected function reject(WithdrawRequest $w, ?User $admin = null): TestResponse
    {
        return $this->adminCall('reject', $w, $admin);
    }

    protected function bulk(array $ids, string $action, ?User $admin = null): TestResponse
    {
        $this->actingAs($admin ?? $this->defaultAdmin(), 'sanctum');

        return $this->postJson('/api/v1/admin/withdraw-requests/bulk-action', [
            'action' => $action, 'withdrawal_ids' => $ids, 'admin_notes' => 'bulk phase2',
        ]);
    }

    protected function holdOf(WithdrawRequest $w): ?WalletHold
    {
        return WalletHold::reference('withdraw_request', (string) $w->id)->first();
    }

    /** @return array{total:string,reserved:string,available:string} */
    protected function balances(Wallet $wallet): array
    {
        $b = app(WalletBalanceReader::class)->getBalance((int) $wallet->id, (int) $wallet->currency_id);

        return ['total' => $b['total'], 'reserved' => $b['reserved'], 'available' => $b['available']];
    }

    /** Asserts total/reserved/available and INV-HOLD-1 and INV-HOLD-2 for the wallet. */
    protected function assertBalances(Wallet $wallet, string $total, string $reserved, string $available, string $step = ''): void
    {
        $b = $this->balances($wallet);
        $this->assertSame(0, bccomp($b['total'], $total, 8), "{$step}: total {$b['total']} != {$total}");
        $this->assertSame(0, bccomp($b['reserved'], $reserved, 8), "{$step}: reserved {$b['reserved']} != {$reserved}");
        $this->assertSame(0, bccomp($b['available'], $available, 8), "{$step}: available {$b['available']} != {$available}");
        // INV-HOLD-1
        $this->assertGreaterThanOrEqual(0, bccomp($b['available'], '0', 8), "{$step}: INV-HOLD-1 available negative");
        // INV-HOLD-2: independent sum over active holds
        $independent = '0';
        foreach (WalletHold::where('wallet_id', $wallet->id)->whereIn('state', WalletHold::ACTIVE_STATES)->get() as $h) {
            $independent = bcadd($independent, bcsub((string) $h->amount, (string) $h->settled_amount, 18), 18);
        }
        $this->assertSame(0, bccomp($independent, $b['reserved'], 8), "{$step}: INV-HOLD-2 reserved mismatch");
    }

    /** @return array<string,int> row counts used to prove "no write" and idempotency. */
    protected function rowCounts(): array
    {
        $out = [];
        foreach (['wallet_transactions', 'outbox_events', 'financial_audit_entries', 'activity_log', 'wallet_holds'] as $t) {
            $out[$t] = DB::table($t === 'wallet_holds' ? 'balance_holds' : $t)->count(); // wallet_holds key = balance_holds (storage moved, Phase 2B-1)
        }

        return $out;
    }

    protected function holdEvents(string $type, WalletHold $hold): int
    {
        return DB::table('outbox_events')->where('event_type', $type)
            ->whereRaw("payload->'entity'->>'id' = ?", [(string) $hold->id])->count();
    }

    protected function debits(Wallet $w): int
    {
        return DB::table('wallet_transactions')->where('wallet_id', $w->id)->where('type', 'withdrawal')->count();
    }

    /** Deterministic fingerprint of every table the read-only commands must never change. */
    protected function dataFingerprint(): string
    {
        $parts = [];
        foreach (['wallet_holds', 'wallets', 'withdraw_requests', 'wallet_transactions'] as $t) {
            $parts[$t] = DB::table($t === 'wallet_holds' ? 'balance_holds' : $t)->orderBy('id')->get()->toJson();
        }

        return md5(json_encode($parts));
    }
}
