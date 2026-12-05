<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\ExchangeRequest;
use App\Models\GuestExchange;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GET /api/v1/exchange-requests characterization (server-side ?status= filter reverted from 354b8da
 * pending owner verification of Guest Exchange impact; see ExchangeRequestStatusFilterGuestLinkedTest).
 */
class ExchangeRequestIndexTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/exchange-requests';

    private Currency $from;
    private Currency $to;

    protected function setUp(): void
    {
        parent::setUp();
        $this->from = Currency::factory()->create(['code' => 'EXA']);
        $this->to = Currency::factory()->create(['code' => 'EXB']);
    }

    private function makeRequest(User $user, string $status, string $ref): ExchangeRequest
    {
        return ExchangeRequest::create([
            'reference' => $ref,
            'user_id' => $user->id,
            'type' => 'buy',
            'from_currency_id' => $this->from->id,
            'to_currency_id' => $this->to->id,
            'amount' => '10.00000000',
            'rate' => '1.00000000',
            'fee' => '0.00000000',
            'receive_amount' => '10.00000000',
            'status' => $status,
        ]);
    }

    public function test_requires_authentication(): void
    {
        $this->getJson(self::URL)->assertStatus(401);
    }

    public function test_returns_only_own_requests_with_lowercase_status(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser();
        $this->makeRequest($user, 'pending', 'EX-MINE-1');
        $this->makeRequest($other, 'pending', 'EX-OTHER-1');

        $res = $this->actingAs($user, 'sanctum')->getJson(self::URL)->assertOk();

        $this->assertCount(1, $res->json('data'));
        $this->assertSame('EX-MINE-1', $res->json('data.0.reference'));
        $this->assertSame('pending', $res->json('data.0.status'));
    }

    private function makeGuestLinked(?User $user, string $status, string $ref): ExchangeRequest
    {
        // Legacy guest_exchanges columns are NOT NULL; values here only satisfy the schema and do not
        // imply guests must register, pass KYC or upload documents (GUEST_EXCHANGE_PRODUCT_REQUIREMENT.md).
        $guest = GuestExchange::create([
            'reference' => 'G-' . $ref,
            'give_currency_id' => $this->from->id,
            'receive_currency_id' => $this->to->id,
            'amount' => '10.00000000',
            'receiving_address' => '0xAddress',
            'receiving_account_name' => 'Guest Account',
            'full_name' => 'Guest Person',
            'national_id_number' => '1234567890',
            'id_document_path' => 'doc.jpg',
            'email' => $ref . '@example.test',
            'wants_account' => $user !== null,
            'temp_password_hash' => 'hash',
            'password_reset_deadline' => now()->addHours(12),
            'converted_user_id' => $user?->id,
            'status' => 'pending_payment',
        ]);

        $req = $this->makeRequest($user ?? $this->makeUser(), $status, $ref);
        $req->forceFill(['guest_exchange_id' => $guest->id, 'user_id' => $user?->id])->save();

        return $req;
    }

    public function test_guest_linked_row_converted_to_account_is_returned_to_its_owner(): void
    {
        $user = $this->makeUser();
        $this->makeGuestLinked($user, 'pending', 'EX-GL-1');

        $res = $this->actingAs($user, 'sanctum')->getJson(self::URL)->assertOk();

        $this->assertSame(['EX-GL-1'], array_column($res->json('data'), 'reference'));
        $this->assertArrayNotHasKey('guest_exchange', $res->json('data.0'));
    }

    public function test_null_user_guest_rows_are_never_returned(): void
    {
        $user = $this->makeUser();
        $this->makeGuestLinked(null, 'pending', 'EX-GL-NULL');
        $this->makeRequest($user, 'pending', 'EX-MINE-1');

        $res = $this->actingAs($user, 'sanctum')->getJson(self::URL)->assertOk();

        $this->assertSame(['EX-MINE-1'], array_column($res->json('data'), 'reference'));
    }

    public function test_status_query_is_currently_ignored_and_never_errors(): void
    {
        $user = $this->makeUser();
        $this->makeRequest($user, 'pending', 'EX-P-1');
        $this->makeRequest($user, 'completed', 'EX-C-1');

        foreach (['pending', 'Pending', 'bogus', '', 'a[]=1'] as $q) {
            $res = $this->actingAs($user, 'sanctum')->getJson(self::URL . '?status=' . $q)->assertOk();
            $this->assertCount(2, $res->json('data'), "status={$q}");
        }
    }
}