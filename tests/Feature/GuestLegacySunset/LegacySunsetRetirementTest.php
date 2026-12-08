<?php

declare(strict_types=1);

namespace Tests\Feature\GuestLegacySunset;

use App\Http\Middleware\DeprecateLegacyGuestExchange;
use App\Services\IdentityDocuments\LegacyExchangeSunsetReadiness;
use App\Services\IdentityDocuments\LegacyIdentityDocumentCrypto;
use App\Services\IdentityDocuments\LegacyIdentityDocumentStore;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\GuestExchange\GuestFlowHelpers;
use Tests\TestCase;

/**
 * Sign-off C: optional automatic retirement after the sunset date, and the read-only readiness gate.
 * Defaults are unchanged: nothing retires unless the owner flips a flag.
 */
#[Group('guest-legacy-sunset')]
class LegacySunsetRetirementTest extends TestCase
{
    use GuestFlowHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuestFlow();
        Storage::fake('local');
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_flag_false_leaves_the_endpoint_unchanged_even_after_the_sunset_date(): void
    {
        config(['fintech.guest.legacy_exchange.sunset_at' => '2027-03-08T00:00:00Z', 'fintech.guest.legacy_exchange.retire_after_sunset' => false]);
        Carbon::setTestNow('2028-01-01T00:00:00Z');
        [$give, $receive] = $this->makeStablecoins();
        $this->legacyRequest($give, $receive)->assertStatus(201);
    }

    public function test_flag_true_before_the_sunset_date_leaves_the_endpoint_unchanged(): void
    {
        config(['fintech.guest.legacy_exchange.sunset_at' => '2027-03-08T00:00:00Z', 'fintech.guest.legacy_exchange.retire_after_sunset' => true]);
        Carbon::setTestNow('2027-03-07T23:59:59Z');
        [$give, $receive] = $this->makeStablecoins();
        $this->legacyRequest($give, $receive)->assertStatus(201);
        $this->legacyRequest($give, $receive, withDocument: false)->assertStatus(422);
    }

    public function test_flag_true_after_the_sunset_date_answers_410_exactly_like_the_switch_off_path(): void
    {
        [$give, $receive] = $this->makeStablecoins();

        config(['fintech.guest.legacy_exchange.enabled' => false]);
        $switchOff = $this->legacyRequest($give, $receive)->assertStatus(410);
        $expectedBody = $switchOff->json();

        config(['fintech.guest.legacy_exchange.enabled' => true, 'fintech.guest.legacy_exchange.sunset_at' => '2027-03-08T00:00:00Z', 'fintech.guest.legacy_exchange.retire_after_sunset' => true]);
        Carbon::setTestNow('2027-03-08T00:00:00Z');
        $before = $this->countTables(['guest_exchanges', 'exchange_requests', 'users', 'kyc_documents']);

        $res = $this->legacyRequest($give, $receive)->assertStatus(410)
            ->assertJsonPath('code', DeprecateLegacyGuestExchange::ERROR_CODE)
            ->assertJsonPath('successor', '/api/v1/guest/orders');
        $this->assertSame($expectedBody, $res->json());
        $res->assertHeader('Deprecation', 'true');
        // Invalid bodies are also 410 (before validation); nothing is stored.
        $this->legacyRequest($give, $receive, withDocument: false)->assertStatus(410);
        $this->assertSame($before, $this->countTables(['guest_exchanges', 'exchange_requests', 'users', 'kyc_documents']));
        $this->assertSame([], Storage::disk('local')->allFiles('guest-kyc'));
    }

    public function test_flag_true_without_a_usable_sunset_date_never_retires(): void
    {
        config(['fintech.guest.legacy_exchange.retire_after_sunset' => true]);
        [$give, $receive] = $this->makeStablecoins();
        foreach ([null, '', 'not a date'] as $value) {
            config(['fintech.guest.legacy_exchange.sunset_at' => $value]);
            $this->legacyRequest($give, $receive)->assertStatus(201);
        }
    }

