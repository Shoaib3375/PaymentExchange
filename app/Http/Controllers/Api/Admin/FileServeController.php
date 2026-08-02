<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class FileServeController extends Controller
{
    public function serve(Request $request, string $disk, string $path): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        // Only allow serving from known private disks
        abort_unless(in_array($disk, ['local', 'private'], true), 404);

        $filePath = base64_decode($path);

        abort_unless(Storage::disk($disk)->exists($filePath), 404);

        return Storage::disk($disk)->response($filePath);
    }
}
