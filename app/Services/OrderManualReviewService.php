<?php

namespace App\Services;

use App\Domain\GuestReview\GuestManualReviewWorkflowService;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\ReconciliationCase;
use Illuminate\Support\Facades\Log;

/**
 * Pending-verification / manual-review state for guest orders without a usable deposit address.
 *
 * Everything here is a no-op unless fintech.guest.manual_review.enabled is true (default false).
 * Additive only: no status is added, no money moves, nothing is refunded or paid out automatically.
 * Lives outside the guest-only file list on purpose: it is shared order code and is not a guest controller.
 *
 * Reason codes are stable API values.
 */
class OrderManualReviewService
{
    public const REASON_NO_DEPOSIT_ADDRESS = 'NO_DEPOSIT_ADDRESS';

    public const REASON_PROVIDER_VERIFICATION_REQUIRED = 'PROVIDER_VERIFICATION_REQUIRED';

    public const REASON_PROVIDER_UNAVAILABLE = 'PROVIDER_UNAVAILABLE';

    public const REASONS = [
        self::REASON_NO_DEPOSIT_ADDRESS,
        self::REASON_PROVIDER_VERIFICATION_REQUIRED,
        self::REASON_PROVIDER_UNAVAILABLE,
    ];

    /**
     * Internal-only codes set by the compliance ScreeningGate (docs/fintech/COMPLIANCE_INTEGRATIONS.md).
     * Never shown to a guest: outwardReason() maps them to the neutral provider-verification code.
     */
    public const REASON_SCREENING_UNAVAILABLE = 'SCREENING_UNAVAILABLE';

    public const REASON_SCREENING_HIT = 'SCREENING_HIT';

    public const SCREENING_REASONS = [
        self::REASON_SCREENING_UNAVAILABLE,
        self::REASON_SCREENING_HIT,
    ];

    /** Stable human message keys (the frontend owns the wording). */
    public const MESSAGE_KEYS = [
        self::REASON_NO_DEPOSIT_ADDRESS => 'guest_order.manual_review.no_deposit_address',
        self::REASON_PROVIDER_VERIFICATION_REQUIRED => 'guest_order.manual_review.provider_verification_required',
        self::REASON_PROVIDER_UNAVAILABLE => 'guest_order.manual_review.provider_unavailable',
    ];

    public const LATE_DEPOSIT_REASON = 'LATE_DEPOSIT_AFTER_CANCEL';

    public static function enabled(): bool
    {
        return (bool) config('fintech.guest.manual_review.enabled', false);
    }

    /** True while the order is in the visible manual-review state. */
    public static function isInReview(Order $order): bool
    {
        return self::enabled()
            && $order->user_id === null
            && $order->manual_review_reason !== null
            && $order->getAttribute('manual_review_resolved_at') === null
            && $order->status === 'awaiting_deposit';
    }

    public static function messageKey(?string $reason): ?string
    {
        return self::MESSAGE_KEYS[self::outwardReason($reason)] ?? ($reason === null ? null : self::MESSAGE_KEYS[self::REASON_NO_DEPOSIT_ADDRESS]);
    }

    /** Reason code safe to show a guest. Screening codes are shown as the existing neutral verification code (no tipping off). */
    public static function outwardReason(?string $reason): ?string
    {
        return in_array($reason, self::SCREENING_REASONS, true) ? self::REASON_PROVIDER_VERIFICATION_REQUIRED : $reason;
    }

    /**
     * Flag a guest order that cannot get a deposit address. Idempotent: the first reason wins.
     * Returns true when the order was newly flagged.
     */
    public function flag(Order $order, string $reason): bool
    {
        if (! self::enabled() || ! in_array($reason, array_merge(self::REASONS, self::SCREENING_REASONS), true)) {
            return false;
        }

        $fresh = Order::whereKey($order->id)->first();
        if (! $fresh
            || $fresh->user_id !== null
            || $fresh->status !== 'awaiting_deposit'
            || ! empty($fresh->deposit_address)
            || $fresh->manual_review_reason !== null
        ) {
            return false;
        }

        $fresh->forceFill(['manual_review_reason' => $reason, 'manual_review_at' => now()])->save();

        // Append-only audit row. No PII: reason code and status only.
        OrderEvent::create([
            'order_id' => $fresh->id,
            'from_status' => 'awaiting_deposit',
            'to_status' => 'awaiting_deposit',
            'actor_type' => 'system',
            'actor_id' => null,
            'reason' => 'Manual review: '.self::outwardReason($reason),
            'metadata' => ['manual_review_reason' => $reason],
            'created_at' => now(),
        ]);

        Log::warning('guest order flagged for manual review', ['order_uuid' => $fresh->uuid, 'reason' => $reason]);

        // Operator case (sign-off B). Never lets a case problem affect the guest order.
        try {
            app(GuestManualReviewWorkflowService::class)->open($fresh, $reason);
        } catch (\Throwable $e) {
            Log::error('guest review case could not be opened', ['order_uuid' => $fresh->uuid, 'error' => $e->getMessage()]);
        }

        return true;
    }

