<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\PrivateSend;

use App\Domain\PrivateSend\Models\PrivateSendReconciliationRecord;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Http\Resources\PrivateSend\AdminTransferResource;
use App\Http\Resources\PrivateSend\ReconciliationRecordResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Read-only operator API. Resolution of a create_unknown is the artisan command, not an endpoint. */
class AdminTransferController
{
    public function index(Request $request): JsonResponse
    {
        $query = PrivateSendTransfer::query()->orderByDesc('id');
        if (is_string($request->query('state')) && $request->query('state') !== '') {
            $query->where('state', (string) $request->query('state'));
        }
        if ($request->boolean('needs_review')) {
            $query->where('needs_review', true);
        }
        $page = $query->cursorPaginate(50);

        return response()->json([
            'data' => collect($page->items())->map(fn ($t) => (new AdminTransferResource($t))->resolve())->all(),
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }

    public function show(string $uuid): JsonResponse
    {
        $transfer = PrivateSendTransfer::query()->where('uuid', $uuid)->firstOrFail();
        $data = (new AdminTransferResource($transfer))->resolve();
        $data['events'] = $transfer->events()->get(['seq', 'from_state', 'to_state', 'event_type', 'source', 'provider_status_raw', 'actor', 'reason_code', 'occurred_at'])
            ->map(fn ($e) => [
                'seq' => $e->seq, 'from' => $e->from_state, 'to' => $e->to_state, 'type' => $e->event_type, 'source' => $e->source,
                'provider_status' => $e->provider_status_raw, 'actor' => $e->actor, 'reason' => $e->reason_code, 'at' => $e->occurred_at->toIso8601String(),
            ])->all();
        $data['cases'] = PrivateSendReconciliationRecord::query()->where('transfer_id', $transfer->id)->orderByDesc('id')->get()
            ->map(fn ($r) => (new ReconciliationRecordResource($r))->resolve())->all();

        return response()->json($data);
    }

    public function reconciliation(Request $request): JsonResponse
    {
        $query = PrivateSendReconciliationRecord::query()->with('transfer:id,uuid')->orderByDesc('id');
        $status = (string) $request->query('status', 'open');
        if (in_array($status, ['open', 'investigating', 'resolved', 'dismissed'], true)) {
            $query->where('status', $status);
        }
        $page = $query->cursorPaginate(50);

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => (new ReconciliationRecordResource($r))->resolve())->all(),
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }
}
