<?php

namespace App\Services;

use App\Models\KycDocument;
use App\Models\Order;
use App\Models\RiskCase;
use App\Models\User;
use App\Models\WithdrawRequest;
use Illuminate\Support\Str;

/**
 * OutboxEventFactory — builds broker-independent event envelope arrays.
 *
 * Each method returns a plain PHP array ready to be stored as `payload`
 * in an OutboxEvent record. The caller writes OutboxEvent::create() inside
 * the same DB transaction as the business operation.
 *
 * Rules:
 *   - Envelopes are broker-independent (no RabbitMQ routing details here).
 *   - Monetary values are always cast to string.
 *   - Timestamps are ISO-8601 Zulu (toIso8601ZuluString()).
 *   - Never include passwords, tokens, or secrets in payloads.
 */
class OutboxEventFactory
{
    // ── Order events ─────────────────────────────────────────────────────────

    public static function orderCreated(Order $order): array
    {
        return self::envelope(
            eventType: 'order.created',
            entityType: 'order',
            entityId: $order->uuid,
            data: [
                'order_uuid'         => $order->uuid,
                'user_id'            => $order->user_id,
                'sell_amount'        => (string) $order->sell_amount,
                'sell_currency_code' => optional($order->sellCurrency)->code,
                'buy_amount'         => (string) $order->buy_amount,
                'buy_currency_code'  => optional($order->buyCurrency)->code,
                'provider_id'        => $order->provider_id,
                'status'             => $order->status,
            ],
        );
    }

    public static function orderStatusChanged(
        Order $order,
        string $fromStatus,
        string $toStatus,
        string $actorType,
        ?int $actorId,
        ?string $reason,
    ): array {
        return self::envelope(
            eventType: 'order.status_changed',
            entityType: 'order',
            entityId: $order->uuid,
            data: [
                'order_uuid'  => $order->uuid,
                'user_id'     => $order->user_id,
                'from_status' => $fromStatus,
                'to_status'   => $toStatus,
                'actor_type'  => $actorType,
                'actor_id'    => $actorId,
                'reason'      => $reason,
            ],
        );
    }

    // ── Deposit events ────────────────────────────────────────────────────────

    public static function depositDetected(
        Order $order,
        string $txHash,
        string $network,
        string $currency,
        string $receivedAmount,
    ): array {
        return self::envelope(
            eventType: 'deposit.detected',
            entityType: 'order',
            entityId: $order->uuid,
            data: [
                'order_uuid'      => $order->uuid,
                'user_id'         => $order->user_id,
                'tx_hash'         => $txHash,
                'network'         => $network,
                'currency'        => $currency,
                'received_amount' => (string) $receivedAmount,
            ],
        );
    }

    public static function depositConfirmed(
        Order $order,
        string $txHash,
        string $network,
        int $confirmations,
    ): array {
        return self::envelope(
            eventType: 'deposit.confirmed',
            entityType: 'order',
            entityId: $order->uuid,
            data: [
                'order_uuid'    => $order->uuid,
                'user_id'       => $order->user_id,
                'tx_hash'       => $txHash,
                'network'       => $network,
                'confirmations' => $confirmations,
            ],
        );
    }

    public static function depositMismatch(
        Order $order,
        string $txHash,
        string $receivedAmount,
        string $expectedAmount,
    ): array {
        return self::envelope(
            eventType: 'deposit.mismatch',
            entityType: 'order',
            entityId: $order->uuid,
            data: [
                'order_uuid'      => $order->uuid,
                'user_id'         => $order->user_id,
                'tx_hash'         => $txHash,
                'received_amount' => (string) $receivedAmount,
                'expected_amount' => (string) $expectedAmount,
            ],
        );
    }

    // ── Payout events ─────────────────────────────────────────────────────────

    public static function payoutVerified(Order $order, string $txHash): array
    {
        return self::envelope(
            eventType: 'payout.verified',
            entityType: 'order',
            entityId: $order->uuid,
            data: [
                'order_uuid' => $order->uuid,
                'user_id'    => $order->user_id,
                'tx_hash'    => $txHash,
            ],
        );
    }

    // ── Withdrawal events ─────────────────────────────────────────────────────

