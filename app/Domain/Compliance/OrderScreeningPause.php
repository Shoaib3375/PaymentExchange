<?php

declare(strict_types=1);

namespace App\Domain\Compliance;

use App\Domain\Monitoring\MonitoringEventFactory;
use App\Domain\Monitoring\Screening\ScreeningSubject;
use App\Models\Order;
use App\Services\OrderManualReviewService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Applies the ScreeningGate to a guest order before a deposit address is provisioned.
 * holds() == true means "do not provision, do not progress". It never cancels, refunds or pays out.
 * The pause is the existing manual-review state, so a human releases it with the existing resolve action.
 *
 * Inert (returns false without touching the database or the driver) when the gate flag is off, the
 * 'guest_order' product is not in the required list, or the order is not a guest order. Registered-user
 * flows are not wired (design only, docs/fintech/COMPLIANCE_INTEGRATIONS.md).
 */
final class OrderScreeningPause
{
    public function __construct(private readonly ScreeningGate $gate) {}

    public function holds(Order $order): bool
    {
        if (! ScreeningGate::requiredFor(ScreeningGate::PRODUCT_GUEST_ORDER) || $order->user_id !== null) {
            return false;
        }

        try {
            $reason = $order->manual_review_reason;
            if ($reason !== null) {
                // Already paused: stay paused until a human resolves it. Any other review state is left alone.
                return in_array($reason, OrderManualReviewService::SCREENING_REASONS, true)
                    && $order->getAttribute('manual_review_resolved_at') === null;
            }

            $event = MonitoringEventFactory::fromOrder($order, 'screening_gate');
            $decision = $this->gate->evaluate(
                new ScreeningSubject($event->subjectId, $event->addressHash, $event->assetCode, $event->network, $event->jurisdictionCode),
                ScreeningGate::PRODUCT_GUEST_ORDER,
            );
            if (! $decision->isPause()) {
                return false;
            }

            $recorded = app(OrderManualReviewService::class)->flag($order, (string) $decision->manualReviewReason());
            if (! $recorded) {
                // Fail closed anyway: the order is not provisioned. Needs manual_review.enabled to be visible.
                Log::error('compliance.screening_gate.pause_not_recorded', ['order_uuid' => $order->uuid, 'outcome' => $decision->outcome]);
            }

            return true;
        } catch (Throwable $e) {
            Log::error('compliance.screening_gate.error_paused', ['order_uuid' => $order->uuid, 'error_class' => $e::class]);

            return true;
        }
    }
}
