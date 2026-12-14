<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Models\OutboxEvent;
use App\Models\WalletHold;
use App\Services\Fintech\HoldStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * fintech:withdrawal-holds-expiry-monitor (Phase 2). Alert only; NO financial action.
 *
 * Finds (1) holds on still-pending withdrawals that expire within the warn threshold and
 * (2) expired holds on still-pending withdrawals (these block approval with HOLD_EXPIRED).
 * Emits one structured critical log and one outbox event per hold and kind, de-duplicated
 * by a cache key. NOT added to the schedule (fintech:expire-holds is already scheduled every
 * 15 minutes; schedule this command alongside it when the owner approves, see the runbook).
 */
class WithdrawalHoldsExpiryMonitorCommand extends Command
{
    protected $signature = 'fintech:withdrawal-holds-expiry-monitor';

    protected $description = 'Alert on withdrawal holds nearing expiry and expired holds on pending withdrawals (Phase 2). No financial action.';

    public function handle(): int
    {
        $warn = max(1, (int) config('fintech.wallet.withdrawal_holds.expiry_warn_minutes', 60));
        $now = now();

        $base = fn () => HoldStore::wallet('h')
            ->join('withdraw_requests as w', DB::raw('w.id::text'), '=', 'h.reference_key')
            ->where('h.reference_type', 'withdraw_request')
            ->where('w.status', 'pending')
            ->whereNotNull('h.expires_at')
            ->select('h.id as hold_id', 'h.wallet_id', 'h.amount', 'h.expires_at', 'h.state', 'w.id as withdrawal_id', 'w.reference');

        $approaching = $base()
            ->whereIn('h.state', WalletHold::ACTIVE_STATES)
            ->where('h.expires_at', '>', $now)
            ->where('h.expires_at', '<=', $now->copy()->addMinutes($warn))
            ->get();

        $expired = $base()
            ->where(function ($q) use ($now) {
                $q->where('h.state', WalletHold::STATE_EXPIRED)
                    ->orWhere(fn ($q2) => $q2->whereIn('h.state', WalletHold::ACTIVE_STATES)->where('h.expires_at', '<=', $now));
            })
            ->get();

        $alerts = 0;
        foreach (['approaching_expiry' => $approaching, 'expired_on_pending_withdrawal' => $expired] as $kind => $rows) {
            foreach ($rows as $r) {
                $key = "withdrawal-hold-expiry-alert:{$r->hold_id}:{$kind}";
                if (! Cache::add($key, 1, now()->addHours(24))) {
                    continue; // already alerted
                }

                $data = [
                    'kind' => $kind,
                    'hold_id' => (int) $r->hold_id,
                    'wallet_id' => (int) $r->wallet_id,
                    'withdrawal_id' => (int) $r->withdrawal_id,
                    'withdrawal_reference' => $r->reference,
                    'amount' => (string) $r->amount,
                    'hold_state' => $r->state,
                    'expires_at' => (string) $r->expires_at,
                ];

                Log::critical('fintech:withdrawal-holds-expiry-monitor: '.$kind, $data);

                $eventId = (string) Str::uuid();
                OutboxEvent::create([
                    'event_id' => $eventId,
                    'event_type' => 'withdrawal_hold.expiry_alert',
                    'payload' => [
                        'event_id' => $eventId,
                        'event_type' => 'withdrawal_hold.expiry_alert',
                        'event_version' => '1.0',
                        'occurred_at' => now()->toIso8601ZuluString(),
                        'producer' => 'agio-paymentexchange',
                        'entity' => ['type' => 'wallet_hold', 'id' => (string) $r->hold_id],
                        'data' => $data,
                    ],
                ]);

                $this->line("ALERT {$kind} hold_id={$r->hold_id} withdrawal_id={$r->withdrawal_id}");
                $alerts++;
            }
        }

        $this->info("Expiry monitor complete. New alerts: {$alerts}. (alert only, no financial action)");

        return 0;
    }
}
