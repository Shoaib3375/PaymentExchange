<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\WebhookEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * WebhookExplorerController — read-only admin view of the webhook_events table.
 *
 * Route: GET /api/v1/admin/webhook-events (registered under existing admin middleware group)
 *
 * FE-M06 Section B — step 6.
 *
 * Pagination: default 25 per page.
 *
 * Supported filters:
 *   provider   (string)  — matches the liquidity_providers.identifier
 *   status     (string)  — processing_status enum value
 *   date_from  (string)  — ISO date (Y-m-d), inclusive lower bound on created_at
 *   date_to    (string)  — ISO date (Y-m-d), inclusive upper bound on created_at
 *   event_type (string)  — exact match on event_type column
 *
 * Returns: {data:[...], meta:{current_page, last_page, total}}
 *
 * Note: NO replay/retry endpoint is exposed here. This is intentionally read-only.
 * Retry functionality lives in the existing WebhookEventController.
 */
class WebhookExplorerController extends Controller
{
    /** GET /api/v1/admin/webhook-events */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('per_page', 25)));

        $query = WebhookEvent::with('provider')
            ->latest();

        // Filter by provider identifier (join to liquidity_providers)
        if ($request->filled('provider')) {
            $query->whereHas('provider', function ($q) use ($request) {
                $q->where('identifier', $request->string('provider'));
            });
        }

        // Filter by processing_status (the new hardening-layer status column)
        if ($request->filled('status')) {
            $query->where('processing_status', strtoupper($request->string('status')));
        }

        // Filter by event_type
        if ($request->filled('event_type')) {
            $query->where('event_type', $request->string('event_type'));
        }

        // Filter by date range on created_at
        if ($request->filled('date_from')) {
            $query->whereDate('created_at', '>=', $request->string('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('created_at', '<=', $request->string('date_to'));
        }

        $events = $query->paginate($perPage);

        return response()->json([
            'data' => $events->map(fn ($e) => $this->format($e))->values(),
            'meta' => [
                'current_page' => $events->currentPage(),
                'last_page'    => $events->lastPage(),
                'total'        => $events->total(),
                'per_page'     => $events->perPage(),
            ],
        ]);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function format(WebhookEvent $event): array
    {
        return [
            'id'                  => $event->id,
            'uuid'                => $event->uuid,
            'provider'            => $event->provider?->identifier,
            'provider_event_id'   => $event->provider_event_id,
            'event_type'          => $event->event_type,
            'processing_status'   => $event->processing_status ?? 'RECEIVED',
            'processing_attempts' => $event->processing_attempts ?? 0,
            'status'              => $event->status,
            'order_id'            => $event->order_id,
            'ip_address'          => $event->ip_address,
            'last_error'          => $event->last_error,
            'processed_at'        => $event->processed_at?->toIso8601String(),
            'created_at'          => $event->created_at?->toIso8601String(),
        ];
    }
}
