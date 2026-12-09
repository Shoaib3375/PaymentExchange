<?php

declare(strict_types=1);

namespace Tests\Feature\Monitoring;

use App\Domain\Monitoring\Jobs\MonitoringEvaluateJob;
use App\Domain\Monitoring\Observers\MonitoringSignalObserver;
use App\Domain\Monitoring\RuleRegistry;
use App\Models\Order;
use App\Models\ProviderApiLog;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

/**
 * Observer ingestion: flag off = nothing; flag on = one queued job on the 'monitoring' queue; failures
 * never reach the caller.
 */
#[Group('monitoring')]
class MonitoringIngestionTest extends TestCase
{
    use MonitoringFixtures;

    public function test_flag_off_order_events_dispatch_no_job_and_write_no_monitoring_row(): void
    {
        $this->bootMonitoring(enabled: false);
        Bus::fake();

        $order = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 1]);
        $order->update(['status' => 'deposit_detected']);

        Bus::assertNothingDispatched();
        $this->assertSame(['evaluations' => 0, 'cases' => 0, 'audit' => 0], $this->monitoringRowCounts());
    }

    public function test_flag_on_order_created_and_status_change_dispatch_one_job_each_on_the_monitoring_queue(): void
    {
        $this->bootMonitoring();
        Bus::fake();

        $order = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 1]);
        Bus::assertDispatchedTimes(MonitoringEvaluateJob::class, 1);
        Bus::assertDispatched(MonitoringEvaluateJob::class, fn ($j) => $j->orderUuid === $order->uuid && $j->queue === 'monitoring' && $j->source === 'order.created');

        $order->update(['status' => 'deposit_detected']);
        Bus::assertDispatchedTimes(MonitoringEvaluateJob::class, 2);

        $order->update(['deposit_confirmations' => 3]);
        Bus::assertDispatchedTimes(MonitoringEvaluateJob::class, 2, 'an unrelated column change is not a monitoring signal');
    }

    public function test_job_payload_carries_only_an_order_uuid_and_a_source_label(): void
    {
        $this->bootMonitoring();
        Bus::fake();
        $order = $this->makeGuestOrder();

        Bus::assertDispatched(MonitoringEvaluateJob::class, function ($job) use ($order) {
            $payload = json_encode(get_object_vars($job));
            $this->assertStringNotContainsString(self::PII_EMAIL, $payload);
            $this->assertStringNotContainsString(self::PII_DESTINATION, $payload);

            return $job->orderUuid === $order->uuid;
        });
    }

    public function test_observer_failure_never_reaches_the_caller_and_is_counted(): void
    {
        $this->bootMonitoring();
        Cache::forget(MonitoringSignalObserver::FAILURE_COUNTER);
        $this->app->singleton(RuleRegistry::class, fn () => throw new RuntimeException('forced failure while resolving rules'));

        // QUEUE_CONNECTION=sync: the job runs inline and throws. The order write must still succeed.
        $order = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 1]);

        $this->assertNotNull(Order::query()->where('uuid', $order->uuid)->first());
        $this->assertGreaterThanOrEqual(1, (int) Cache::get(MonitoringSignalObserver::FAILURE_COUNTER));
    }

    public function test_flag_on_sync_queue_end_to_end_records_a_case_without_touching_the_order(): void
    {
        $this->bootMonitoring(rules: ['MON-VEL-001' => ['max_orders' => 2, 'window_minutes' => 60, 'severity' => 'high']]);
        $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 1]);
        $second = $this->makeGuestOrder('awaiting_deposit', ['minutes_old' => 1]);

        $this->assertSame(1, DB::table('monitoring_cases')->where('subject_id', $second->uuid)->count());
        $this->assertSame('awaiting_deposit', $second->fresh()->status);
    }

    public function test_deposit_and_provider_response_rows_resolve_to_their_order(): void
    {
        $this->bootMonitoring();
        Bus::fake();
        $order = $this->makeGuestOrder();
        Bus::assertDispatchedTimes(MonitoringEvaluateJob::class, 1);

        ProviderApiLog::unguarded(fn () => ProviderApiLog::create([
            'uuid' => (string) Str::uuid(), 'provider_id' => $order->provider_id, 'order_id' => $order->id,
            'direction' => 'inbound', 'is_error' => false, 'recorded_at' => now(),
        ]));

        Bus::assertDispatched(MonitoringEvaluateJob::class, fn ($j) => $j->orderUuid === $order->uuid && $j->source === 'provider_response.created');
    }
}
