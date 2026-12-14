<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Jobs;

use App\Domain\PrivateSend\Enums\ReconciliationKind;
use App\Domain\PrivateSend\Enums\TransferState;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\PrivateSendReconciliationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Raises stale_no_progress records for transfers that sit too long in one state, and re-alerts an unresolved
 * create_unknown. Thresholds are PLACEHOLDERS in config pending owner sign-off. Records are never auto-resolved.
 */
class DetectStuckPrivateSendTransfers implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct()
    {
        $this->onQueue('low');
    }

    /** @return int number of transfers flagged */
    public function handle(PrivateSendReconciliationService $reconciliation): int
    {
        $limits = (array) config('private_send.polling.stuck_thresholds_seconds', []);
        $flagged = 0;

        $byState = [
            TransferState::DepositDetected->value => 'deposit_detected',
            TransferState::Processing->value => 'processing',
            TransferState::PayoutPending->value => 'payout_pending',
            TransferState::ProviderReview->value => 'provider_review',
        ];
        foreach ($byState as $state => $key) {
            $seconds = (int) ($limits[$key] ?? 0);
            if ($seconds <= 0) {
                continue;
            }
            $rows = PrivateSendTransfer::query()->where('state', $state)
                ->where('state_changed_at', '<', now()->subSeconds($seconds))->orderBy('id')->limit(200)->get();
            foreach ($rows as $transfer) {
                $reconciliation->open($transfer, ReconciliationKind::StaleNoProgress, 'high', ['state' => $state, 'threshold_seconds' => $seconds]);
                $flagged++;
            }
        }

        // No successful sync for too long on a transfer that should be polled every minute or so.
        $noSync = (int) ($limits['no_sync'] ?? 0);
        if ($noSync > 0) {
            $rows = PrivateSendTransfer::query()
                ->whereIn('state', [TransferState::AwaitingDeposit->value, TransferState::DepositDetected->value, TransferState::Processing->value, TransferState::PayoutPending->value])
                ->where('created_at', '<', now()->subSeconds($noSync))
                ->where(fn ($q) => $q->whereNull('last_synced_at')->orWhere('last_synced_at', '<', now()->subSeconds($noSync)))
                ->orderBy('id')->limit(200)->get();
            foreach ($rows as $transfer) {
                $reconciliation->open($transfer, ReconciliationKind::StaleNoProgress, 'medium', ['reason' => 'no_recent_sync', 'threshold_seconds' => $noSync], alert: true);
                $flagged++;
            }
        }

        // An unresolved create_unknown keeps alerting. The alert helper de-duplicates within its own window.
        $unknownAfter = (int) ($limits['create_unknown'] ?? 0);
        if ($unknownAfter > 0) {
            $rows = PrivateSendTransfer::query()->where('state', TransferState::CreateUnknown->value)
                ->where('state_changed_at', '<', now()->subSeconds($unknownAfter))->orderBy('id')->limit(100)->get();
            foreach ($rows as $transfer) {
                $reconciliation->alert($transfer, ReconciliationKind::CreateUnknown, 'critical');
                $flagged++;
            }
        }

        return $flagged;
    }
}
