<?php

declare(strict_types=1);

namespace App\Domain\Audit\Observers;

use App\Domain\Audit\FinancialAuditEntry;
use App\Domain\Audit\FinancialAuditWriter;
use App\Models\DepositRequest;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * Writes financial_audit_entries for DepositRequest lifecycle transitions.
 *
 * Rules:
 *  - Guest Exchange guard: skip rows where user_id IS NULL.
 *  - Runs alongside the existing spatie LogsActivity observer; does NOT remove it.
 *  - Shadow-only: writes are gated by config('fintech.audit.enabled').
 *  - No PII in before_state / after_state.
 *  - Money amounts as decimal strings (from Eloquent decimal:8 cast).
 *
 * Design ref: m03-design.md §D.3.
 */
final class DepositRequestAuditObserver
{
    public function __construct(
        private readonly FinancialAuditWriter $writer,
    ) {}

    public function updated(DepositRequest $model): void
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

        $action = $this->resolveAction($newStatus);
        if ($action === null) {
            return;
        }

        $this->writer->write(new FinancialAuditEntry(
            action:        $action,
            entityType:    DepositRequest::class,
            entityId:      (string) $model->id,
            actorId:       Auth::id(),
            actorType:     Auth::id() !== null ? User::class : 'System',
            beforeState:   ['status' => $oldStatus, 'amount' => (string) $model->getOriginal('amount')],
            afterState:    $this->buildAfterState($model, $newStatus),
            sourceIp:      request()->ip(),
            requestId:     request()->header('X-Request-ID'),
            correlationId: request()->header('X-Correlation-ID'),
            streamId:      'deposit:' . now()->format('Y-m'),
        ));
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function resolveAction(string $newStatus): ?string
    {
        return match ($newStatus) {
            'confirmed' => 'deposit.confirmed',
            'rejected'  => 'deposit.rejected',
            default     => null,
        };
    }

    /** @return array<string,mixed> */
    private function buildAfterState(DepositRequest $model, string $newStatus): array
    {
        $state = ['status' => $newStatus];

        if ($newStatus === 'confirmed') {
            $state['confirmed_by'] = $model->confirmed_by;
            $state['confirmed_at'] = $model->confirmed_at?->toIso8601String();
        } elseif ($newStatus === 'rejected') {
            // rejected_by was added in migration 2026_11_24_000004.
            $state['rejected_by'] = $model->rejected_by ?? $model->confirmed_by;
            $state['rejected_at'] = ($model->rejected_at ?? $model->confirmed_at)?->toIso8601String();
        }

        return $state;
    }
}
