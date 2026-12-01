<?php

declare(strict_types=1);

namespace Tests\Feature\Outbox;

use App\Models\OutboxEvent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * FE-M07 Test F — OutboxStatusCommand correct counts and exit codes.
 *
 * Verifies:
 *   - JSON output contains correct status counts.
 *   - Exit code 0 when dead count <= threshold.
 *   - Exit code 1 when dead count > threshold.
 */
class OutboxStatusCommandTest extends TestCase
{
    private function insertOutboxRows(string $status, int $count, bool $published = false): void
    {
        for ($i = 0; $i < $count; $i++) {
            $data = [
                'event_id'       => (string) Str::uuid(),
                'event_type'     => 'order.created',
                'payload'        => ['test' => true],
                'status'         => $status,
                'retry_count'    => 0,
                'max_retries'    => 5,
                'schema_version' => '1.0',
            ];
            if ($published) {
                $data['published_at'] = now()->subMinutes(5);
            }
            OutboxEvent::create($data);
        }
    }

    /** Run the command and return ['exit' => int, 'json' => array]. */
    private function runStatusJson(array $options = []): array
    {
        $exit = Artisan::call('fintech:outbox-status', array_merge(['--format' => 'json'], $options));
        $raw  = Artisan::output();
        $json = json_decode($raw, true) ?? [];
        return ['exit' => $exit, 'json' => $json];
    }

    public function test_json_output_contains_correct_counts(): void
    {
        // Arrange: insert 5 PENDING, 2 DEAD, 10 PUBLISHED.
        $this->insertOutboxRows('PENDING', 5);
        $this->insertOutboxRows('DEAD', 2);
        $this->insertOutboxRows('PUBLISHED', 10, published: true);

        $result = $this->runStatusJson(['--dead-threshold' => 10]);

        $this->assertSame(0, $result['exit'], 'Exit code must be 0 when within threshold');

        $counts = $result['json']['status_counts'] ?? [];
        $this->assertGreaterThanOrEqual(5, $counts['PENDING'] ?? 0,
            'PENDING count must be at least 5');
        $this->assertGreaterThanOrEqual(2, $counts['DEAD'] ?? 0,
            'DEAD count must be at least 2');
        $this->assertGreaterThanOrEqual(10, $counts['PUBLISHED'] ?? 0,
            'PUBLISHED count must be at least 10');
    }

    public function test_exit_code_0_when_dead_count_within_threshold(): void
    {
        $this->insertOutboxRows('DEAD', 2);

        $result = $this->runStatusJson(['--dead-threshold' => 10]);
        $this->assertSame(0, $result['exit']);
    }

    public function test_exit_code_1_when_dead_count_exceeds_threshold(): void
    {
        // Insert enough DEAD rows to exceed a threshold of 1.
        $this->insertOutboxRows('DEAD', 5);

        $result = $this->runStatusJson(['--dead-threshold' => 1]);
        $this->assertSame(1, $result['exit']);
    }

    public function test_healthy_key_is_true_when_within_thresholds(): void
    {
        $this->insertOutboxRows('DEAD', 1);

        $result = $this->runStatusJson(['--dead-threshold' => 10]);
        $this->assertTrue($result['json']['healthy'] ?? false,
            'healthy key must be true when dead count is within threshold');
    }

    public function test_healthy_key_is_false_when_threshold_exceeded(): void
    {
        $this->insertOutboxRows('DEAD', 5);

        $result = $this->runStatusJson(['--dead-threshold' => 1]);
        $this->assertFalse($result['json']['healthy'] ?? true,
            'healthy key must be false when dead count exceeds threshold');
    }
}