    public function test_read_and_proof_routes_keep_working_after_automatic_retirement(): void
    {
        [$give, $receive] = $this->makeStablecoins();
        $reference = $this->legacyRequest($give, $receive)->assertStatus(201)->json('data.reference');

        config(['fintech.guest.legacy_exchange.sunset_at' => '2027-03-08T00:00:00Z', 'fintech.guest.legacy_exchange.retire_after_sunset' => true]);
        Carbon::setTestNow('2027-06-01T00:00:00Z');
        $this->flushHeaders();
        $this->getJson("/api/v1/guest/exchange/{$reference}")->assertOk()->assertJsonPath('data.reference', $reference);
        $this->post("/api/v1/guest/exchange/{$reference}/proof", [
            'payment_proof' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk();
    }

    public function test_guest_orders_are_unaffected_in_every_configuration(): void
    {
        $this->liveProviders();
        foreach ([[true, false], [true, true], [false, true]] as [$enabled, $after]) {
            config([
                'fintech.guest.legacy_exchange.enabled' => $enabled,
                'fintech.guest.legacy_exchange.retire_after_sunset' => $after,
                'fintech.guest.legacy_exchange.sunset_at' => '2027-03-08T00:00:00Z',
            ]);
            Carbon::setTestNow('2028-01-01T00:00:00Z');
            $q = $this->guestQuote('changenow');
            $res = $this->guestCreate($q['quote_id'])->assertStatus(201)->assertJsonPath('is_guest', true);
            $this->assertFalse($res->headers->has('Deprecation'));
        }
    }

    public function test_default_sunset_adds_only_the_header(): void
    {
        [$give, $receive] = $this->makeStablecoins();
        $this->legacyRequest($give, $receive)->assertStatus(201)->assertHeader('Sunset', 'Mon, 08 Mar 2027 00:00:00 GMT');
    }

    public function test_retired_responses_are_logged_without_pii(): void
    {
        config(['fintech.guest.legacy_exchange.sunset_at' => '2027-03-08T00:00:00Z', 'fintech.guest.legacy_exchange.retire_after_sunset' => true]);
        Carbon::setTestNow('2027-03-09T00:00:00Z');
        Log::spy();
        Cache::forget(DeprecateLegacyGuestExchange::COUNTER_KEY);
        [$give, $receive] = $this->makeStablecoins();
        $this->legacyRequest($give, $receive, ['full_name' => 'Zed Unique Person', 'national_id_number' => 'NID-PII-PROBE'])->assertStatus(410);
        Log::shouldHaveReceived('info')->withArgs(function ($m, $c = []) {
            $this->assertSame('guest.legacy_exchange.create', $m);
            $this->assertSame(410, $c['status']);
            $this->assertStringNotContainsString('Zed Unique Person', json_encode($c));
            $this->assertStringNotContainsString('NID-PII-PROBE', json_encode($c));

            return true;
        })->once();
        $this->assertSame(1, (int) Cache::get(DeprecateLegacyGuestExchange::COUNTER_KEY));
    }

    // ── readiness gate ───────────────────────────────────────────────────────

    public function test_readiness_reports_needs_owner_and_exits_1_by_default(): void
    {
        $this->artisan('fintech:guest-legacy-exchange-readiness')
            ->expectsOutputToContain('GUEST_LEGACY_EXCHANGE_ENABLED=true')
            ->expectsOutputToContain('GUEST_LEGACY_EXCHANGE_RETIRE_AFTER_SUNSET=false')
            ->expectsOutputToContain('NOT READY')
            ->assertExitCode(1);
    }

    public function test_readiness_statuses_for_owner_inputs(): void
    {
        $r = app(LegacyExchangeSunsetReadiness::class);
        $by = fn () => collect($r->checks())->keyBy('key');

        $c = $by();
        $this->assertSame('PASS', $c['sunset_date']['status']);
        $this->assertSame('NEEDS_OWNER', $c['usage_evidence']['status']);
        $this->assertSame('NEEDS_OWNER', $c['external_consumer_notification']['status']);
        $this->assertSame('NEEDS_OWNER', $c['retention_decision']['status']);
        $this->assertSame('NEEDS_OWNER', $c['wants_account_decision']['status']);

        config([
            'fintech.guest.legacy_exchange.readiness.consumer_notification_ref' => 'TICKET-1',
            'fintech.guest.legacy_exchange.readiness.wants_account_decision_ref' => 'TICKET-2',
            'fintech.guest.identity_documents.retention_days' => 100,
            'fintech.guest.legacy_exchange.sunset_at' => '2000-01-01T00:00:00Z',
        ]);
        $c = $by();
        $this->assertSame('PASS', $c['external_consumer_notification']['status']);
        $this->assertSame('PASS', $c['wants_account_decision']['status']);
        $this->assertSame('PASS', $c['retention_decision']['status']);
        $this->assertSame('FAIL', $c['sunset_date']['status']);
    }

    public function test_usage_evidence_counts_log_hits_in_the_window_and_fails_on_production_hits(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'lg');
        file_put_contents($log, '['.now()->subDay()->format('Y-m-d H:i:s').'] testing.INFO: guest.legacy_exchange.create {"status":201}'."\n"
            .'['.now()->subDays(90)->format('Y-m-d H:i:s').'] testing.INFO: guest.legacy_exchange.create {"status":201}'."\n");
        try {
            $r = new LegacyExchangeSunsetReadiness(app(LegacyIdentityDocumentStore::class), app(LegacyIdentityDocumentCrypto::class), null, [$log]);
            $row = collect($r->checks())->firstWhere('key', 'usage_evidence');
            $this->assertSame('NEEDS_OWNER', $row['status']);
            $this->assertStringContainsString('(newest 64 MB of each log file): 1', $row['detail']);

            config(['fintech.guest.legacy_exchange.readiness.production_log_path' => $log]);
            $row = collect($r->checks())->firstWhere('key', 'usage_evidence');
            $this->assertSame('FAIL', $row['status']);

            file_put_contents($log, "nothing relevant\n");
            $row = collect($r->checks())->firstWhere('key', 'usage_evidence');
            $this->assertSame('PASS', $row['status']);
        } finally {
            @unlink($log);
        }
    }

    public function test_internal_consumer_check_ignores_comments_tests_and_admin_read_side(): void
    {
        $dir = sys_get_temp_dir().'/fe-'.uniqid();
        mkdir($dir.'/app/(admin)', 0777, true);
        mkdir($dir.'/__tests__', 0777, true);
        file_put_contents($dir.'/app/(admin)/page.tsx', "const x = row.id_document_url;\n");
        file_put_contents($dir.'/__tests__/a.test.tsx', "post('guest/exchange')\n");
        file_put_contents($dir.'/app/ok.ts', "// post('guest/exchange') mentioned in a comment\nconst y = 1;\n");
        try {
            $mk = fn () => new LegacyExchangeSunsetReadiness(app(LegacyIdentityDocumentStore::class), app(LegacyIdentityDocumentCrypto::class), $dir);
            $row = collect($mk()->checks())->firstWhere('key', 'internal_consumers');
            $this->assertSame('PASS', $row['status'], $row['detail']);

            file_put_contents($dir.'/app/bad.ts', "api.post('guest/exchange', body);\n");
            $row = collect($mk()->checks())->firstWhere('key', 'internal_consumers');
            $this->assertSame('FAIL', $row['status']);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_readiness_is_read_only(): void
    {
        $before = DB::table('guest_exchanges')->count();
        $this->artisan('fintech:guest-legacy-exchange-readiness');
        $this->assertSame($before, DB::table('guest_exchanges')->count());
        $this->assertTrue(config('fintech.guest.legacy_exchange.enabled'));
        $this->assertFalse(config('fintech.guest.legacy_exchange.retire_after_sunset'));
    }

    private function legacyRequest($give, $receive, array $overrides = [], bool $withDocument = true)
    {
        $this->flushHeaders();
        $payload = array_merge([
            'give_currency_id' => $give->id,
            'receive_currency_id' => $receive->id,
            'amount' => '100',
            'receiving_address' => self::GUEST_DEST,
            'receiving_account_name' => 'Guest Receiver',
            'full_name' => 'Guest Person',
            'national_id_number' => 'ID-SUNSET-1',
            'email' => 'guest-sunset@example.com',
        ], $overrides);
        if ($withDocument) {
            $payload['id_document'] = UploadedFile::fake()->create('id.pdf', 10, 'application/pdf');
        }

        return $this->post('/api/v1/guest/exchange', $payload, ['Accept' => 'application/json']);
    }
}
