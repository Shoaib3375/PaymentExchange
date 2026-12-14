<?php

declare(strict_types=1);

namespace Tests\Feature\Phase2b1;

use App\Models\BalanceHold;
use App\Models\WalletHold;
use App\Services\LedgerService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;

#[Group('phase2b1')]
class HoldStorageMappingTest extends HoldStorageTestCase
{
    private function fundedAccount(LedgerService $ledger, $user, $currency)
    {
        $customer = $ledger->customerAssetAccount($user->id, $currency->id);
        $ledger->post('order', 1, 'fund', 'system', null, [
            ['account' => $ledger->platformTreasuryAccount($currency->id), 'debit' => '100.00000000', 'description' => 'in'],
            ['account' => $customer, 'credit' => '100.00000000', 'description' => 'out'],
        ]);

        return $customer;
    }

    public function test_hold_service_writes_only_wallet_kind_rows_in_balance_holds(): void
    {
        $legacyBefore = DB::table('balance_holds')->where('hold_kind', 'ledger_account')->count();

        $hold = $this->reserve('100.000000000000000000', '9101');

        $row = DB::table('balance_holds')->where('id', $hold->id)->first();
        $this->assertSame('wallet', $row->hold_kind);
        $this->assertNull($row->ledger_account_id);
        $this->assertNull($row->reference_id, 'legacy bigint reference_id stays NULL for wallet rows');
        $this->assertSame('9101', $row->reference_key);
        $this->assertSame('9101', $hold->reference_id, 'model keeps the reference_id API');
        $this->assertSame(1, (int) $row->attempt);
        $this->assertSame('RESERVED', $row->state);
        $this->assertSame('active', $row->status, 'legacy status column is trigger-synced');
        $this->assertSame($legacyBefore, DB::table('balance_holds')->where('hold_kind', 'ledger_account')->count());
        $this->assertFalse(Schema::hasTable('wallet_holds') && DB::table('wallet_holds')->where('wallet_id', $this->walletId)->exists());
    }

    public function test_wallet_hold_model_never_returns_legacy_rows_and_vice_versa(): void
    {
        $user = $this->makeUser();
        [$usdt] = $this->makeStablecoins();
        $ledger = app(LedgerService::class);
        $account = $this->fundedAccount($ledger, $user, $usdt);
        $legacy = $ledger->placeHold($account, '5.00000000', 'legacy encumbrance', 'order', 1);

        $wallet = $this->reserve('10.000000000000000000', '9102');

        $this->assertNull(WalletHold::find($legacy->id), 'WalletHold must not see legacy rows');
        $this->assertNotNull(BalanceHold::find($legacy->id));
        $this->assertNull(BalanceHold::find($wallet->id), 'legacy model must not see wallet rows');
        $this->assertSame('ledger_account', DB::table('balance_holds')->where('id', $legacy->id)->value('hold_kind'));
        $this->assertSame(0, $account->holds()->where('id', $wallet->id)->count());
    }

    public function test_legacy_amounts_keep_eight_decimal_semantics_after_widening(): void
    {
        $user = $this->makeUser();
        [$usdt] = $this->makeStablecoins();
        $ledger = app(LedgerService::class);
        $account = $this->fundedAccount($ledger, $user, $usdt);
        $legacy = $ledger->placeHold($account, '5.12345678', 'legacy', 'order', 2);

        $this->assertSame('5.12345678', (string) BalanceHold::find($legacy->id)->amount);
    }

    public function test_db_check_constraints_reject_malformed_wallet_rows(): void
    {
        $base = [
            'hold_kind' => 'wallet', 'wallet_id' => $this->walletId, 'user_id' => $this->userId, 'asset_id' => $this->assetId,
            'amount' => '10', 'purpose' => 'WITHDRAWAL', 'reference_type' => 'withdraw_request', 'reference_key' => '9103',
            'state' => 'RESERVED', 'reason' => 'x',
        ];
        $bad = [
            'missing wallet' => ['wallet_id' => null],
            'bad state' => ['state' => 'BOGUS'],
            'bad purpose' => ['purpose' => 'NOPE'],
            'zero amount' => ['amount' => '0'],
            'settled above amount' => ['settled_amount' => '11'],
            'attempt zero' => ['attempt' => 0],
            'ledger account on wallet row' => ['ledger_account_id' => 1],
        ];
        foreach ($bad as $label => $override) {
            $threw = false;
            DB::beginTransaction();
            try {
                DB::table('balance_holds')->insert(array_merge($base, $override, ['reference_key' => '9103'.crc32($label)]));
            } catch (QueryException) {
                $threw = true;
            }
            DB::rollBack();
            $this->assertTrue($threw, $label.' must be refused by the database');
        }
    }

    public function test_legacy_row_still_requires_a_ledger_account(): void
    {
        $this->expectException(QueryException::class);
        DB::table('balance_holds')->insert(['amount' => '1', 'reason' => 'x', 'status' => 'active']);
    }
}
