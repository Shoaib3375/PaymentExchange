<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\ExchangeRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** GET /api/v1/exchange-requests: status values are lowercase and filterable. */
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

    public function test_status_filter_is_applied_and_case_insensitive(): void
    {
        $user = $this->makeUser();
        $this->makeRequest($user, 'pending', 'EX-P-1');
        $this->makeRequest($user, 'completed', 'EX-C-1');

        foreach (['pending', 'Pending'] as $q) {
            $res = $this->actingAs($user, 'sanctum')->getJson(self::URL . '?status=' . $q)->assertOk();
            $this->assertSame(['EX-P-1'], array_column($res->json('data'), 'reference'));
        }
    }

    public function test_unknown_status_value_is_ignored(): void
    {
        $user = $this->makeUser();
        $this->makeRequest($user, 'pending', 'EX-P-1');
        $this->makeRequest($user, 'completed', 'EX-C-1');

        $res = $this->actingAs($user, 'sanctum')->getJson(self::URL . '?status=bogus')->assertOk();

        $this->assertCount(2, $res->json('data'));
    }
}
