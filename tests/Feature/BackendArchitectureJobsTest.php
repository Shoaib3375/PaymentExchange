<?php

namespace Tests\Feature;

use App\Jobs\ExpireGuestAccount;
use App\Jobs\ProcessKycDocument;
use App\Jobs\SendBroadcast;
use App\Jobs\SendExchangeStatusNotification;
use App\Jobs\SyncExchangeRates;
use App\Models\Broadcast;
use App\Models\Currency;
use App\Models\ExchangeRequest;
use App\Models\GuestExchange;
use App\Models\KycDocument;
use App\Models\User;
use App\Services\WalletLedgerService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BackendArchitectureJobsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_seeder_initialized_currencies_and_roles(): void
    {
        // Seeder creates BDT (base), EUR, USD-WISE, USD-VOLET, USDT-TRC20, USDT-BEP20
        // plus USDT and USDC from NetworkSeeder
        $this->assertDatabaseHas('currencies', ['code' => 'BDT']);

        $customer = User::where('email', 'customer@example.com')->first();
        $this->assertNotNull($customer);
        $this->assertTrue($customer->hasRole('customer'));

        $admin = User::where('email', 'admin@example.com')->first();
        $this->assertNotNull($admin);
        $this->assertTrue($admin->hasRole('admin'));
    }

    public function test_sync_exchange_rates_job_dispatches_correctly(): void
    {
        Bus::fake();
        SyncExchangeRates::dispatch();
        Bus::assertDispatched(SyncExchangeRates::class);
    }

    public function test_kyc_upload_dispatches_kyc_process_job(): void
    {
        Bus::fake();

        $user = User::where('email', 'customer@example.com')->first();
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/kyc/documents', [
            'type'     => 'passport',
            'document' => UploadedFile::fake()->create('passport.jpg', 500),
        ]);

        $response->assertStatus(201);
        Bus::assertDispatched(ProcessKycDocument::class);
    }

    public function test_broadcast_creation_dispatches_send_broadcast_job(): void
    {
        Bus::fake();

        $admin = User::where('email', 'admin@example.com')->first();
        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/v1/admin/broadcasts', [
            'title'    => 'Important Maintenance',
            'message'  => 'The system will go offline tonight.',
            'channels' => ['in_app', 'email'],
        ]);

        $response->assertStatus(201);
        Bus::assertDispatched(SendBroadcast::class);
    }

    public function test_exchange_status_transitions_dispatch_notification_job(): void
    {
        Bus::fake();

        $user = User::where('email', 'customer@example.com')->first();
        $bdt  = Currency::where('code', 'BDT')->first();
        $eur  = Currency::where('code', 'EUR')->first();

        $exchange = ExchangeRequest::create([
            'reference'        => 'AGIO-TEST-01',
            'user_id'          => $user->id,
            'type'             => 'buy',
            'from_currency_id' => $eur->id,
            'to_currency_id'   => $bdt->id,
            'amount'           => '10.00000000',
            'rate'             => '130.00000000',
            'fee'              => '0.15000000',
            'receive_amount'   => '1299.85000000',
            'status'           => 'pending',
        ]);

        $admin   = User::where('email', 'admin@example.com')->first();
        $service = app(\App\Services\ExchangeService::class);
        $service->approve($exchange, $admin, 'Looks good.');

        Bus::assertDispatched(SendExchangeStatusNotification::class);
    }

    public function test_expire_guest_account_process(): void
    {
        $give    = Currency::where('code', 'BDT')->first();
        $receive = Currency::where('code', 'EUR')->first();

        $user = User::create([
            'name'     => 'John Guest',
            'username' => 'johnguest_' . uniqid(),
            'email'    => 'john_guest_' . uniqid() . '@guest.com',
            'password' => 'temp-pw',
            'country'  => 'Unknown',
            'status'   => 'pending_activation',
        ]);

        $guestExchange = GuestExchange::create([
            'reference'              => 'AGIO-GUEST-' . uniqid(),
            'give_currency_id'       => $give->id,
            'receive_currency_id'    => $receive->id,
            'amount'                 => '50.00000000',
            'receiving_address'      => '0xAddress',
            'receiving_account_name' => 'John Guest Account',
            'full_name'              => 'John Guest',
            'national_id_number'     => '1234567890',
            'id_document_path'       => 'doc.jpg',
            'email'                  => $user->email,
            'wants_account'          => true,
            'temp_password_hash'     => 'hash',
            'password_reset_deadline'=> now()->subHours(13),
            'converted_user_id'      => $user->id,
            'status'                 => 'pending_payment',
        ]);

        (new ExpireGuestAccount())->handle();

        $this->assertSame('expired', $guestExchange->fresh()->status);
        $this->assertSame('suspended', $user->fresh()->status);
    }

    public function test_reconcile_wallet_balances_runs_without_error(): void
    {
        // Just verify the job runs without throwing
        $job = new \App\Jobs\ReconcileWalletBalances();
        $job->handle(app(\App\Services\ReconciliationService::class), app(\App\Services\OperatorAlert::class));

        $this->assertTrue(true);
    }
}
