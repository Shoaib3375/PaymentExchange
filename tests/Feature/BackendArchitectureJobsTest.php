<?php

namespace Tests\Feature;

use App\Jobs\ExpireGuestAccount;
use App\Jobs\ProcessKycDocument;
use App\Jobs\ReconcileWalletBalances;
use App\Jobs\SendBroadcast;
use App\Jobs\SendExchangeStatusNotification;
use App\Jobs\SyncExchangeRates;
use App\Models\Broadcast;
use App\Models\Currency;
use App\Models\ExchangeRequest;
use App\Models\GuestExchange;
use App\Models\KycDocument;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\ExchangeRateService;
use App\Services\ExchangeService;
use App\Services\WalletLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BackendArchitectureJobsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Seed initial data: roles, permissions, settings, currencies, and default users
        $this->seed();
    }

    /**
     * Test seeds are created correctly.
     */
    public function test_seeder_initialized_currencies_and_roles(): void
    {
        $this->assertDatabaseHas('currencies', ['code' => 'USD']);
        $this->assertDatabaseHas('currencies', ['code' => 'BDT']);

        $customer = User::where('email', 'customer@example.com')->first();
        $this->assertNotNull($customer);
        $this->assertTrue($customer->hasRole('customer'));

        $admin = User::where('email', 'admin@example.com')->first();
        $this->assertNotNull($admin);
        $this->assertTrue($admin->hasRole('admin'));
    }

    /**
     * Test ExchangeRateService updates rates.
     */
    public function test_exchange_rate_sync_updates_rates_and_history(): void
    {
        // Mock API responses for Fiat & Crypto
        Http::fake([
            'open.er-api.com/*' => Http::response(['rates' => ['EUR' => 0.95000000, 'BDT' => 112.00000000]], 200),
            'api.coingecko.com/*' => Http::response(['bitcoin' => ['usd' => 60000.0], 'ethereum' => ['usd' => 3000.0]], 200),
        ]);

        $service = app(ExchangeRateService::class);
        $service->syncRates();

        $this->assertDatabaseHas('currencies', [
            'code' => 'EUR',
            'rate_to_base' => '0.95000000'
        ]);

        // BTC rate: 1/60000 = 0.00001667
        $this->assertDatabaseHas('currencies', [
            'code' => 'BTC',
            'rate_to_base' => '0.00001667'
        ]);

        // Ensure rate history snaps are created
        $eur = Currency::where('code', 'EUR')->first();
        $this->assertDatabaseHas('exchange_rate_history', [
            'currency_id' => $eur->id,
            'rate' => '0.95000000'
        ]);
    }

    /**
     * Test SyncExchangeRates job dispatches correctly and handles.
     */
    public function test_sync_exchange_rates_job_dispatches_correctly(): void
    {
        Queue::fake();

        SyncExchangeRates::dispatch();

        Queue::assertDispatched(SyncExchangeRates::class);
    }

    /**
     * Test KycController dispatches ProcessKycDocument.
     */
    public function test_kyc_upload_dispatches_kyc_process_job(): void
    {
        Queue::fake();

        $user = User::where('email', 'customer@example.com')->first();
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/kyc/documents', [
            'type' => 'passport',
            'document' => UploadedFile::fake()->create('passport.jpg', 500)
        ]);

        $response->assertStatus(201);
        Queue::assertDispatched(ProcessKycDocument::class);
    }

    /**
     * Test Admin BroadcastController dispatches SendBroadcast.
     */
    public function test_broadcast_creation_dispatches_send_broadcast_job(): void
    {
        Queue::fake();

        $admin = User::where('email', 'admin@example.com')->first();
        Sanctum::actingAs($admin);

        $response = $this->postJson('/api/v1/admin/broadcasts', [
            'title' => 'Important Maintenance',
            'message' => 'The system will go offline tonight.',
            'channels' => ['in_app', 'email']
        ]);

        $response->assertStatus(201);
        Queue::assertDispatched(SendBroadcast::class);
    }

    /**
     * Test SendBroadcast job runs chunked distribution.
     */
    public function test_send_broadcast_execution(): void
    {
        Mail::fake();

        $broadcast = Broadcast::create([
            'title' => 'Test Promo',
            'message' => 'Get 5% discount on fee now!',
            'channels' => ['in_app', 'email'],
            'sent_by' => User::where('email', 'admin@example.com')->value('id'),
            'sent_at' => now(),
        ]);

        $job = new SendBroadcast($broadcast);
        $job->handle();

        // The customer should receive an in-app notification & email
        $customer = User::where('email', 'customer@example.com')->first();
        $this->assertDatabaseHas('notifications', [
            'user_id' => $customer->id,
            'title' => 'Test Promo',
            'body' => 'Get 5% discount on fee now!'
        ]);

        Mail::assertSent(function (\Illuminate\Mail\Events\MessageSending $mail) use ($customer) {
            return $mail->message->getTo()[0]->getAddress() === $customer->email;
        });
    }

    /**
     * Test SendExchangeStatusNotification is dispatched on status change in ExchangeService.
     */
    public function test_exchange_status_transitions_dispatch_notification_job(): void
    {
        Queue::fake();

        $user = User::where('email', 'customer@example.com')->first();
        $usd = Currency::where('code', 'USD')->first();
        $bdt = Currency::where('code', 'BDT')->first();

        // Set up mock exchange
        $exchange = ExchangeRequest::create([
            'reference' => 'AGG-99',
            'user_id' => $user->id,
            'type' => 'buy',
            'from_currency_id' => $usd->id,
            'to_currency_id' => $bdt->id,
            'amount' => 10.0,
            'rate' => 110.0,
            'fee' => 1.0,
            'receive_amount' => 1090.0,
            'status' => 'pending',
        ]);

        $admin = User::where('email', 'admin@example.com')->first();

        $service = app(ExchangeService::class);
        $service->approve($exchange, $admin, 'Looks good.');

        Queue::assertDispatched(SendExchangeStatusNotification::class);
    }

    /**
     * Test SendExchangeStatusNotification execution.
     */
    public function test_exchange_notification_runs_and_creates_records(): void
    {
        Mail::fake();

        $user = User::where('email', 'customer@example.com')->first();
        $usd = Currency::where('code', 'USD')->first();
        $bdt = Currency::where('code', 'BDT')->first();

        $exchange = ExchangeRequest::create([
            'reference' => 'AGG-101',
            'user_id' => $user->id,
            'type' => 'buy',
            'from_currency_id' => $usd->id,
            'to_currency_id' => $bdt->id,
            'amount' => 10.0,
            'rate' => 110.0,
            'fee' => 1.0,
            'receive_amount' => 1090.0,
            'status' => 'pending',
        ]);

        $job = new SendExchangeStatusNotification($exchange, 'exchange_approved', 'Exchange Approved', 'Your exchange is approved.');
        $job->handle();

        $this->assertDatabaseHas('notifications', [
            'user_id' => $user->id,
            'type' => 'exchange_approved',
            'title' => 'Exchange Approved'
        ]);

        Mail::assertSent(function (\Illuminate\Mail\Events\MessageSending $mail) use ($user) {
            return $mail->message->getTo()[0]->getAddress() === $user->email;
        });
    }

    /**
     * Test ExpireGuestAccount deactivates users and deactivates link.
     */
    public function test_expire_guest_account_process(): void
    {
        $give = Currency::where('code' , 'USD')->first();
        $receive = Currency::where('code', 'EUR')->first();

        // 1. Create a guest user that opted for account, reset password deadline in pass
        $user = User::create([
            'name' => 'John Guest',
            'username' => 'johnguest123',
            'email' => 'john@guest.com',
            'password' => 'temp-pw',
            'country' => 'Unknown',
            'status' => 'pending_activation',
        ]);

        $guestExchange = GuestExchange::create([
            'reference' => 'AGIO-GUEST-001',
            'give_currency_id' => $give->id,
            'receive_currency_id' => $receive->id,
            'amount' => 50.0,
            'receiving_address' => '0xAddress',
            'receiving_account_name' => 'John Guest Account',
            'full_name' => 'John Guest',
            'national_id_number' => '1234567890',
            'id_document_path' => 'doc.jpg',
            'email' => 'john@guest.com',
            'wants_account' => true,
            'temp_password_hash' => 'hash',
            'password_reset_deadline' => now()->subHours(13), // expired
            'converted_user_id' => $user->id,
            'status' => 'pending_payment',
        ]);

        $job = new ExpireGuestAccount();
        $job->handle();

        $guestExchange->refresh();
        $this->assertEquals('expired', $guestExchange->status);

        $user->refresh();
        $this->assertEquals('suspended', $user->status);
    }

    /**
     * Test ReconcileWalletBalances logs discrepancies.
     */
    public function test_reconcile_wallet_balances_runs_clean_and_finds_drift(): void
    {
        $user = User::where('email', 'customer@example.com')->first();
        $usd = Currency::where('code', 'USD')->first();

        $ledger = app(WalletLedgerService::class);
        $wallet = $ledger->getOrCreateWallet($user, $usd);

        // Record a transaction of +100
        $ledger->credit($wallet, '100.00', 'deposit');

        // Verify balance is 100
        $wallet->refresh();
        $this->assertEquals('100.00000000', $wallet->balance);

        Log::shouldReceive('info')
            ->once()
            ->with("ReconcileWalletBalances: Wallet integrity scan completed.");

        $job = new ReconcileWalletBalances();
        $job->handle();

        // Manipulate balance manually bypass ledger to cause drift
        $wallet->update(['balance' => '90.00000000']);

        Log::shouldReceive('critical')
            ->once();

        Log::shouldReceive('info')
            ->once()
            ->with("ReconcileWalletBalances: Wallet integrity scan completed.");

        $job->handle();
    }
}
