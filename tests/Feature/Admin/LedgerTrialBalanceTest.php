<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\LedgerPosting;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * FE-M10: Ledger browser and trial balance tests.
 *
 * AT-M10: trial balance returns per-asset totals with decimal string amounts.
 */
class LedgerTrialBalanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function adminUser(): \App\Models\User
    {
        return $this->makeAdmin();
    }

    public function test_ledger_accounts_requires_authentication(): void
    {
        $this->getJson('/api/v1/admin/ledger/accounts')->assertUnauthorized();
    }

    public function test_ledger_accounts_returns_paginated_list(): void
    {
        $admin = $this->adminUser();

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/ledger/accounts');

        $response->assertOk()
            ->assertJsonStructure(['data', 'current_page', 'total', 'per_page']);
    }

    public function test_trial_balance_requires_authentication(): void
    {
        $this->getJson('/api/v1/admin/ledger/trial-balance')->assertUnauthorized();
    }

    public function test_trial_balance_returns_per_asset_totals(): void
    {
        $admin = $this->adminUser();

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/ledger/trial-balance');

        $response->assertOk()
            ->assertJsonStructure(['as_of_date', 'items']);

        $this->assertIsArray($response->json('items'));
    }

    public function test_trial_balance_items_have_string_amounts(): void
    {
        $admin    = $this->adminUser();
        $currency = Currency::factory()->create(['code' => 'TRB_TEST', 'status' => 'active']);

        // Create a ledger account and a simple posting
        $account = LedgerAccount::create([
            'code'         => 'TEST-TRB-CCY' . $currency->id . '-FEE-REVENUE',
            'name'         => 'Test Trial Balance Account',
            'owner_type'   => 'platform',
            'owner_id'     => null,
            'currency_id'  => $currency->id,
            'account_type' => 'fee_revenue',
            'active'       => true,
        ]);

        $journal = JournalEntry::create([
            'reference_type' => 'test',
            'reference_id'   => 1,
            'description'    => 'Trial balance test',
            'status'         => 'posted',
            'actor_type'     => 'system',
        ]);

        LedgerPosting::create([
            'journal_entry_id'  => $journal->id,
            'ledger_account_id' => $account->id,
            'currency_id'       => $currency->id,
            'debit'             => '0.00000000',
            'credit'            => '50.00000000',
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/ledger/trial-balance');

        $response->assertOk();

        $items = $response->json('items');
        $this->assertIsArray($items);

        // Find the test asset entry
        $testEntry = collect($items)->firstWhere('asset_code', 'TRB_TEST');
        $this->assertNotNull($testEntry, 'TRB_TEST entry must appear in trial balance');

        // All amounts must be strings
        $this->assertIsString($testEntry['total_debit'],  'total_debit must be a string');
        $this->assertIsString($testEntry['total_credit'], 'total_credit must be a string');
        $this->assertIsString($testEntry['net'],          'net must be a string');

        // Verify the value
        $this->assertStringStartsWith('50', $testEntry['total_credit']);
    }

    public function test_trial_balance_keeps_precision_for_large_high_decimal_values(): void
    {
        $admin    = $this->adminUser();
        $currency = Currency::factory()->create(['code' => 'TRB_PREC', 'status' => 'active']);

        $account = LedgerAccount::create([
            'code'         => 'TEST-TRB-PREC-' . $currency->id,
            'name'         => 'Precision Account',
            'owner_type'   => 'platform',
            'owner_id'     => null,
            'currency_id'  => $currency->id,
            'account_type' => 'fee_revenue',
            'active'       => true,
        ]);

        $journal = JournalEntry::create([
            'reference_type' => 'test',
            'reference_id'   => 2,
            'description'    => 'Precision test',
            'status'         => 'posted',
            'actor_type'     => 'system',
        ]);

        $amount = '1234567890123.123456789012345678';
        foreach ([['debit' => $amount, 'credit' => '0'], ['debit' => '0', 'credit' => $amount]] as $p) {
            LedgerPosting::create([
                'journal_entry_id'  => $journal->id,
                'ledger_account_id' => $account->id,
                'currency_id'       => $currency->id,
                'debit'             => $p['debit'],
                'credit'            => $p['credit'],
            ]);
        }

        $entry = collect($this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/ledger/trial-balance')
            ->assertOk()
            ->json('items'))->firstWhere('asset_code', 'TRB_PREC');

        $this->assertSame('1234567890123.12345678', $entry['total_debit']);
        $this->assertSame('1234567890123.12345678', $entry['total_credit']);
        $this->assertSame('0.00000000', $entry['net']);
    }

    public function test_trial_balance_accepts_as_of_date(): void
    {
        $admin = $this->adminUser();

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/ledger/trial-balance?as_of_date=2025-01-01');

        $response->assertOk();
        $this->assertEquals('2025-01-01', $response->json('as_of_date'));
    }

    public function test_ledger_journals_returns_paginated_list(): void
    {
        $admin = $this->adminUser();

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/ledger/journals');

        $response->assertOk()
            ->assertJsonStructure(['data', 'current_page', 'total', 'per_page']);
    }
}
