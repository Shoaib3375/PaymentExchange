<?php

declare(strict_types=1);

namespace Tests\Feature\GuestExchange;

use App\Models\Currency;
use App\Models\Order;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Guest Exchange is a protected feature (docs/fintech/GUEST_EXCHANGE_PRODUCT_REQUIREMENT.md).
 * Requirement 1/2: no mandatory registration, KYC onboarding or identity-document upload by default.
 */
#[Group('guest-exchange-regression')]
class GuestNoRegistrationNoKycTest extends TestCase
{
    use GuestFlowHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootGuestFlow();
    }

    public function test_live_guest_flow_succeeds_unauthenticated_without_kyc_or_account_fields(): void
    {
        $this->liveProviders();
        $before = $this->countTables(['users', 'kyc_documents', 'guest_exchanges']);

        $quote = $this->guestQuote('changenow');
        // The request body carries only the quote id and a destination address.
        $res = $this->guestCreate($quote['quote_id'])->assertStatus(201)
            ->assertJsonPath('is_guest', true)
            ->assertJsonPath('status', 'awaiting_deposit');

        $this->assertGuest(); // no session or token identity was used
        $order = Order::where('uuid', $res->json('order_id'))->firstOrFail();
        $this->assertNull($order->user_id);

        // The guest can follow the order with the per-order token alone.
        $this->getJson("/api/v1/guest/orders/{$res->json('order_id')}", ['X-Guest-Token' => $res->json('guest_token')])
            ->assertOk();

        $this->assertSame($before, $this->countTables(['users', 'kyc_documents', 'guest_exchanges']),
            'The live guest flow must not create users, KYC documents or legacy guest rows.');
    }

    public function test_live_guest_order_does_not_require_or_store_identity_fields(): void
    {
        $this->liveProviders();
        $q = $this->guestQuote('simpleswap');

        // Identity-style fields are neither required nor persisted by the live flow.
        $res = $this->guestCreate($q['quote_id'], ['full_name' => 'Ignored Name', 'national_id_number' => '123'])
            ->assertStatus(201);

        $row = (array) DB::table('orders')->where('uuid', $res->json('order_id'))->first();
        $this->assertStringNotContainsString('Ignored Name', json_encode($row));
        $this->assertSame(0, DB::table('kyc_documents')->count());
    }

    public function test_guest_user_row_is_created_only_when_guest_explicitly_asks_for_an_account(): void
    {
        Storage::fake('local');
        // The account path assigns the 'customer' role; the test DB is not seeded.
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        [$give, $receive] = $this->legacyPair();

        $usersBefore = DB::table('users')->count();
        $this->legacyRequest($give, $receive, ['wants_account' => false])->assertStatus(201);
        $this->assertSame($usersBefore, DB::table('users')->count(), 'No account without an explicit request.');
        $this->assertSame(0, DB::table('kyc_documents')->count());

        $this->legacyRequest($give, $receive, ['wants_account' => true, 'email' => 'wants-account@example.com'])
            ->assertStatus(201);
        $this->assertSame($usersBefore + 1, DB::table('users')->count(), 'Exactly one account on explicit request.');
        $this->assertDatabaseHas('users', ['email' => 'wants-account@example.com', 'status' => 'pending_activation']);
        $this->assertSame(0, DB::table('kyc_documents')->count(), 'The convert-to-account path creates no KYC document rows.');
    }

    /**
     * CHARACTERIZATION of the legacy document flow (not a policy statement). Today POST guest/exchange
     * REQUIRES an id_document. Whether that conflicts with the product requirement is an owner decision
     * (see .agents/tasks/fintech-m00/guest-regression-gaps.md). If this test fails, the legacy flow changed.
     */
    public function test_current_legacy_guest_exchange_requires_id_document_characterization(): void
    {
        Storage::fake('local');
        [$give, $receive] = $this->legacyPair();

        $this->legacyRequest($give, $receive, [], withDocument: false)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['id_document']);
    }

    public function test_legacy_guest_exchange_works_without_identity_document(): void
    {
        $this->markTestSkipped(
            'SUPERSEDED by the owner retirement decision: the legacy POST guest/exchange flow (full_name, '
            .'national_id_number, id_document) is being deprecated and retired, not made optional. guest/orders is '
            .'the canonical no-document, no-KYC guest path and is covered by '
            .'test_live_guest_flow_succeeds_unauthenticated_without_kyc_or_account_fields. '
            .'See docs/fintech/GUEST_LEGACY_EXCHANGE_RETIREMENT.md.'
        );
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** @return array{0: Currency, 1: Currency} */
    private function legacyPair(): array
    {
        [$usdt, $usdc] = $this->makeStablecoins();

        return [$usdt, $usdc];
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
            'national_id_number' => 'ID-REGRESSION-1',
            'email' => 'guest-legacy@example.com',
        ], $overrides);
        if ($withDocument) {
            $payload['id_document'] = UploadedFile::fake()->create('id.pdf', 10, 'application/pdf');
        }

        return $this->post('/api/v1/guest/exchange', $payload, ['Accept' => 'application/json']);
    }
}
