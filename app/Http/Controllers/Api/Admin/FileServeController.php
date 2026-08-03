<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class FileServeController extends Controller
{
    public function serve(Request $request, string $disk, string $path): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        abort_unless(in_array($disk, ['local', 'private'], true), 404);

        $filePath = base64_decode($path, true);

        abort_if($filePath === false || str_contains($filePath, '..') || str_starts_with($filePath, '/'), 404);

        abort_unless(Storage::disk($disk)->exists($filePath), 404);

        return Storage::disk($disk)->response($filePath);
    }
}
