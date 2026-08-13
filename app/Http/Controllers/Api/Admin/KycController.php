<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\KycDocumentResource;
use App\Models\KycDocument;
use App\Models\UserNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KycController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = KycDocument::with('user', 'reviewer');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $documents = $query->orderByDesc('created_at')->paginate($request->integer('per_page', 20));

        return response()->json(KycDocumentResource::collection($documents)->response()->getData(true));
    }

    public function approve(Request $request, KycDocument $kycDocument): JsonResponse
    {
        $kycDocument->update([
            'status' => 'approved',
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'rejection_reason' => null,
        ]);

        $user = $kycDocument->user;
        $pending = $user->kycDocuments()->where('status', 'pending')->exists();

        if (! $pending) {
            $user->update(['kyc_status' => 'approved']);
            UserNotification::create([
                'user_id' => $user->id,
                'type' => 'kyc_approved',
                'title' => 'KYC approved',
                'body' => 'Your identity verification has been approved.',
            ]);
        }

        activity()->performedOn($kycDocument)->causedBy($request->user())->log('KYC approved');

        return response()->json(['data' => new KycDocumentResource($kycDocument->fresh()->load('user'))]);
    }

    public function reject(Request $request, KycDocument $kycDocument): JsonResponse
    {
        $data = $request->validate(['rejection_reason' => ['required', 'string', 'max:500']]);

        $kycDocument->update([
            'status' => 'rejected',
            'rejection_reason' => $data['rejection_reason'],
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        $user = $kycDocument->user;
        $user->update(['kyc_status' => 'rejected']);

        UserNotification::create([
            'user_id' => $user->id,
            'type' => 'kyc_rejected',
            'title' => 'KYC rejected',
            'body' => $data['rejection_reason'],
        ]);

        activity()->performedOn($kycDocument)->causedBy($request->user())->log('KYC rejected');

        return response()->json(['data' => new KycDocumentResource($kycDocument->fresh()->load('user'))]);
    }
}
