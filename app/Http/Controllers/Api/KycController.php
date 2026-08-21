<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\KycDocumentResource;
use App\Jobs\ProcessKycDocument;
use App\Models\KycDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KycController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $documents = $request->user()->kycDocuments()->orderByDesc('created_at')->get();

        return response()->json([
            'kyc_status' => $request->user()->kyc_status,
            'documents' => KycDocumentResource::collection($documents),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:national_id,passport,driving_license,selfie,address_proof'],
            'document' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf,webp', 'max:10240'],
        ]);

        $file = $request->file('document');
        // Store with original extension preserved
        $filename = $file->getClientOriginalName();
        $path = $file->storeAs('kyc', $filename, 'local');

        $doc = KycDocument::create([
            'user_id' => $request->user()->id,
            'type' => $data['type'],
            'file_path' => $path,
            'status' => 'pending',
        ]);

        ProcessKycDocument::dispatch($doc);

        if ($request->user()->kyc_status === 'none') {
            $request->user()->update(['kyc_status' => 'pending']);
        }

        return response()->json(['data' => new KycDocumentResource($doc)], 201);
    }
}
