<?php

declare(strict_types=1);

namespace App\Domain\Audit\Observers;

use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditWriter;
use App\Models\User;
use App\Models\WithdrawRequest;
use Illuminate\Support\Facades\Auth;

/**
 * Writes financial_audit_entries for WithdrawRequest lifecycle transitions.
 *
 * Rules:
 *  - Guest Exchange guard: skip rows where user_id IS NULL (Guest Exchange orders).
 *  - Runs alongside the existing spatie LogsActivity observer; does NOT remove it.
 *  - Shadow-only: writes are gated by config('fintech.audit.enabled').
 *  - No PII in before_state / after_state.
 *  - Money amounts as decimal strings (from Eloquent decimal:8 cast).
 *
 * Design ref: m03-design.md §D.2.
 */
final class WithdrawRequestAuditObserver
{
    public function __construct(
        private readonly FinancialAuditWriter $writer,
    ) {}

    public function updated(WithdrawRequest $model): void
    {
        // Guest Exchange guard: skip guest orders (user_id IS NULL).
        if ($model->user_id === null) {
            return;
        }

        // Only fire when status changed.
        if (! $model->wasChanged('status')) {
            return;
        }

        $oldStatus = $model->getOriginal('status');
        $newStatus = $model->status;

        $action = $this->resolveAction($oldStatus, $newStatus);
        if ($action === null) {
            return;
        }

        $this->writer->write(new FinancialAuditEntry(
            action:               $action,
            entityType:           WithdrawRequest::class,
            entityId:             (string) $model->id,
            actorId:              Auth::id(),
            actorType:            Auth::id() !== null ? User::class : 'System',
            beforeState:          $this->buildBeforeState($model, $oldStatus, $newStatus),
            afterState:           $this->buildAfterState($model, $newStatus),
            sourceIp:             request()->ip(),
            requestId:            request()->header('X-Request-ID'),
            correlationId:        request()->header('X-Correlation-ID'),
            relatedTransactionId: $model->transaction_hash,
            streamId:             'withdraw:' . now()->format('Y-m'),
        ));
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Map (old_status → new_status) to an audit action string.
     * Returns null when the transition is not a tracked financial event.
     */
    private function resolveAction(?string $oldStatus, string $newStatus): ?string
    {
        return match ($newStatus) {
            'approved'   => 'withdrawal.approved',
            'processing' => 'withdrawal.processing',
            'completed'  => 'withdrawal.completed',
            'rejected'   => 'withdrawal.rejected',
            default      => null,
        };
    }

    /** @return array<string,mixed> */
    private function buildBeforeState(WithdrawRequest $model, ?string $oldStatus, string $newStatus): array
    {
        $state = ['status' => $oldStatus];

        // Include amount on transitions where financial value is relevant.
        if (in_array($newStatus, ['approved', 'rejected'], true)) {
            $state['amount']      = (string) $model->getOriginal('amount');
            $state['currency_id'] = $model->getOriginal('currency_id');
        }

        return $state;
    }

    /** @return array<string,mixed> */
    private function buildAfterState(WithdrawRequest $model, string $newStatus): array
    {
        $state = ['status' => $newStatus];

        switch ($newStatus) {
            case 'approved':
                $state['approved_by'] = $model->approved_by;
                $state['approved_at'] = $model->approved_at?->toIso8601String();
                break;

            case 'processing':
                $state['processed_by']     = $model->processed_by;
                $state['transaction_hash'] = $model->transaction_hash;
                break;

            case 'completed':
                $state['transaction_hash'] = $model->transaction_hash;
                break;

            case 'rejected':
                // The rejection columns (rejected_by, rejected_at) are written by
                // the controller after FE-M03 step 8 fix. Read them if present.
                $state['rejected_by'] = $model->rejected_by ?? $model->approved_by;
                $state['rejected_at'] = ($model->rejected_at ?? $model->approved_at)?->toIso8601String();
                break;
        }

        return $state;
    }
}
