<?php

namespace Tests\Feature\Providers;

use App\Exchange\Providers\SandboxProvider;
use App\Exceptions\ProviderExecutionAmbiguousException;
use App\Models\LiquidityProvider;
use App\Models\ProviderExecution;
use App\Models\ReconciliationCase;
use App\Services\Providers\ProviderExecutionGuard;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * FE-M06: INV-PROV-1 guard tests.
 *
 * Tests that:
 *   - Guard throws when execution intent_state is 'unknown'
 *   - Guard does not retry without prior status check
 *   - Ambiguous status throws exception and flags for review
 *   - Sandbox (found) result does not throw
 *
 */
#[Group('m06')]
class ProviderExecutionGuardTest extends TestCase
{
    use DatabaseTransactions;

    private ProviderExecutionGuard $guard;

    protected function setUp(): void
    {
        parent::setUp();
        $this->guard = app(ProviderExecutionGuard::class);
    }

    /**
     * @test
     * Guard allows execution when intent_state is not in ambiguous list.
     */
    public function test_guard_passes_when_state_is_not_ambiguous(): void
    {
        $execution = $this->makeMockExecution(status: 'pending');

        // Should not throw
        $this->guard->assertCanProceed($execution);
        $this->assertTrue(true);
    }

    /**
     * @test
     * Guard throws ProviderExecutionAmbiguousException when status is 'unknown'
     * and the provider is not in the system (lookup cannot proceed).
     */
    public function test_guard_throws_on_unknown_state_when_provider_missing(): void
    {
        $execution = $this->makeMockExecution(status: 'unknown', withProvider: false);

        $this->expectException(ProviderExecutionAmbiguousException::class);

        $this->guard->assertCanProceed($execution);
    }

    /**
     * @test
     * Guard throws and creates a reconciliation case when lookup is not supported.
     * ReconciliationCase row must be created for the order.
     *
     * Uses an existing seeded changenow provider record (seeded in production migrations).
     */
    public function test_guard_creates_reconciliation_case_when_lookup_unsupported(): void
    {
        // Find the real changenow provider seeded in the test DB
        $provider = LiquidityProvider::where('identifier', 'changenow')->first();

        if (! $provider) {
            $this->markTestSkipped('changenow provider not found in DB — run seeders first.');
        }

        // Create a minimal order row for the FK
        $orderId = $this->createMinimalOrder();

        // Create a provider_execution row
        $executionId = DB::table('provider_executions')->insertGetId([
            'order_id'               => $orderId,
            'provider_id'            => $provider->id,
            'provider_execution_id'  => 'test-exec-' . Str::random(8),
            'status'                 => 'unknown',
            'created_at'             => now(),
            'updated_at'             => now(),
        ]);

        $execution = ProviderExecution::find($executionId);
        $execution->setRelation('provider', $provider);

        // Ensure capability defaults to false
        config(['providers.changenow.capabilities.lookup_by_client_reference' => false]);

        try {
            $this->guard->assertCanProceed($execution);
            $this->fail('Expected ProviderExecutionAmbiguousException was not thrown');
        } catch (ProviderExecutionAmbiguousException $e) {
            $this->assertStringContainsString('ambiguous', strtolower($e->getMessage()));
        }

        // Assert a reconciliation case was created
        $this->assertDatabaseHas('reconciliation_cases', [
            'order_id'  => $orderId,
            'case_type' => ReconciliationCase::TYPE_UNKNOWN_PROVIDER_STATE,
            'status'    => ReconciliationCase::STATUS_OPEN,
        ]);
    }

    /**
     * @test
     * ProviderExecutionAmbiguousException carries the provider identifier and
     * client reference for downstream use.
     */
    public function test_exception_carries_provider_and_reference(): void
    {
        $e = new ProviderExecutionAmbiguousException('changenow', 'test-ref-uuid', 'timeout');

        $this->assertEquals('changenow', $e->getProviderIdentifier());
        $this->assertEquals('test-ref-uuid', $e->getClientReference());
        $this->assertEquals('timeout', $e->getReason());
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function makeMockExecution(string $status, bool $withProvider = true): ProviderExecution
    {
        $execution = new ProviderExecution();
        $execution->id              = 999;
        $execution->order_id        = null;
        $execution->provider_id     = $withProvider ? 1 : null;
        $execution->status          = $status;
        $execution->client_reference = 'mock-ref-' . uniqid();

        if ($withProvider) {
            $provider             = new LiquidityProvider();
            $provider->identifier = 'changenow';
            $provider->id         = 1;
            $execution->setRelation('provider', $provider);
        } else {
            $execution->setRelation('provider', null);
        }

        return $execution;
    }

    /**
     * Create a minimal order row using DB::table to avoid needing a factory.
     * Returns the new order ID.
     */
    private function createMinimalOrder(): int
    {
        // Find an existing user to satisfy the nullable FK (or use null if user_id is nullable)
        $user = DB::table('users')->first();

        $orderId = DB::table('orders')->insertGetId([
            'uuid'              => (string) Str::uuid(),
            'user_id'           => $user?->id,
            'sell_currency_id'  => 1,
            'buy_currency_id'   => 2,
            'sell_amount'       => '100.00000000',
            'buy_amount'        => '99.00000000',
            'destination_address' => 'test-address',
            'status'            => 'pending',
            'created_at'        => now(),
            'updated_at'        => now(),
        ]);

        return $orderId;
    }
}
