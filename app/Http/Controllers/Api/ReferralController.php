<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ReferralService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReferralController extends Controller
{
    public function __construct(
        private ReferralService $referralService
    ) {}

    /**
     * Get the authenticated user's referral statistics and earnings.
     */
    public function index(Request $request): JsonResponse
    {
        $stats = $this->referralService->getUserStats($request->user());

        return response()->json(['data' => $stats]);
    }
}
