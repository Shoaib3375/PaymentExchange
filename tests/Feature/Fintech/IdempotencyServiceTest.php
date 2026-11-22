<?php

declare(strict_types=1);

namespace Tests\Feature\Fintech;

use App\Exceptions\Fintech\IdempotencyConflictException;
use App\Models\IdempotencyRequest;
use App\Services\Fintech\IdempotencyService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Feature tests for IdempotencyService — FE-M05.
 *
 * All tests use real DB connections with RefreshDatabase.
 * No floats. No real money operations. No PII.
 */
class IdempotencyServiceTest extends TestCase
{
    use RefreshDatabase;

    private IdempotencyService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(IdempotencyService::class);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    private function makeExpiresAt(): Carbon
    {
        return now()->addDays(7);
    }

    private function begin(
        string $key = 'test-key-1',
        string $fingerprint = 'aaaa1111aaaa1111aaaa1111aaaa1111aaaa1111aaaa1111aaaa1111aaaa1111',
        int    $actorId = 1,
        string $actorType = 'user',
        string $operationType = 'withdrawal',
        ?Carbon $expiresAt = null,
    ): array {
        return $this->service->begin(
            $actorId,
            $actorType,
            $operationType,
            $key,
            $fingerprint,
            $expiresAt ?? $this->makeExpiresAt(),
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 1
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * First begin() returns 'new'. After complete(), second begin() returns
     * 'completed' and returns the same record (same id).
     */
    public function test_duplicate_request_returns_stored_result(): void
    {
        $result1 = $this->begin();

        $this->assertSame('new', $result1['status']);
        $recordId = $result1['record']->id;

        $this->service->complete($recordId, 'withdrawal:1', ['status' => 'ok']);

        $result2 = $this->begin();

        $this->assertSame('completed', $result2['status']);
        $this->assertSame($recordId, $result2['record']->id);
        $this->assertSame(IdempotencyRequest::STATUS_COMPLETED, $result2['record']->status);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 2
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * While the first request is still PROCESSING (before complete()), a second
     * begin() with the same key returns 'concurrent_duplicate', and only ONE row
     * exists in the DB.
     */
    public function test_concurrent_duplicate_requests_only_one_processing_row(): void
    {
        // First begin() inserts the row (PROCESSING state).
        $result1 = $this->begin();
        $this->assertSame('new', $result1['status']);

        // Second begin() before complete() — same key, same fingerprint.
        // The unique constraint fires; service returns 'concurrent_duplicate'.
        $result2 = $this->begin();
        $this->assertSame('concurrent_duplicate', $result2['status']);

        // Only one row exists in the table for this key.
        $count = IdempotencyRequest::where('actor_id', 1)
            ->where('actor_type', 'user')
            ->where('operation_type', 'withdrawal')
            ->where('idempotency_key', 'test-key-1')
            ->where('status', IdempotencyRequest::STATUS_PROCESSING)
            ->count();

        $this->assertSame(1, $count);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 3
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * begin() with same key but a different fingerprint throws
     * IdempotencyConflictException.
     */
    public function test_same_key_different_fingerprint_throws_conflict_exception(): void
    {
        $this->begin(key: 'fp-conflict-key');

        $this->expectException(IdempotencyConflictException::class);

        // Different fingerprint — 64-char SHA-256 hex, all b's.
        $this->begin(
            key: 'fp-conflict-key',
            fingerprint: 'bbbb2222bbbb2222bbbb2222bbbb2222bbbb2222bbbb2222bbbb2222bbbb2222',
        );
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 4
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * After a TRANSIENT fail and after the backoff window has elapsed, begin()
     * returns 'replay'.
     */
    public function test_transient_error_replay_after_backoff(): void
    {
        $result = $this->begin(key: 'transient-key');
        $this->assertSame('new', $result['status']);

        $id = $result['record']->id;
        $this->service->fail($id, IdempotencyRequest::ERROR_TRANSIENT, 'upstream timeout');

        // Wind created_at back past the backoff window.
        $backoff = (int) config('fintech.idempotency.transient_backoff_seconds', 60);
        IdempotencyRequest::where('id', $id)->update([
            'created_at' => now()->subSeconds($backoff + 1),
        ]);

        $result2 = $this->begin(key: 'transient-key');
        $this->assertSame('replay', $result2['status']);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 5
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * After a PERMANENT fail, begin() throws IdempotencyConflictException.
     */
    public function test_permanent_error_no_replay(): void
    {
        $result = $this->begin(key: 'permanent-key');
        $this->assertSame('new', $result['status']);

        $this->service->fail($result['record']->id, IdempotencyRequest::ERROR_PERMANENT, 'validation error');

        $this->expectException(IdempotencyConflictException::class);
        $this->begin(key: 'permanent-key');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Test 6
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * An EXPIRED row is deleted and a fresh PROCESSING row is inserted when the
     * same key is re-submitted after expiry. Returns 'new'.
     */
    public function test_expired_key_treated_as_new(): void
    {
        // Insert with expires_at in the past.
        $expiresAt = now()->subDays(1);
        $result    = $this->begin(key: 'expired-key', expiresAt: $expiresAt);
        $firstId   = $result['record']->id;

        // Manually mark it EXPIRED as the sweep job would.
        IdempotencyRequest::where('id', $firstId)->update(['status' => IdempotencyRequest::STATUS_EXPIRED]);

        // Re-submit the same key.
        $result2 = $this->begin(key: 'expired-key');

        $this->assertSame('new', $result2['status']);

        // A fresh row must exist (old row was deleted).
        $this->assertNotSame($firstId, $result2['record']->id);
        $this->assertSame(IdempotencyRequest::STATUS_PROCESSING, $result2['record']->status);

        // The old row should be gone.
        $this->assertDatabaseMissing('idempotency_requests', ['id' => $firstId]);
    }
}