    public static function withdrawalSubmitted(WithdrawRequest $wr): array
    {
        return self::envelope(
            eventType: 'withdrawal.submitted',
            entityType: 'withdraw_request',
            entityId: $wr->reference,
            data: [
                'withdrawal_id' => $wr->reference,
                'user_id'       => $wr->user_id,
                'amount'        => (string) $wr->amount,
                'currency_code' => optional($wr->currency)->code,
            ],
        );
    }

    public static function withdrawalApproved(WithdrawRequest $wr, int $approvedBy): array
    {
        return self::envelope(
            eventType: 'withdrawal.approved',
            entityType: 'withdraw_request',
            entityId: $wr->reference,
            data: [
                'withdrawal_id' => $wr->reference,
                'user_id'       => $wr->user_id,
                'amount'        => (string) $wr->amount,
                'currency_code' => optional($wr->currency)->code,
                'approved_by'   => $approvedBy,
            ],
        );
    }

    public static function withdrawalRejected(WithdrawRequest $wr, string $reason): array
    {
        return self::envelope(
            eventType: 'withdrawal.rejected',
            entityType: 'withdraw_request',
            entityId: $wr->reference,
            data: [
                'withdrawal_id' => $wr->reference,
                'user_id'       => $wr->user_id,
                'amount'        => (string) $wr->amount,
                'currency_code' => optional($wr->currency)->code,
                'reason'        => $reason,
            ],
        );
    }

    // ── KYC events ────────────────────────────────────────────────────────────

    public static function kycApproved(KycDocument $doc, int $reviewedBy): array
    {
        return self::envelope(
            eventType: 'kyc.approved',
            entityType: 'user',
            entityId: (string) $doc->user_id,
            data: [
                'user_id'       => $doc->user_id,
                'document_type' => $doc->type,
                'reviewed_by'   => $reviewedBy,
            ],
        );
    }

    public static function kycRejected(KycDocument $doc, string $reason): array
    {
        return self::envelope(
            eventType: 'kyc.rejected',
            entityType: 'user',
            entityId: (string) $doc->user_id,
            data: [
                'user_id'       => $doc->user_id,
                'document_type' => $doc->type,
                'reason'        => $reason,
            ],
        );
    }

    // ── Risk case events ──────────────────────────────────────────────────────

    public static function riskCaseOpened(RiskCase $case): array
    {
        return self::envelope(
            eventType: 'risk_case.opened',
            entityType: 'risk_case',
            entityId: $case->uuid,
            data: [
                'case_uuid' => $case->uuid,
                'user_id'   => $case->user_id,
                'order_id'  => $case->order_id,
                'reason'    => $case->reason,
                'severity'  => $case->severity,
            ],
        );
    }

    // ── User / auth events ────────────────────────────────────────────────────

    public static function userLoginSucceeded(User $user, string $ip): array
    {
        return self::envelope(
            eventType: 'user.login.succeeded',
            entityType: 'user',
            entityId: (string) $user->id,
            data: [
                'user_id'    => $user->id,
                'ip_address' => $ip,
                'timestamp'  => now()->toIso8601ZuluString(),
            ],
        );
    }

    public static function userLoginFailed(string $email, string $ip, string $failureReason): array
    {
        return self::envelope(
            eventType: 'user.login.failed',
            entityType: 'user',
            entityId: $email,
            data: [
                'email_attempted' => $email,
                'ip_address'      => $ip,
                'failure_reason'  => $failureReason,
                'timestamp'       => now()->toIso8601ZuluString(),
            ],
        );
    }

    // ── Helper ───────────────────────────────────────────────────────────────

    private static function envelope(
        string $eventType,
        string $entityType,
        string $entityId,
        array $data,
    ): array {
        return [
            'event_id'       => (string) Str::uuid(),
            'event_type'     => $eventType,
            'event_version'  => '1.0',
            'occurred_at'    => now()->toIso8601ZuluString(),
            'producer'       => 'agio-paymentexchange',
            'correlation_id' => (string) Str::uuid(),
            'causation_id'   => null,
            'entity'         => [
                'type' => $entityType,
                'id'   => $entityId,
            ],
            'data'           => $data,
        ];
    }
}
