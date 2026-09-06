<?php

namespace App\Http\Controllers\Api\Admin;

use App\Jobs\ProcessWebhookEvent;
use App\Models\WebhookEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Admin visibility and re-processing for webhook events.
 *
 * Operations staff need to inspect failed webhooks and re-queue them
 * after the underlying issue is resolved (e.g. provider outage recovery).
 */
class WebhookEventController
{
    /** GET /v1/admin/webhook-events */
    public function index(Request $request): JsonResponse
    {
        $query = WebhookEvent::with('provider')
            ->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('provider_id')) {
            $query->where('provider_id', $request->integer('provider_id'));
        }

        if ($request->filled('event_type')) {
            $query->where('event_type', $request->string('event_type'));
        }

        if ($request->filled('order_id')) {
            $query->where('order_id', $request->integer('order_id'));
        }

        $events = $query->paginate(50);

        return response()->json([
            'data' => $events->map(fn ($e) => $this->format($e)),
            'meta' => [
                'current_page' => $events->currentPage(),
                'last_page'    => $events->lastPage(),
                'total'        => $events->total(),
            ],
        ]);
    }

    /** GET /v1/admin/webhook-events/{event} */
    public function show(WebhookEvent $webhookEvent): JsonResponse
    {
        $webhookEvent->load(['provider', 'order']);

        return response()->json($this->format($webhookEvent, detailed: true));
    }

    /**
     * POST /v1/admin/webhook-events/{event}/retry
     *
     * Re-dispatch a failed or unprocessed webhook event.
     * Only allowed for events in 'failed' or 'received' status.
     */
    public function retry(WebhookEvent $webhookEvent): JsonResponse
    {
        if ($webhookEvent->isProcessed()) {
            return response()->json([
                'message' => "Event is already in '{$webhookEvent->status}' status and cannot be retried.",
            ], 422);
        }

        // Reset status so the job will process it
        $webhookEvent->update(['status' => 'received', 'last_error' => null]);

        ProcessWebhookEvent::dispatch($webhookEvent->id);

        return response()->json(['message' => 'Event queued for re-processing.']);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function format(WebhookEvent $event, bool $detailed = false): array
    {
        $base = [
            'id'                => $event->id,
            'uuid'              => $event->uuid,
            'provider'          => $event->provider?->identifier,
            'provider_event_id' => $event->provider_event_id,
            'event_type'        => $event->event_type,
            'order_id'          => $event->order_id,
            'status'            => $event->status,
            'attempt_count'     => $event->attempt_count,
            'last_error'        => $event->last_error,
            'processed_at'      => $event->processed_at?->toIso8601String(),
            'created_at'        => $event->created_at?->toIso8601String(),
        ];

        if ($detailed) {
            $base['payload']  = $event->payload;
            $base['raw_body'] = $event->raw_body;
            $base['signature']= $event->signature;
        }

        return $base;
    }
}
