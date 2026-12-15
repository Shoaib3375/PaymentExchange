<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\OrderResource;
use App\Models\Order;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Server-Sent Events stream for a single order's status changes.
 *
 * GET /v1/orders/{order}/stream
 *
 * The client opens an EventSource connection. The server:
 *   1. Sends an immediate "snapshot" event with the current order state.
 *   2. Polls the DB every 2 seconds and sends a "status" event whenever
 *      the status changes.
 *   3. Sends a "ping" event every 15 seconds to keep the connection alive
 *      through proxies and load-balancers.
 *   4. Closes the stream when the order reaches a terminal status.
 *
 * Security:
 *   - Requires Sanctum auth (same middleware as GET /v1/orders/{order}).
 *   - Verifies order belongs to the authenticated user.
 *   - Maximum streaming duration: 10 minutes to prevent hung connections.
 *
 * Client usage (EventSource):
 *   const es = new EventSource('/api/v1/orders/{uuid}/stream?token=...')
 *   es.addEventListener('status', e => { ... })
 *   es.addEventListener('snapshot', e => { ... })
 *   es.addEventListener('done', () => es.close())
 */
class OrderStreamController
{
    private const POLL_INTERVAL_SECONDS = 2;
    private const PING_EVERY_N_POLLS    = 8;   // ping every 16s
    private const MAX_DURATION_SECONDS  = 600;  // 10 minutes hard cap

    private const TERMINAL_STATUSES = [
        'completed', 'failed', 'refunded', 'cancelled',
    ];

    public function __invoke(Request $request, Order $order): StreamedResponse
    {
        // Primary auth: Sanctum (normal requests)
        // SSE auth: stream_user_id attribute set by AuthorizeStreamToken middleware
        $streamUserId = $request->attributes->get('stream_user_id');
        $authedUserId = $streamUserId ?? $request->user()?->id;

        if (! $authedUserId || $order->user_id !== $authedUserId) {
            abort(404);
        }

        return new StreamedResponse(function () use ($order, $request) {
            $this->stream($order);
        }, 200, [
            'Content-Type'                     => 'text/event-stream',
            'Cache-Control'                    => 'no-cache, no-transform',
            'X-Accel-Buffering'                => 'no',   // disable nginx buffering
            'Connection'                       => 'keep-alive',
            'Access-Control-Allow-Origin'      => $request->header('Origin', '*'),
            'Access-Control-Allow-Credentials' => 'true',
        ]);
    }

    private function stream(Order $order): void
    {
        // Disable PHP output buffering so each flush() reaches the client immediately
        if (ob_get_level()) {
            ob_end_clean();
        }

        set_time_limit(self::MAX_DURATION_SECONDS + 10);

        $startedAt   = time();
        $lastStatus  = null;
        $pingCounter = 0;

        // ── Initial snapshot ──────────────────────────────────────────────────
        $order->load(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'events']);
        $this->send('snapshot', (new OrderResource($order))->toArray(request()));
        $lastStatus = $order->status;

        // If already terminal, close immediately
        if (in_array($order->status, self::TERMINAL_STATUSES, true)) {
            $this->send('done', ['status' => $order->status]);
            return;
        }

        // ── Polling loop ──────────────────────────────────────────────────────
        while (true) {
            // Hard cap — don't hold connections forever
            if ((time() - $startedAt) >= self::MAX_DURATION_SECONDS) {
                $this->send('timeout', ['message' => 'Stream timed out. Reconnect to continue.']);
                break;
            }

            // Detect disconnected client (nginx / PHP-FPM)
            if (connection_aborted()) {
                break;
            }

            sleep(self::POLL_INTERVAL_SECONDS);

            // Reload fresh from DB (minimal columns for speed)
            $fresh = Order::where('id', $order->id)
                ->select(['id', 'uuid', 'status', 'deposit_txid', 'deposit_confirmations',
                           'settlement_txid', 'completed_at', 'updated_at'])
                ->first();

            if (! $fresh) {
                break;
            }

            // Status changed — send full update
            if ($fresh->status !== $lastStatus) {
                $order->refresh();
                $order->load(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'events']);

                $this->send('status', [
                    'status'               => $fresh->status,
                    'previous_status'      => $lastStatus,
                    'deposit_confirmations'=> $fresh->deposit_confirmations,
                    'deposit_txid'         => $fresh->deposit_txid,
                    'settlement_txid'      => $fresh->settlement_txid,
                    'completed_at'         => $fresh->completed_at?->toIso8601String(),
                    'order'                => (new OrderResource($order))->toArray(request()),
                ]);

                $lastStatus = $fresh->status;

                // Close on terminal
                if (in_array($fresh->status, self::TERMINAL_STATUSES, true)) {
                    $this->send('done', ['status' => $fresh->status]);
                    break;
                }
            } elseif ($fresh->deposit_confirmations !== $order->deposit_confirmations) {
                // Confirmation count changed (same status) — send lightweight update
                $this->send('confirmations', [
                    'deposit_confirmations' => $fresh->deposit_confirmations,
                    'deposit_txid'          => $fresh->deposit_txid,
                ]);
                $order->deposit_confirmations = $fresh->deposit_confirmations;
            }

            // Periodic ping to keep connection alive
            $pingCounter++;
            if ($pingCounter >= self::PING_EVERY_N_POLLS) {
                $this->send('ping', ['t' => time()]);
                $pingCounter = 0;
            }
        }
    }

    /**
     * Write a single SSE message and flush immediately.
     */
    private function send(string $event, array $data): void
    {
        echo "event: {$event}\n";
        echo 'data: ' . json_encode($data) . "\n\n";
        flush();
    }
}
