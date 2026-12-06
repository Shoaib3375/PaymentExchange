<?php

namespace Tests\Feature\Hotfix;

use App\Exceptions\BrokerUnavailableException;
use App\Http\Controllers\Api\Admin\DepositRequestController;
use App\Http\Controllers\Api\Admin\WithdrawRequestController;
use App\Models\Currency;
use App\Models\DepositRequest;
use App\Models\OutboxEvent;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletAddress;
use App\Models\WalletTransaction;
use App\Models\WithdrawRequest;
use App\Services\OperatorAlert;
use App\Services\OutboxPublisherService;
use App\Services\WalletLedgerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * FE-M00.1 group C: H7 (request-row concurrency), H8 (activity-log PII), H9 (outbox relay).
 *
 * The test database runs every test inside one transaction on one connection, so
 * a true two-connection race cannot be exercised here (that is AT-M04-11 / AT-H9-01
 * on the FE-QA harness). H7 is tested with stale in-memory instances, which is the
 * deterministic form of the same defect, and by asserting the lock is requested.
 * H9 uses fake publishers only; no broker is contacted.
 */
class HotfixGroupCTest extends TestCase
{
    private function req(array $data = []): Request
    {
        return Request::create('/', 'POST', $data);
    }

    private function fundedWallet(User $user, Currency $currency, string $balance = '1000.00000000'): Wallet
    {
        $wallet = app(WalletLedgerService::class)->getOrCreateWallet($user, $currency);
        $wallet->update(['balance' => $balance]);

        return $wallet;
    }

    private function makeWithdrawal(User $user, Currency $currency, string $amount = '100.00000000'): WithdrawRequest
    {
        return WithdrawRequest::create([
            'reference'          => 'WD-' . Str::upper(Str::random(12)),
            'user_id'            => $user->id,
            'currency_id'        => $currency->id,
            'amount'             => $amount,
            'fee_amount'         => '0',
            'net_amount'         => $amount,
            'withdrawal_address' => 'TTestAddressNotReal0000000000000000',
            'status'             => 'pending',
        ]);
    }

    private function makeDeposit(User $user, Currency $currency, string $amount = '50.00000000'): DepositRequest
    {
        $addr = WalletAddress::create([
            'currency_id' => $currency->id,
            'address'     => 'ADDR-' . Str::random(20),
            'label'       => 'test',
        ]);

        return DepositRequest::create([
            'reference'         => 'DP-' . Str::upper(Str::random(12)),
            'user_id'           => $user->id,
            'currency_id'       => $currency->id,
            'wallet_address_id' => $addr->id,
            'amount'            => $amount,
            'status'            => 'pending',
        ]);
    }

    // ── H7 ────────────────────────────────────────────────────────────────────

    public function test_h7_double_approve_of_stale_instances_debits_once(): void // AT-H7-01
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();
        $this->actingAs($this->makeAdmin(), 'sanctum');
        $wallet = $this->fundedWallet($user, $usdt);
        $w = $this->makeWithdrawal($user, $usdt);

        $a = WithdrawRequest::find($w->id);
        $b = WithdrawRequest::find($w->id);
        $ctl = app(WithdrawRequestController::class);

        $ctl->approve($a, $this->req());

