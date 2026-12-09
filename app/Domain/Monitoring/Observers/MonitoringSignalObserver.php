<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Observers;

use App\Domain\Monitoring\Jobs\MonitoringEvaluateJob;
use App\Domain\Monitoring\MonitoringConfig;
use App\Models\BlockchainDeposit;
use App\Models\Order;
use App\Models\ProviderApiLog;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ingestion hook for the monitoring foundation. Registered on existing models by MonitoringServiceProvider.
 *
 * Rules of this class:
 *  - flag off: return on the first line (the whole hot-path cost is one config read);
 *  - the only work is dispatching one queued MonitoringEvaluateJob, inside try/catch(Throwable) that can
 *    never throw into the caller; failures are logged (class name only) and counted;
 *  - runs after commit, so a monitoring failure cannot abort the order transaction;
 *  - it reads the changed model, never writes it, and calls no provider.
 */
final class MonitoringSignalObserver implements ShouldHandleEventsAfterCommit
{
    public const FAILURE_COUNTER = 'monitoring:observer_failures';

    public function created(Model $model): void
    {
        if (! MonitoringConfig::enabled()) {
            return;
        }
        $this->dispatchFor($model, 'created');
    }

    public function updated(Model $model): void
    {
        if (! MonitoringConfig::enabled()) {
            return;
        }
        if ($model instanceof Order && ! $model->wasChanged(['status', 'manual_review_at', 'manual_review_reason'])) {
            return;
        }
        $this->dispatchFor($model, 'updated');
    }

    private function dispatchFor(Model $model, string $event): void
    {
        try {
            [$orderUuid, $label] = match (true) {
                $model instanceof Order => [(string) $model->uuid, 'order.'.$event],
                $model instanceof BlockchainDeposit => [$model->order_id !== null ? (string) Order::query()->whereKey($model->order_id)->value('uuid') : '', 'deposit.'.$event],
                $model instanceof ProviderApiLog => [$model->order_id !== null ? (string) Order::query()->whereKey($model->order_id)->value('uuid') : '', 'provider_response.'.$event],
                default => ['', ''],
            };
            if ($orderUuid === '') {
                return;
            }
            MonitoringEvaluateJob::dispatch($orderUuid, $label);
        } catch (Throwable $e) {
            try {
                Cache::add(self::FAILURE_COUNTER, 0, 86400);
                Cache::increment(self::FAILURE_COUNTER);
                Log::warning('monitoring.observer.failed', ['exception' => $e::class]);
            } catch (Throwable) {
                // Never propagate.
            }
        }
    }
}
