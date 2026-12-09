<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\KycDocumentResource;
use App\Mail\KycApprovedEmail;
use App\Mail\KycRejectedEmail;
use App\Models\KycDocument;
use App\Models\OutboxEvent;
use App\Models\UserNotification;
use App\Services\IdentityDocuments\LegacyIdentityDocumentAccess;
use App\Services\IdentityDocuments\LegacyIdentityDocumentEvents;
use App\Services\OutboxEventFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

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

    /** Guest exchange ID documents (separate from user KYC) */
    public function guestDocuments(Request $request): JsonResponse
    {
        // Optional permission gate (fintech.guest.identity_documents.restrict_access, default false = unchanged).
        if (! app(LegacyIdentityDocumentAccess::class)->allows($request->user())) {
            return response()->json(['message' => 'Forbidden. Identity document access requires the view-guest-identity-documents permission.'], 403);
        }
        app(LegacyIdentityDocumentEvents::class)->record('identity-document-access', 'document_list_viewed', 'access', null, [], $request->user()?->id, true);

        $query = \App\Models\GuestExchange::with(['giveCurrency', 'receiveCurrency'])
            ->whereNotNull('id_document_path')
            ->orderByDesc('created_at');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $guests = $query->paginate($request->integer('per_page', 20));

        $data = $guests->getCollection()->map(fn ($g) => [
            'id'             => $g->id,
            'reference'      => $g->reference ?? ('GUEST-' . $g->id),
            'full_name'      => $g->full_name,
            'email'          => $g->email,
            'status'         => $g->status,
            'give_currency'  => $g->giveCurrency?->code,
            'receive_currency' => $g->receiveCurrency?->code,
            'amount'         => $g->amount,
            'submitted_at'   => $g->created_at,
            'id_document_url' => $g->id_document_path
                ? url('/api/v1/admin/files/local/' . base64_encode($g->id_document_path))
                : null,
            'payment_proof_url' => $g->payment_proof_path
                ? url('/api/v1/admin/files/local/' . base64_encode($g->payment_proof_path))
                : null,
        ]);

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $guests->currentPage(),
                'last_page'    => $guests->lastPage(),
                'total'        => $guests->total(),
            ],
        ]);
    }

    public function approve(Request $request, KycDocument $kycDocument): JsonResponse
    {
        DB::transaction(function () use ($request, $kycDocument) {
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
                Mail::to($user->email)->queue(new KycApprovedEmail($user));
            }

            OutboxEvent::create([
                'event_id'   => (string) Str::uuid(),
                'event_type' => 'kyc.approved',
                'payload'    => OutboxEventFactory::kycApproved($kycDocument, $request->user()->id),
            ]);
        });

        activity()->performedOn($kycDocument)->causedBy($request->user())->log('KYC approved');

        return response()->json(['data' => new KycDocumentResource($kycDocument->fresh()->load('user'))]);
    }

    public function reject(Request $request, KycDocument $kycDocument): JsonResponse
    {
        $data = $request->validate(['rejection_reason' => ['required', 'string', 'max:500']]);

        DB::transaction(function () use ($request, $kycDocument, $data) {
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
            Mail::to($user->email)->queue(new KycRejectedEmail($user, $data['rejection_reason']));

            OutboxEvent::create([
                'event_id'   => (string) Str::uuid(),
                'event_type' => 'kyc.rejected',
                'payload'    => OutboxEventFactory::kycRejected($kycDocument, $data['rejection_reason']),
            ]);
        });

        activity()->performedOn($kycDocument)->causedBy($request->user())->log('KYC rejected');

        return response()->json(['data' => new KycDocumentResource($kycDocument->fresh()->load('user'))]);
    }
}