    /**
     * A guest cancelled an order that was in manual review. If a provider-side execution exists the
     * provider may still hold or receive funds, so an operator case is opened. No payout is made.
     */
    public function onGuestCancelled(Order $order): void
    {
        if (! self::enabled() || $order->user_id !== null || $order->manual_review_reason === null) {
            return;
        }

        $refundCase = null;
        if (! empty($order->provider_execution_id)) {
            $refundCase = $this->openRefundReviewCase($order, 'medium', 'Guest cancelled an order in manual review that has a provider-side execution. '
                .'Operator to confirm the provider did not receive funds.', [
                    'trigger' => 'CANCELLED_DURING_MANUAL_REVIEW',
                    'manual_review_reason' => $order->manual_review_reason,
                ]);
        }

        // Keep the operator case in step with the guest's cancel. Never lets a case problem affect the guest.
        try {
            app(GuestManualReviewWorkflowService::class)->onGuestCancelled($order, $refundCase);
        } catch (\Throwable $e) {
            Log::error('guest review case could not follow a guest cancel', ['order_uuid' => $order->uuid, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Operator workflow: make sure the open refund_required reconciliation case exists for this order
     * (same case type and de-duplication as the guest-cancel and late-deposit paths). Opens no payout.
     */
    public function ensureRefundReviewCase(Order $order, string $trigger, string $severity = 'medium'): ReconciliationCase
    {
        return $this->openRefundReviewCase($order, $severity, 'Operator review of a guest order that may hold customer funds. '
            .'Refund is a manual, recorded action. No automatic refund or payout is made.', [
                'trigger' => $trigger,
                'manual_review_reason' => $order->manual_review_reason,
            ]);
    }

    /**
     * A deposit arrived at the address of a cancelled/failed guest order. Opens a refund-review case.
     * The deposit itself is still stored as an unmatched deposit by the webhook. No automatic payout.
     */
    public function recordLateDeposit(string $depositAddress, string $txHash, string $network, string $amount, ?string $asset): ?ReconciliationCase
    {
        if (! self::enabled()) {
            return null;
        }

        $order = Order::where('deposit_address', $depositAddress)
            ->whereNull('user_id')
            ->whereIn('status', ['cancelled', 'failed'])
            ->first();

        if (! $order) {
            return null;
        }

        return $this->openRefundReviewCase($order, 'high', 'Deposit received for a cancelled or failed guest order. '
            .'Operator review required. No automatic refund or payout is made.', [
                'trigger' => self::LATE_DEPOSIT_REASON,
                'tx_hash' => $txHash,
                'network' => $network,
                'amount' => $amount,
                'asset' => $asset,
            ], $txHash, $amount, $asset);
    }

    private function openRefundReviewCase(
        Order $order,
        string $severity,
        string $description,
        array $evidence,
        ?string $externalRef = null,
        ?string $amount = null,
        ?string $asset = null,
    ): ReconciliationCase {
        $result = ReconciliationCase::openOrCreate($order->id, ReconciliationCase::TYPE_REFUND_REQUIRED, [
            'provider_identifier' => $order->quote?->selected_provider_identifier,
            'provider_transaction_id' => $order->provider_execution_id,
            'severity' => $severity,
            'description' => $description,
            'internal_ref' => $order->uuid,
            'external_ref' => $externalRef,
            'actual_amount' => $amount,
            'asset_code' => $asset,
            'source_a' => 'guest_order',
            'evidence' => $evidence + ['order_status' => $order->status],
            'opened_at' => now(),
        ]);

        if ($result['created']) {
            Log::warning('guest order refund-review case opened', [
                'order_uuid' => $order->uuid,
                'case_uuid' => $result['case']->uuid,
                'trigger' => $evidence['trigger'] ?? null,
            ]);
        }

        return $result['case'];
    }
}
