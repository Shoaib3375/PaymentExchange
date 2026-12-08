<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\IdentityDocuments\LegacyIdentityDocumentAccess;
use App\Services\IdentityDocuments\LegacyIdentityDocumentCrypto;
use App\Services\IdentityDocuments\LegacyIdentityDocumentEvents;
use App\Services\IdentityDocuments\LegacyIdentityDocumentStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;

class FileServeController extends Controller
{
    public function serve(Request $request, string $disk, string $path)
    {
        // Validate disk
        if (!in_array($disk, ['local', 'private'])) {
            return response('Invalid disk', 404);
        }

        // Decode path
        $filePath = base64_decode($path, true);
        if ($filePath === false) {
            return response('Invalid path encoding', 400);
        }

        // Security checks
        if (str_contains($filePath, '..') || str_starts_with($filePath, '/')) {
            return response('Invalid path', 400);
        }

        // Legacy identity documents: optional permission gate (default off) and access audit event.
        $docs = app(LegacyIdentityDocumentStore::class);
        $isIdentityDoc = $disk === (string) config('fintech.guest.identity_documents.disk', 'local') && $docs->isDocumentPath($filePath);
        if ($isIdentityDoc) {
            if (! app(LegacyIdentityDocumentAccess::class)->allows($request->user())) {
                return response()->json(['message' => 'Forbidden. Identity document access requires the view-guest-identity-documents permission.'], 403);
            }
            app(LegacyIdentityDocumentEvents::class)->record('identity-document-access', 'document_served', 'access', $docs->hash($filePath), [], $request->user()?->id, true);
        }

        // Check if file exists
        if (!Storage::disk($disk)->exists($filePath)) {
            return response('File not found', 404);
        }

        try {
            // Get file
            $content = Storage::disk($disk)->get($filePath);
            if ($isIdentityDoc) {
                // Files encrypted by fintech:guest-documents-encrypt are decrypted transparently; plain files are unchanged.
                $content = app(LegacyIdentityDocumentCrypto::class)->decryptIfEncrypted($content);
            }
            $filename = basename($filePath);
            
            // Try to determine MIME type from extension first
            $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
            $mimeType = $this->getMimeType($ext);
            
            // If no extension, try to detect from file content
            if ($ext === '' || $mimeType === 'application/octet-stream') {
                $mimeType = $this->detectMimeTypeFromContent($content, $ext);
            }

            return response($content)
                ->header('Content-Type', $mimeType)
                ->header('Content-Disposition', 'inline; filename="' . $filename . '"')
                ->header('Cache-Control', 'private, max-age=3600');
        } catch (\Exception $e) {
            \Log::error('FileServeController error', [
                'path' => $filePath,
                'disk' => $disk,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return response('Error serving file: ' . $e->getMessage(), 500);
        }
    }

    private function getMimeType($ext)
    {
        $mimeTypes = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'pdf' => 'application/pdf',
            'txt' => 'text/plain',
            'zip' => 'application/zip',
        ];

        return $mimeTypes[$ext] ?? 'application/octet-stream';
    }

    private function detectMimeTypeFromContent($content, $ext = '')
    {
        // Check magic bytes at start of file
        $bytes = substr($content, 0, 4);
        
        // JPEG: FF D8 FF
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        
        // PNG: 89 50 4E 47
        if (str_starts_with($bytes, "\x89PNG")) {
            return 'image/png';
        }
        
        // GIF: 47 49 46
        if (str_starts_with($bytes, "GIF")) {
            return 'image/gif';
        }
        
        // WebP: RIFF ... WEBP
        if (str_starts_with($bytes, "RIFF") && str_contains($content, "WEBP")) {
            return 'image/webp';
        }
        
        // PDF: 25 50 44 46
        if (str_starts_with($bytes, "%PDF")) {
            return 'application/pdf';
        }
        
        // Fallback: try extension if available
        if ($ext !== '') {
            return $this->getMimeType($ext);
        }
        
        return 'application/octet-stream';
    }
}

