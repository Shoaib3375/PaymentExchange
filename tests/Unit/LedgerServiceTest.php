<?php

namespace Tests\Unit;

use App\Services\LedgerService;
use LogicException;
use Tests\TestCase;

class LedgerServiceTest extends TestCase
{
    private LedgerService $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ledger = app(LedgerService::class);
    }

    // ── Balanced entries ──────────────────────────────────────────────────────

    public function test_post_creates_balanced_journal_entry(): void
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();

        $platformAccount  = $this->ledger->platformTreasuryAccount($usdt->id);
        $customerAccount  = $this->ledger->customerAssetAccount($user->id, $usdt->id);

        // Platform receives funds (debit platform treasury), owes customer (credit customer asset)
        $entry = $this->ledger->post(
            referenceType: 'order',
            referenceId:   1,
            description:   'Test deposit',
            actorType:     'system',
            actorId:       null,
            lines: [
                ['account' => $platformAccount,  'debit'  => '100.00000000', 'description' => 'Platform receives'],
                ['account' => $customerAccount,  'credit' => '100.00000000', 'description' => 'Customer credited'],
            ],
        );

        $this->assertTrue($entry->isBalanced());
        $this->assertSame(2, $entry->postings()->count());
        $this->assertSame('posted', $entry->status);
    }

    public function test_post_rejects_unbalanced_entry(): void
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();

        $customerAccount = $this->ledger->customerAssetAccount($user->id, $usdt->id);
        $treasuryAccount = $this->ledger->platformTreasuryAccount($usdt->id);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('does not balance');

        $this->ledger->post(
            referenceType: 'order',
            referenceId:   1,
            description:   'Unbalanced entry',
            actorType:     'system',
            actorId:       null,
            lines: [
                ['account' => $customerAccount, 'debit'  => '100.00000000'],
                ['account' => $treasuryAccount, 'credit' => '99.00000000'], // mismatch
            ],
        );
    }

    public function test_posting_is_immutable(): void
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();

        $entry = $this->ledger->recordDeposit($user->id, $usdt->id, '100.00000000', 'deposit_request', 1);
        $posting = $entry->postings()->first();

        $this->expectException(LogicException::class);

        $posting->update(['credit' => '999.00000000']);
    }

    // ── Account balance ───────────────────────────────────────────────────────

    public function test_compute_balance_from_postings(): void
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();

        $this->ledger->recordDeposit($user->id, $usdt->id, '500.00000000', 'deposit_request', 1);
        $this->ledger->recordDeposit($user->id, $usdt->id, '300.00000000', 'deposit_request', 2);

        $account = $this->ledger->customerAssetAccount($user->id, $usdt->id);
        $balance = $account->computeBalance();

        $this->assertSame(bccomp('800.00000000', $balance, 8), 0);
    }

    public function test_negative_balance_rejected_for_asset_account(): void
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();

        // customer_asset starts at zero balance (no deposits yet)
        $customerAccount = $this->ledger->customerAssetAccount($user->id, $usdt->id);
        $treasuryAccount = $this->ledger->platformTreasuryAccount($usdt->id);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('negative');

        // Trying to debit (reduce) customer account when it has zero balance
        $this->ledger->post(
            referenceType: 'order',
            referenceId:   1,
            description:   'Overdraft attempt — customer sends without having balance',
            actorType:     'system',
            actorId:       null,
            lines: [
                ['account' => $customerAccount, 'debit'  => '100.00000000'], // would go negative
                ['account' => $treasuryAccount, 'credit' => '100.00000000'],
            ],
        );
    }

    // ── Reversal ──────────────────────────────────────────────────────────────

    public function test_reverse_creates_compensating_entry(): void
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();

        $original = $this->ledger->recordDeposit($user->id, $usdt->id, '200.00000000', 'deposit_request', 1);

        $reversal = $this->ledger->reverse($original, 'Test reversal', 'admin', 1);

        $this->assertSame('reversed', $original->fresh()->status);
        $this->assertSame($original->id, $reversal->reversal_of);
        $this->assertTrue($reversal->isBalanced());

        // After reversal, net balance should be zero
        $account = $this->ledger->customerAssetAccount($user->id, $usdt->id);
        $balance = $account->computeBalance();
        $this->assertSame(bccomp('0.00000000', $balance, 8), 0);
    }

    public function test_cannot_reverse_already_reversed_entry(): void
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();

        $entry = $this->ledger->recordDeposit($user->id, $usdt->id, '100.00000000', 'deposit_request', 1);
        $this->ledger->reverse($entry, 'First reversal', 'admin', 1);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('already been reversed');

        $this->ledger->reverse($entry->fresh(), 'Second reversal', 'admin', 1);
    }

    // ── Holds ─────────────────────────────────────────────────────────────────

    public function test_place_and_release_hold(): void
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();

        $this->ledger->recordDeposit($user->id, $usdt->id, '500.00000000', 'deposit_request', 1);
        $account = $this->ledger->customerAssetAccount($user->id, $usdt->id);

        $hold = $this->ledger->placeHold($account, '200.00000000', 'Pending order', 'order', 1);

        $this->assertSame(bccomp('300.00000000', $account->computeAvailableBalance(), 8), 0);

        $this->ledger->releaseHold($hold);

        $this->assertSame(bccomp('500.00000000', $account->computeAvailableBalance(), 8), 0);
    }

    public function test_hold_cannot_exceed_available_balance(): void
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();

        $this->ledger->recordDeposit($user->id, $usdt->id, '100.00000000', 'deposit_request', 1);
        $account = $this->ledger->customerAssetAccount($user->id, $usdt->id);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Insufficient available balance');

        $this->ledger->placeHold($account, '500.00000000', 'Too large', 'order', 1);
    }

    // ── Global invariant ──────────────────────────────────────────────────────

    public function test_verify_global_balance_is_clean_after_deposits(): void
    {
        [$usdt, $usdc] = $this->makeStablecoins();
        $user = $this->makeUser();

        $this->ledger->recordDeposit($user->id, $usdt->id, '1000.00000000', 'deposit_request', 1);
        $this->ledger->recordDeposit($user->id, $usdc->id, '500.00000000', 'deposit_request', 2);

        $result = $this->ledger->verifyGlobalBalance();

        foreach ($result as $check) {
            $this->assertTrue($check['balanced'], "Ledger not balanced: " . json_encode($check));
        }
    }

    // ── Account factory helper ────────────────────────────────────────────────

    public function test_find_or_create_for_is_idempotent(): void
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();

        $a1 = $this->ledger->customerAssetAccount($user->id, $usdt->id);
        $a2 = $this->ledger->customerAssetAccount($user->id, $usdt->id);

        $this->assertSame($a1->id, $a2->id);
    }
}
