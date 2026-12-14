<?php

declare(strict_types=1);

namespace Tests\Unit\Fintech;

use App\Models\WalletHold;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * INV-HOLD-3 architectural test (FE-M04).
 *
 * Tests that a directly-inserted wallet_hold row (bypassing HoldService) has
 * no audit trail and is detected by fintech:wallet-integrity-check when
 * fintech.audit.enabled is true.
 *
 * This is an architectural / detection test, not a prevention test.
 * The DB itself cannot prevent direct inserts (there is no trigger for that).
 * The integrity check command is the detection mechanism.
 */
class InvariantEnforcementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'fintech.wallet.holds_enabled' => true,
            'fintech.ledger.enabled'       => false,
            'fintech.audit.enabled'        => true,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // INV-HOLD-3: DB does not prevent direct insert (architectural fact), but
    // WalletIntegrityCheckCommand detects the missing audit trail for a mutated
    // hold that was never written via HoldService.
    // ─────────────────────────────────────────────────────────────────────────

    public function test_direct_db_insert_bypasses_holdservice_but_lacks_audit_trail(): void
    {
        // Create a wallet with a hold inserted directly (simulating INV-HOLD-3 violation)
        $userId = DB::table('users')->insertGetId([
            'name'       => 'INV3 Test ' . uniqid(),
            'username'   => 'inv3_' . uniqid(),
            'email'      => 'inv3_' . uniqid() . '@example.com',
            'password'   => bcrypt('pass'),
            'status'     => 'active',
            'kyc_status' => 'approved',
            'country'    => 'US',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $assetId = DB::table('currencies')->insertGetId([
            'code'                      => 'INV' . rand(100, 999),
            'name'                      => 'INV Test ' . uniqid(),
            'symbol'                    => 'I',
            'type'                      => 'fiat',
            'status'                    => 'active',
            'conversion_rate'           => '1.00000000',
            'rate_to_base'              => '1.00000000',
            'min_sell'                  => '1.00000000',
            'max_sell'                  => '9999.00000000',
            'min_buy'                   => '1.00000000',
            'max_buy'                   => '9999.00000000',
            'buy_fixed_charge'          => '0.00000000',
            'buy_percent_charge'        => 0,
            'sell_fixed_charge'         => '0.00000000',
            'sell_percent_charge'       => 0,
            'percent_decrease_for_buy'  => 0,
            'percent_increase_for_sell' => 0,
            'available_for_buy'         => true,
            'available_for_sell'        => true,
            'decimal_places'            => 8,
            'created_at'                => now(),
            'updated_at'                => now(),
        ]);

        $walletId = DB::table('wallets')->insertGetId([
            'user_id'         => $userId,
            'currency_id'     => $assetId,
            'balance'         => '500.00000000',
            'frozen_balance'  => '0.00000000',
            'pending_balance' => '0.00000000',
            'status'          => 'active',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        // ── Direct insert bypassing HoldService ───────────────────────────────
        // The DB accepts this insert — no trigger prevents it. This is by design.
        // HoldService is an application-level guard, not a DB-level constraint.
        $holdId = DB::table('balance_holds')->insertGetId(['hold_kind' => 'wallet', 
            'wallet_id'      => $walletId,
            'user_id'        => $userId,
            'asset_id'       => $assetId,
            'amount'         => '100.000000000000000000',
            'settled_amount' => '0.000000000000000000',
            'purpose'        => WalletHold::PURPOSE_WITHDRAWAL,
            'reference_type' => 'withdraw_request',
            'reference_key'   => '99991',
            'state'          => WalletHold::STATE_RESERVED,
            'expires_at'     => now()->addDays(7),
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        // The hold was inserted successfully — no DB error
        $this->assertDatabaseHas('balance_holds', ['id' => $holdId]);

        // ── Simulate a mutation (updated_at > created_at) ─────────────────────
        // The integrity check specifically looks for holds where updated_at != created_at.
        // Sleep 1 second to ensure the timestamps differ
        sleep(1);
        \App\Services\Fintech\HoldStore::wallet()->where('id', $holdId)->update([
            'state'      => WalletHold::STATE_RESERVED,
            'updated_at' => now()->addSecond(),
        ]);

        // ── Verify: no audit trail entry exists for this hold ─────────────────
        $auditExists = DB::table('financial_audit_entries')
            ->where('entity_type', 'wallet_hold')
            ->where('entity_id', (string) $holdId)
            ->exists();

        $this->assertFalse($auditExists,
            'A directly-inserted hold must have no audit trail (bypassed HoldService)');

        // ── Run the integrity check command ───────────────────────────────────
        // The WalletIntegrityCheckCommand will detect INV-HOLD-3 for this hold
        // when fintech.audit.enabled = true (the hold was mutated, no audit row).
        $exitCode = Artisan::call('fintech:wallet-integrity-check');

        // The command detects the INV-HOLD-3 violation and returns exit code 1
        // (non-zero) since there is at least one hold with no audit trail.
        $this->assertEquals(1, $exitCode,
            'WalletIntegrityCheckCommand should exit 1 when a hold lacks an audit trail (INV-HOLD-3)');
    }
}
