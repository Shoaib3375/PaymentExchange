<?php

declare(strict_types=1);

namespace Tests\Feature\GuestExchange;

use App\Http\Middleware\DeprecateLegacyGuestExchange;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Deprecation (not removal) of the legacy POST guest/exchange create endpoint.
 * Owner decision: docs/fintech/GUEST_LEGACY_EXCHANGE_RETIREMENT.md. guest/orders is canonical and untouched.
 */
#[Group('guest-exchange-regression')]
class GuestLegacyExchangeDeprecationTest extends TestCase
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

    // ── default behavior unchanged ───────────────────────────────────────────

    public function test_defaults_keep_the_legacy_endpoint_enabled_with_the_proposed_sunset_date(): void
    {
        // Sign-off C: the default sunset is the owner's PROPOSED date. It only adds the Sunset header.
        $this->assertTrue(config('fintech.guest.legacy_exchange.enabled'));
        $this->assertFalse(config('fintech.guest.legacy_exchange.retire_after_sunset'));
        $this->assertSame('2027-03-08T00:00:00Z', config('fintech.guest.legacy_exchange.sunset_at'));
    }

    public function test_default_still_returns_422_without_id_document(): void
    {
        [$give, $receive] = $this->makeStablecoins();

        $this->legacyRequest($give, $receive, withDocument: false)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['id_document']);
    }

    public function test_default_valid_legacy_request_still_creates_the_exchange(): void
    {
        [$give, $receive] = $this->makeStablecoins();

        $this->legacyRequest($give, $receive)->assertStatus(201)->assertJsonStructure(['data' => ['reference'], 'deposit_instructions']);

        $this->assertSame(1, DB::table('guest_exchanges')->count());
        $this->assertSame(1, DB::table('exchange_requests')->whereNotNull('guest_exchange_id')->count());
    }

    // ── headers ──────────────────────────────────────────────────────────────

    public function test_deprecation_and_link_headers_are_present_on_legacy_create_without_sunset(): void
    {
        // Sign-off C: sunset_at now has a default, so the 'not configured' semantics are tested by nulling it.
        config(['fintech.guest.legacy_exchange.sunset_at' => null]);
        [$give, $receive] = $this->makeStablecoins();

        $res = $this->legacyRequest($give, $receive)->assertStatus(201);

        $res->assertHeader('Deprecation', 'true');
        $res->assertHeader('Link', '</api/v1/guest/orders>; rel="successor-version"');
        $this->assertFalse($res->headers->has('Sunset'), 'Sunset only when configured.');
    }

    public function test_headers_are_also_present_on_validation_failures(): void
    {
        [$give, $receive] = $this->makeStablecoins();

        $res = $this->legacyRequest($give, $receive, withDocument: false)->assertStatus(422);
        $res->assertHeader('Deprecation', 'true');
    }

    public function test_sunset_header_is_an_http_date_only_when_configured(): void
    {
        config(['fintech.guest.legacy_exchange.sunset_at' => '2027-03-01T00:00:00Z']);
        [$give, $receive] = $this->makeStablecoins();

        $this->legacyRequest($give, $receive)->assertStatus(201)
            ->assertHeader('Sunset', 'Mon, 01 Mar 2027 00:00:00 GMT');
    }

    public function test_unparsable_sunset_value_never_breaks_the_endpoint(): void
    {
        config(['fintech.guest.legacy_exchange.sunset_at' => 'not a date at all']);
        [$give, $receive] = $this->makeStablecoins();

        $res = $this->legacyRequest($give, $receive)->assertStatus(201);
        $this->assertFalse($res->headers->has('Sunset'));
    }

    public function test_successor_link_points_at_a_real_registered_route(): void
    {
        $found = false;
        foreach (app('router')->getRoutes() as $route) {
            if ($route->uri() === 'api/v1/guest/orders' && in_array('POST', $route->methods(), true)) {
                $found = true;
            }
        }
        $this->assertTrue($found);
        $this->assertSame('/api/v1/guest/orders', DeprecateLegacyGuestExchange::SUCCESSOR_PATH);
    }

    public function test_deprecation_headers_are_absent_on_guest_orders(): void
    {
        $this->liveProviders();
        $q = $this->guestQuote('changenow');

        $res = $this->guestCreate($q['quote_id'])->assertStatus(201);

        $this->assertFalse($res->headers->has('Deprecation'));
        $this->assertFalse($res->headers->has('Sunset'));
        $this->assertStringNotContainsString('successor-version', (string) $res->headers->get('Link'));
    }

    public function test_only_the_legacy_create_route_carries_the_deprecation_middleware(): void
    {
        $with = [];
        foreach (app('router')->getRoutes() as $route) {
            if (in_array('guest.legacy.deprecated', array_map('strval', $route->gatherMiddleware()), true)) {
                $with[] = implode('|', $route->methods()).' '.$route->uri();
            }
        }
        $this->assertSame(['POST api/v1/guest/exchange'], $with);
    }

    // ── usage logging ────────────────────────────────────────────────────────

    public function test_usage_is_logged_without_pii_and_counted(): void
    {
        Log::spy();
        Cache::forget(DeprecateLegacyGuestExchange::COUNTER_KEY);
        [$give, $receive] = $this->makeStablecoins();

        $this->legacyRequest($give, $receive, ['full_name' => 'Zed Unique Person', 'email' => 'pii-probe@example.com', 'national_id_number' => 'NID-PII-PROBE'])
            ->assertStatus(201);

        Log::shouldHaveReceived('info')->withArgs(function ($message, $context = []) {
            if ($message !== 'guest.legacy_exchange.create') {
                return false;
            }
            $this->assertSame(['route', 'status', 'switch_enabled', 'client_family', 'origin_host', 'request_id'], array_keys($context));
            $this->assertSame(201, $context['status']);
            $json = json_encode($context);
            foreach (['Zed Unique Person', 'pii-probe@example.com', 'NID-PII-PROBE', 'id.pdf', 'Guest Receiver'] as $pii) {
                $this->assertStringNotContainsString($pii, $json);
            }

            return true;
        })->once();

        $this->assertSame(1, (int) Cache::get(DeprecateLegacyGuestExchange::COUNTER_KEY));
    }

    // ── retirement switch off ────────────────────────────────────────────────

    public function test_switch_off_returns_410_before_validation_and_stores_nothing(): void
    {
        config(['fintech.guest.legacy_exchange.enabled' => false]);
        [$give, $receive] = $this->makeStablecoins();
        $before = $this->countTables(['guest_exchanges', 'exchange_requests', 'users', 'kyc_documents']);

        $res = $this->legacyRequest($give, $receive)->assertStatus(410)
            ->assertJsonPath('code', 'GUEST_LEGACY_EXCHANGE_RETIRED')
            ->assertJsonPath('successor', '/api/v1/guest/orders');
        $res->assertHeader('Deprecation', 'true');
        $res->assertHeader('Link', '</api/v1/guest/orders>; rel="successor-version"');

        // An invalid body is also 410 (not 422): the switch runs before validation.
        $this->legacyRequest($give, $receive, withDocument: false)->assertStatus(410);

        $this->assertSame($before, $this->countTables(['guest_exchanges', 'exchange_requests', 'users', 'kyc_documents']));
        $this->assertSame([], Storage::disk('local')->allFiles('guest-kyc'));
        $this->assertSame([], Storage::disk('local')->allFiles('guest-proofs'));
    }

    public function test_switch_off_is_logged_and_the_410_is_stable_for_a_missing_body(): void
    {
        config(['fintech.guest.legacy_exchange.enabled' => false]);
        Log::spy();

        $this->flushHeaders();
        $this->postJson('/api/v1/guest/exchange', [])->assertStatus(410);

        Log::shouldHaveReceived('info')->withArgs(
            fn ($m, $c = []) => $m === 'guest.legacy_exchange.create' && $c['status'] === 410 && $c['switch_enabled'] === false
        )->once();
    }

    public function test_read_routes_keep_working_for_existing_references_with_switch_off(): void
    {
        [$give, $receive] = $this->makeStablecoins();
        $reference = $this->legacyRequest($give, $receive)->assertStatus(201)->json('data.reference');

        config(['fintech.guest.legacy_exchange.enabled' => false]);

        $this->flushHeaders();
        $show = $this->getJson("/api/v1/guest/exchange/{$reference}")->assertOk()->assertJsonPath('data.reference', $reference);
        $this->assertFalse($show->headers->has('Deprecation'), 'Deprecation signalling is limited to the create route.');

        $this->post("/api/v1/guest/exchange/{$reference}/proof", [
            'payment_proof' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('status', 'under_review');
    }

    public function test_guest_orders_work_in_every_switch_configuration(): void
    {
        $this->liveProviders();

        foreach ([true, false] as $enabled) {
            config(['fintech.guest.legacy_exchange.enabled' => $enabled, 'fintech.guest.legacy_exchange.sunset_at' => $enabled ? null : '2027-03-01T00:00:00Z']);
            $q = $this->guestQuote('changenow');
            $res = $this->guestCreate($q['quote_id'])->assertStatus(201)->assertJsonPath('is_guest', true);
            $this->getJson("/api/v1/guest/orders/{$res->json('order_id')}", ['X-Guest-Token' => $res->json('guest_token')])->assertOk();
        }
    }

    public function test_no_authentication_or_kyc_is_introduced_on_any_guest_route(): void
    {
        $checked = 0;
        foreach (app('router')->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/guest/')) {
                continue;
            }
            $checked++;
            $mw = implode(',', array_map('strval', $route->gatherMiddleware()));
            $this->assertDoesNotMatchRegularExpression('/auth|kyc|verified|permission:|role:/i', $mw, "{$route->uri()}: {$mw}");
        }
        $this->assertGreaterThanOrEqual(6, $checked);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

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
            'national_id_number' => 'ID-DEPRECATION-1',
            'email' => 'guest-deprecation@example.com',
        ], $overrides);
        if ($withDocument) {
            $payload['id_document'] = UploadedFile::fake()->create('id.pdf', 10, 'application/pdf');
        }

        return $this->post('/api/v1/guest/exchange', $payload, ['Accept' => 'application/json']);
    }
}
