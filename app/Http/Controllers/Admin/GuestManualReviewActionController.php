<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\GuestReview\GuestManualReviewWorkflowService;
use App\Domain\GuestReview\GuestReviewCasePresenter;
use App\Domain\GuestReview\GuestReviewException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Action endpoints of the guest manual-review operator workflow. Each is idempotent (the case state is the natural
 * key: repeating an action that is already in effect answers 200 {unchanged:true} with no new transition or audit row).
 * Refusals use stable codes: 403 for separation-of-duties and permission, 422 for invalid input or transition.
 *
 * Notes must not contain personal data. Nothing here moves money; refund actions record evidence only.
 */
class GuestManualReviewActionController
{
    private const INPUT_KEYS = [
        'note', 'reason_code', 'decision', 'owner_id', 'assignee_id',
        'asset', 'network', 'amount', 'destination', 'tx_ref', 'executed_amount',
    ];

    public function __construct(
        private readonly GuestManualReviewWorkflowService $service,
        private readonly GuestReviewCasePresenter $presenter,
    ) {}

    public function assign(Request $r, string $id): JsonResponse
    {
        return $this->act('assign', $r, $id);
    }

    public function review(Request $r, string $id): JsonResponse
    {
        return $this->act('review', $r, $id);
    }

    public function escalate(Request $r, string $id): JsonResponse
    {
        return $this->act('escalate', $r, $id);
    }

    public function complianceDecision(Request $r, string $id): JsonResponse
    {
        return $this->act('compliance_decision', $r, $id);
    }

    public function recommendRefund(Request $r, string $id): JsonResponse
    {
        return $this->act('recommend_refund', $r, $id);
    }

    public function approveRefund(Request $r, string $id): JsonResponse
    {
        return $this->act('approve_refund', $r, $id);
    }

    public function rejectRefund(Request $r, string $id): JsonResponse
    {
        return $this->act('reject_refund', $r, $id);
    }

    public function recordRefund(Request $r, string $id): JsonResponse
    {
        return $this->act('record_refund', $r, $id);
    }

    public function cancel(Request $r, string $id): JsonResponse
    {
        return $this->act('cancel', $r, $id);
    }

    public function resolve(Request $r, string $id): JsonResponse
    {
        return $this->act('resolve', $r, $id);
    }

    private function act(string $action, Request $request, string $id): JsonResponse
    {
        try {
            $result = $this->service->perform($action, $id, $request->user(), $request->only(self::INPUT_KEYS));
        } catch (GuestReviewException $e) {
            return response()->json($e->toArray(), $e->status);
        }

        return response()->json([
            'unchanged' => $result['unchanged'],
            'case' => $this->presenter->format($result['case'], detailed: true),
        ]);
    }
}
