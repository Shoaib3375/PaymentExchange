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
 * Contract for the GET /api/v1/exchange-requests ?status= filter once reinstated.
 *
 * The filter (commit 354b8da) was reverted from ExchangeRequestController pending the owner's
 * Guest Exchange verification. These tests encode what it must satisfy; remove the skip in
 * setUp() only when the owner approves reinstating the filter.
 */
class ExchangeRequestStatusFilterGuestLinkedTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/exchange-requests';

    private Currency $from;

    private Currency $to;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markTestSkipped('Server-side ?status= filter is reverted pending the owner\'s Guest Exchange verification (commit 354b8da). Activate when the owner approves reinstating it.');
    }

    private function seedCurrencies(): void
    {
        $this->from = Currency::factory()->create(['code' => 'EXA']);
        $this->to = Currency::factory()->create(['code' => 'EXB']);
    }

    private function make(?User $user, string $status, string $ref, bool $guest = false): ExchangeRequest
    {
        $guestId = null;
        if ($guest) {
            // Legacy guest_exchanges columns are NOT NULL; values here only satisfy the schema and do not
            // imply guests must register, pass KYC or upload documents (GUEST_EXCHANGE_PRODUCT_REQUIREMENT.md).
            $guestId = GuestExchange::create([
                'reference' => 'G-'.$ref,
                'give_currency_id' => $this->from->id,
                'receive_currency_id' => $this->to->id,
                'amount' => '10.00000000',
                'receiving_address' => '0xAddress',
                'receiving_account_name' => 'Guest Account',
                'full_name' => 'Guest Person',
                'national_id_number' => '1234567890',
                'id_document_path' => 'doc.jpg',
                'email' => $ref.'@example.test',
                'wants_account' => $user !== null,
                'temp_password_hash' => 'hash',
                'password_reset_deadline' => now()->addHours(12),
                'converted_user_id' => $user?->id,
                'status' => 'pending_payment',
            ])->id;
        }
        $req = ExchangeRequest::create([
            'reference' => $ref,
            'user_id' => $user?->id ?? $this->makeUser()->id,
            'type' => 'buy',
            'from_currency_id' => $this->from->id,
            'to_currency_id' => $this->to->id,
            'amount' => '10.00000000',
            'rate' => '1.00000000',
            'fee' => '0.00000000',
            'receive_amount' => '10.00000000',
            'status' => $status,
        ]);
        $req->forceFill(['guest_exchange_id' => $guestId, 'user_id' => $user?->id])->save();

        return $req;
    }

    private function refs(User $user, string $query): array
    {
        $res = $this->actingAs($user, 'sanctum')->getJson(self::URL.$query)->assertOk();
        $refs = array_column($res->json('data'), 'reference');
        sort($refs);

        return $refs;
    }

    public function test_filter_is_case_insensitive_allow_list(): void
    {
        $this->seedCurrencies();
        $user = $this->makeUser();
        foreach (['pending', 'approved', 'completed', 'rejected'] as $s) {
            $this->make($user, $s, 'EX-'.$s);
        }
        foreach (['pending', 'approved', 'completed', 'rejected'] as $s) {
            $this->assertSame(['EX-'.$s], $this->refs($user, '?status='.$s));
            $this->assertSame(['EX-'.$s], $this->refs($user, '?status='.strtoupper($s)));
        }
        $this->assertCount(4, $this->refs($user, '?status=bogus'));
    }

    public function test_guest_linked_rows_are_filterable_by_status(): void
    {
        $this->seedCurrencies();
        $user = $this->makeUser();
        $this->make($user, 'pending', 'EX-GL-P', true);
        $this->make($user, 'completed', 'EX-GL-C', true);
        $this->make($user, 'pending', 'EX-PLAIN-P');
        $this->assertSame(['EX-GL-P', 'EX-PLAIN-P'], $this->refs($user, '?status=pending'));
        $this->assertSame(['EX-GL-C'], $this->refs($user, '?status=Completed'));
    }

    public function test_filter_never_returns_other_users_or_null_user_rows(): void
    {
        $this->seedCurrencies();
        $user = $this->makeUser();
        $other = $this->makeUser();
        $this->make($user, 'pending', 'EX-MINE');
        $this->make($other, 'pending', 'EX-OTHER');
        $this->make($other, 'pending', 'EX-OTHER-GL', true);
        $this->make(null, 'pending', 'EX-NULL-GL', true);
        $this->assertSame(['EX-MINE'], $this->refs($user, '?status=pending'));
    }

    public function test_filtered_guest_linked_rows_do_not_leak_guest_fields(): void
    {
        $this->seedCurrencies();
        $user = $this->makeUser();
        $this->make($user, 'pending', 'EX-GL-1', true);
        $body = $this->actingAs($user, 'sanctum')->getJson(self::URL.'?status=pending')->assertOk()->getContent();
        $this->assertArrayNotHasKey('guest_exchange', json_decode($body, true)['data'][0]);
        foreach (['Guest Person', '1234567890', 'doc.jpg', '0xAddress', 'temp_password_hash'] as $needle) {
            $this->assertStringNotContainsString($needle, $body);
        }
    }
}
