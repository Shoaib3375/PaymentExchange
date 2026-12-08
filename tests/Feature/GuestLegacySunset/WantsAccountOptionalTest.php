<?php

declare(strict_types=1);

namespace Tests\Feature\GuestLegacySunset;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\GuestExchange\GuestFlowHelpers;
use Tests\TestCase;

/**
 * wants_account is optional registration, never a mandatory guest-exchange requirement. It exists only on the legacy
 * endpoint; guest/orders has no equivalent and needs no registration. Characterization only: no behavior is changed.
 */
#[Group('guest-legacy-sunset')]
class WantsAccountOptionalTest extends TestCase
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

    public function test_legacy_endpoint_accepts_requests_with_wants_account_omitted_or_false(): void
    {
        [$give, $receive] = $this->makeStablecoins();
        $users = DB::table('users')->count();

        $this->legacyRequest($give, $receive)->assertStatus(201);
        $this->legacyRequest($give, $receive, ['wants_account' => false])->assertStatus(201);
        $this->legacyRequest($give, $receive, ['wants_account' => 'false'])->assertStatus(201);

        $this->assertSame($users, DB::table('users')->count(), 'No account is created unless explicitly requested.');
        $this->assertSame(3, DB::table('guest_exchanges')->where('wants_account', false)->count());
    }

    public function test_wants_account_is_not_a_validation_requirement(): void
    {
        [$give, $receive] = $this->makeStablecoins();
        $res = $this->legacyRequest($give, $receive, withDocument: false)->assertStatus(422);
        $this->assertArrayNotHasKey('wants_account', $res->json('errors') ?? []);
    }

    public function test_guest_orders_has_no_registration_or_account_requirement_and_ignores_wants_account(): void
    {
        $this->liveProviders();
        $users = DB::table('users')->count();
        $q = $this->guestQuote('changenow');
        $res = $this->guestCreate($q['quote_id'], ['wants_account' => true, 'email' => 'x@example.com'])->assertStatus(201);
        $this->assertGuest();
        $this->assertSame($users, DB::table('users')->count(), 'guest/orders never creates an account (no wants_account replacement exists).');
        $this->assertNull(DB::table('orders')->where('uuid', $res->json('order_id'))->value('user_id'));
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
            'national_id_number' => 'ID-WANTS-1',
            'email' => 'guest-wants@example.com',
        ], $overrides);
        if ($withDocument) {
            $payload['id_document'] = UploadedFile::fake()->create('id.pdf', 10, 'application/pdf');
        }

        return $this->post('/api/v1/guest/exchange', $payload, ['Accept' => 'application/json']);
    }
}