        // Phase 1b D4: a repeat approve of an already approved withdrawal is idempotent (HTTP 200,
        // already_approved) and has no side effects. It used to be a 422 validation error.
        $second = $ctl->approve($b, $this->req());
        $this->assertSame(200, $second->getStatusCode());
        $this->assertTrue($second->getData(true)['already_approved'] ?? false);

        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '900', 8));
        $this->assertSame(1, WalletTransaction::where('reference_type', 'withdraw_request')->where('reference_id', $w->id)->count());
    }

    public function test_h7_double_deposit_confirm_credits_once(): void // AT-H7-02
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();
        $this->actingAs($this->makeAdmin(), 'sanctum');
        $d = $this->makeDeposit($user, $usdt);

        $a = DepositRequest::find($d->id);
        $b = DepositRequest::find($d->id);
        $ctl = app(DepositRequestController::class);

        $ctl->confirm($a, $this->req());

        try {
            $ctl->confirm($b, $this->req());
            $this->fail('Second confirm must fail');
        } catch (ValidationException $e) {
            $this->assertSame('Only pending deposits can be confirmed', $e->errors()['status'][0]);
        }

        $wallet = Wallet::where('user_id', $user->id)->where('currency_id', $usdt->id)->first();
        $this->assertSame(0, bccomp((string) $wallet->balance, '50', 8));
        $this->assertSame(1, WalletTransaction::where('reference_type', 'deposit_request')->where('reference_id', $d->id)->count());
    }

    public function test_h7_deposit_confirm_then_stale_reject_is_refused(): void
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();
        $this->actingAs($this->makeAdmin(), 'sanctum');
        $d = $this->makeDeposit($user, $usdt);
        $stale = DepositRequest::find($d->id);

        app(DepositRequestController::class)->confirm(DepositRequest::find($d->id), $this->req());

        $this->expectException(ValidationException::class);
        app(DepositRequestController::class)->reject($stale, $this->req(['admin_notes' => 'x']));
    }

    public function test_h7_approve_then_stale_rejects_refund_exactly_once(): void // AT-H7-03
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();
        $this->actingAs($this->makeAdmin(), 'sanctum');
        $wallet = $this->fundedWallet($user, $usdt);
        $w = $this->makeWithdrawal($user, $usdt);
        $ctl = app(WithdrawRequestController::class);

        $staleApprove = WithdrawRequest::find($w->id);
        $staleReject1 = WithdrawRequest::find($w->id);
        $staleReject2 = WithdrawRequest::find($w->id);

        $ctl->approve($staleApprove, $this->req());
        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '900', 8));

        // First reject sees the approved row on the lock and refunds once.
        $ctl->reject($staleReject1, $this->req(['admin_notes' => 'no']));
        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '1000', 8));

        // Second reject (also stale: still thinks pending) must not refund again.
        try {
            $ctl->reject($staleReject2, $this->req(['admin_notes' => 'no']));
            $this->fail('Second reject must fail');
        } catch (ValidationException $e) {
            $this->assertSame('Completed or already rejected withdrawals cannot be rejected', $e->errors()['status'][0]);
        }

        $this->assertSame(0, bccomp((string) $wallet->fresh()->balance, '1000', 8));
        $this->assertSame(1, WalletTransaction::where('reference_type', 'withdraw_request_refund')->where('reference_id', $w->id)->count());
    }

    public function test_h7_complete_and_mark_processing_recheck_status_on_locked_row(): void
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();
        $this->actingAs($this->makeAdmin(), 'sanctum');
        $this->fundedWallet($user, $usdt);
        $w = $this->makeWithdrawal($user, $usdt);
        $ctl = app(WithdrawRequestController::class);

        $ctl->approve(WithdrawRequest::find($w->id), $this->req());
        $staleApproved = WithdrawRequest::find($w->id);
        $ctl->complete(WithdrawRequest::find($w->id), $this->req(['transaction_hash' => 'h1']));

        $this->expectException(ValidationException::class);
        $ctl->markProcessing($staleApproved, $this->req());
    }

    public function test_h7_bulk_withdraw_failing_item_does_not_abort_others(): void // AT-H7-04
    {
        [$usdt] = $this->makeStablecoins();
        $okUser = $this->makeUser();
        $noWalletUser = $this->makeUser();
        $poorUser = $this->makeUser();
        $this->actingAs($this->makeAdmin(), 'sanctum');

        $okWallet = $this->fundedWallet($okUser, $usdt);
        $this->fundedWallet($poorUser, $usdt, '1.00000000');
        $ok = $this->makeWithdrawal($okUser, $usdt);
        $boom = $this->makeWithdrawal($noWalletUser, $usdt); // no wallet: firstOrFail throws
        $poor = $this->makeWithdrawal($poorUser, $usdt);

        $res = app(WithdrawRequestController::class)->bulkAction($this->req([
            'action'         => 'approve',
            'withdrawal_ids' => [$boom->id, $ok->id, $poor->id],
        ]));
        $data = $res->getData(true);

        $this->assertSame(1, $data['processed_count']);
        $this->assertCount(2, $data['errors']);
        $this->assertSame('approved', $ok->fresh()->status);
        $this->assertSame('pending', $boom->fresh()->status);
        $this->assertSame('pending', $poor->fresh()->status);
        $this->assertSame(0, bccomp((string) $okWallet->fresh()->balance, '900', 8));
    }

    public function test_h7_request_row_is_locked_before_status_check(): void
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();
        $this->actingAs($this->makeAdmin(), 'sanctum');
        $this->fundedWallet($user, $usdt);
        $w = $this->makeWithdrawal($user, $usdt);

        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });

        app(WithdrawRequestController::class)->approve(WithdrawRequest::find($w->id), $this->req());

        $reqLock = null;
        $walletLock = null;
        foreach ($queries as $i => $sql) {
            if ($reqLock === null && str_contains($sql, 'from "withdraw_requests"') && str_contains($sql, 'for update')) {
                $reqLock = $i;
            }
            if ($walletLock === null && str_contains($sql, 'from "wallets"') && str_contains($sql, 'for update')) {
                $walletLock = $i;
            }
        }
        $this->assertNotNull($reqLock, 'request row must be locked FOR UPDATE');
        $this->assertNotNull($walletLock);
        $this->assertLessThan($walletLock, $reqLock, 'lock order: request row first, wallet second');
    }

    // ── H8 ────────────────────────────────────────────────────────────────────

    private function loggedJson(string $subjectType, int $subjectId): string
    {
        return Activity::where('subject_type', $subjectType)->where('subject_id', $subjectId)
            ->get()->map(fn ($a) => json_encode([$a->attribute_changes, $a->properties]))->implode('|');
    }

    public function test_h8_user_activity_log_has_no_credentials_or_contact_data(): void // AT-H8-01
    {
        $user = User::create([
            'name'              => 'Pii Person',
            'username'          => 'piiperson' . random_int(1000, 9999),
            'email'             => 'pii.person@example.test',
            'phone'             => '+15550001111',
            'address'           => '1 Secret Street',
            'password'          => 'PlainPassw0rd!x',
            'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
            'status'            => 'active',
            'country'           => 'XX',
        ]);
        $user->update(['status' => 'suspended', 'phone' => '+15550002222', 'two_factor_secret' => 'KRSXG5CTMVRXEZLU', 'password' => 'AnotherPassw0rd!y']);

        $this->assertGreaterThan(0, Activity::where('subject_type', User::class)->where('subject_id', $user->id)->count(), 'status change is still logged');

        $stored = $this->loggedJson(User::class, $user->id);
        $this->assertStringContainsString('suspended', $stored);
        foreach (['PlainPassw0rd', 'AnotherPassw0rd', 'JBSWY3DPEHPK3PXP', 'KRSXG5CTMVRXEZLU', '+1555000', 'Secret Street', 'pii.person@example.test', 'Pii Person', $user->password] as $needle) {
            $this->assertStringNotContainsString($needle, $stored);
        }
        $this->assertStringNotContainsString('two_factor_secret', $stored);
    }

    public function test_h8_withdraw_and_deposit_logs_have_no_address_details_or_notes(): void // AT-H8-02
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();

        $w = WithdrawRequest::create([
            'reference' => 'WD-' . Str::upper(Str::random(12)), 'user_id' => $user->id, 'currency_id' => $usdt->id,
            'amount' => '10', 'fee_amount' => '0', 'net_amount' => '10',
            'withdrawal_address' => 'TSecretWithdrawAddr000000000000000X',
            'withdrawal_details' => ['iban' => 'GB00SECRETIBAN'],
            'note' => 'customer note secret', 'status' => 'pending',
        ]);
        $w->update(['status' => 'approved', 'admin_notes' => 'admin secret note', 'note' => 'changed secret note']);

        $d = $this->makeDeposit($user, $usdt);
        $d->update(['note' => 'deposit secret note', 'proof_document' => 'proofs/secret.png', 'admin_notes' => 'dep admin secret', 'status' => 'confirmed']);

        $wl = $this->loggedJson(WithdrawRequest::class, $w->id);
        $dl = $this->loggedJson(DepositRequest::class, $d->id);

        $this->assertStringContainsString('approved', $wl);
        $this->assertStringContainsString('confirmed', $dl);
        foreach (['TSecretWithdrawAddr', 'GB00SECRETIBAN', 'secret note', 'withdrawal_address', 'withdrawal_details'] as $needle) {
            $this->assertStringNotContainsString($needle, $wl);
        }
        foreach (['secret note', 'proofs/secret.png', 'dep admin secret'] as $needle) {
            $this->assertStringNotContainsString($needle, $dl);
        }
    }

    public function test_h8_read_endpoint_masks_credentials_and_addresses_in_existing_rows(): void // AT-H8-03
    {
        $admin = $this->makeAdmin();
        activity()->causedBy($admin)->withProperties([
            'password'  => 'hunter2hunter2',
            'nested'    => ['two_factor_secret' => 'JBSWY3DPEHPK3PXP', 'api_key' => 'k-123'],
            'dest'      => '0x52908400098527886E0F7030069857D2E4169EE7',
            'tron'      => 'TJRyWwFs9wTFGZg3JbrVriFbNfCug5tDeC',
            'ip'        => '203.0.113.9',
            'amount'    => '5',
        ])->log('legacy row');

        $json = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/activity-logs')->assertOk();
        $row = collect($json->json('data'))->firstWhere('description', 'legacy row');

        $this->assertNotNull($row, 'existing consumers still receive description/properties');
        $p = $row['properties'];
        $this->assertSame('[REDACTED]', $p['password']);
        $this->assertSame('[REDACTED]', $p['nested']['two_factor_secret']);
        $this->assertSame('[REDACTED]', $p['nested']['api_key']);
        $this->assertSame('[REDACTED]', $p['dest']);
        $this->assertSame('[REDACTED]', $p['tron']);
        $this->assertSame('203.0.113.9', $p['ip']);
        $this->assertSame('5', $p['amount']);
        $this->assertArrayHasKey('causer', $row);
        $this->assertArrayHasKey('subject_type', $row);
    }

    // ── H9 ────────────────────────────────────────────────────────────────────

    private function fakePublisher(array $opts = []): FakeOutboxPublisher
    {
        $fake = new FakeOutboxPublisher();
        foreach ($opts as $k => $v) {
            $fake->$k = $v;
        }
        $this->app->instance(OutboxPublisherService::class, $fake);

        return $fake;
    }

    private function outbox(string $type = 'test.event', int $attempts = 0): OutboxEvent
    {
        $id = (string) Str::uuid();

        return OutboxEvent::create([
            'event_id' => $id, 'event_type' => $type,
            'payload'  => ['event_id' => $id, 'event_type' => $type],
            'attempts' => $attempts,
        ]);
    }

    private function relay(): int
    {
        return $this->artisan('app:publish-outbox-events')->run();
    }

    public function test_h9_success_marks_published_without_consuming_an_attempt(): void // AT-H9-02
    {
        OutboxEvent::query()->delete();
        $e1 = $this->outbox();
        $e2 = $this->outbox();
        $fake = $this->fakePublisher();

        $this->assertSame(0, $this->relay());

        $this->assertNotNull($e1->fresh()->published_at);
        $this->assertNotNull($e2->fresh()->published_at);
        $this->assertSame(0, $e1->fresh()->attempts);
        $this->assertCount(2, $fake->published);
        // Both events must appear in published (order not guaranteed when created_at ties).
        $this->assertContains($e1->payload, $fake->published, 'e1 payload must appear in published list'); // payload contract unchanged
    }

    public function test_h9_failure_increments_attempts_and_records_error(): void // AT-H9-02
    {
        OutboxEvent::query()->delete();
        $e = $this->outbox();
        $this->fakePublisher(['failAll' => true]);

        $this->relay();

        $fresh = $e->fresh();
        $this->assertNull($fresh->published_at);
        $this->assertSame(1, $fresh->attempts);
        $this->assertSame('broker nack', $fresh->last_error);
    }

    public function test_h9_mixed_ack_nack_marks_only_acked_rows(): void // AT-H9-04
    {
        OutboxEvent::query()->delete();
        $good = $this->outbox('good.event');
        $bad = $this->outbox('bad.event');
        $good2 = $this->outbox('good.event');
        $fake = $this->fakePublisher(['nackTypes' => ['bad.event']]);

        $this->relay();

        $this->assertNotNull($good->fresh()->published_at);
        $this->assertNotNull($good2->fresh()->published_at);
        $this->assertNull($bad->fresh()->published_at);
        $this->assertSame(1, $bad->fresh()->attempts);
        $this->assertSame(0, $good->fresh()->attempts);
    }

    public function test_h9_second_run_does_not_republish_published_rows(): void // duplicate-publish guard
    {
        OutboxEvent::query()->delete();
        $this->outbox();
        $this->outbox();
        $fake = $this->fakePublisher();

        $this->relay();
        $this->relay();

        $this->assertCount(2, $fake->published);
    }

    public function test_h9_broker_down_consumes_no_attempt(): void
    {
        OutboxEvent::query()->delete();
        $e = $this->outbox();
        $this->fakePublisher(['connectFails' => true]);

        $this->assertSame(1, $this->relay());

        $this->assertSame(0, $e->fresh()->attempts);
        $this->assertNull($e->fresh()->published_at);
    }

    public function test_h9_selection_uses_skip_locked(): void // AT-H9-01 (lock request only; true 2-connection race needs FE-QA harness)
    {
        OutboxEvent::query()->delete();
        $this->outbox();
        $this->fakePublisher();

        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });
        $this->relay();

        $sel = collect($queries)->first(fn ($s) => str_contains($s, 'from "outbox_events"') && str_contains($s, 'published_at" is null') && str_contains($s, 'limit 100') && str_contains(strtolower($s), 'for update'));
        $this->assertNotNull($sel);
        $this->assertStringContainsString('for update skip locked', strtolower($sel));
    }

    public function test_h9_rows_at_cap_alert_once_and_stay_queryable(): void // AT-H9-03
    {
        OutboxEvent::query()->delete();
        Cache::flush();
        $dead = $this->outbox('dead.event', 5);
        $dead->update(['last_error' => 'boom']);
        $this->fakePublisher();

        $alert = \Mockery::mock(OperatorAlert::class);
        $alert->shouldReceive('critical')->once()->withArgs(function ($event, $ctx) use ($dead) {
            return $event === 'outbox.event_dead'
                && $ctx['event_id'] === $dead->event_id
                && ! array_key_exists('payload', $ctx);
        });
        $this->app->instance(OperatorAlert::class, $alert);

        $this->relay();
        $this->relay();

        $fresh = OutboxEvent::where('event_id', $dead->event_id)->first();
        $this->assertNotNull($fresh);
        $this->assertSame('boom', $fresh->last_error);
        $this->assertNull($fresh->published_at);
    }
}

/** In-memory stand-in for OutboxPublisherService. Never opens a socket. */
class FakeOutboxPublisher extends OutboxPublisherService
{
    public bool $connectFails = false;
    public bool $failAll = false;
    public array $nackTypes = [];
    public array $published = [];

    public function connect(): void
    {
        if ($this->connectFails) {
            throw new BrokerUnavailableException('fake broker down');
        }
    }

    public function publish(array $envelope): void
    {
        if ($this->failAll || in_array($envelope['event_type'] ?? '', $this->nackTypes, true)) {
            throw new \RuntimeException('broker nack');
        }
        $this->published[] = $envelope;
    }

    public function publishBatch(array $envelopes): void
    {
        foreach ($envelopes as $e) {
            if ($this->failAll || in_array($e['event_type'] ?? '', $this->nackTypes, true)) {
                throw new \RuntimeException('broker nack');
            }
        }
        foreach ($envelopes as $e) {
            $this->published[] = $e;
        }
    }

    public function disconnect(): void
    {
    }
}
