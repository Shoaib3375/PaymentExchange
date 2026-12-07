<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Jobs;

use App\Domain\Monitoring\MonitoringConfig;
use App\Domain\Monitoring\MonitoringEvaluator;
use App\Domain\Monitoring\MonitoringEventFactory;
use App\Domain\Monitoring\OrderSignals;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Evaluates one subject on the dedicated monitoring queue. Carries only an order uuid and a source label.
 * Re-reads the rows when it runs. Read and monitoring-table writes only.
 */
final class MonitoringEvaluateJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly string $orderUuid, public readonly string $source)
    {
        $this->onQueue(MonitoringConfig::queue());
        $this->afterCommit();
    }

    public function handle(MonitoringEvaluator $evaluator, OrderSignals $signals): void
    {
        if (! MonitoringConfig::enabled()) {
            return;
        }
        $order = $signals->order($this->orderUuid);
        if ($order === null) {
            return;
        }
        $evaluator->evaluate(MonitoringEventFactory::fromOrder($order, $this->source));
    }
}
