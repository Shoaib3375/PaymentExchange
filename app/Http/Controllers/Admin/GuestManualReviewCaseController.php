<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\GuestReview\GuestReviewCasePresenter;
use App\Domain\GuestReview\Models\GuestReviewCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Read endpoints of the guest manual-review operator workflow (permission view-guest-manual-review).
 * Responses carry the order uuid reference, ids, roles, codes and decimal strings only.
 */
class GuestManualReviewCaseController
{
    public function index(Request $request, GuestReviewCasePresenter $presenter): JsonResponse
    {
        $query = GuestReviewCase::query()->orderBy('opened_at');
        if ($request->filled('state')) {
            $query->where('state', (string) $request->input('state'));
        }
        if ($request->filled('order_reference')) {
            $query->where('order_uuid', (string) $request->input('order_reference'));
        }
        $page = $query->paginate(min(100, max(1, (int) $request->input('per_page', 25))));

        return response()->json([
            'data' => $page->getCollection()->map(fn (GuestReviewCase $c) => $presenter->format($c))->values()->all(),
            'meta' => ['current_page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }

    public function show(string $id, GuestReviewCasePresenter $presenter): JsonResponse
    {
        $case = Str::isUuid($id) ? GuestReviewCase::where('uuid', $id)->first() : null;
        if ($case === null) {
            return response()->json(['code' => 'GUEST_REVIEW_CASE_NOT_FOUND', 'message' => 'Guest review case not found.'], 404);
        }

        return response()->json($presenter->format($case, detailed: true));
    }

    public function dashboard(GuestReviewCasePresenter $presenter): JsonResponse
    {
        return response()->json($presenter->dashboard());
    }
}
