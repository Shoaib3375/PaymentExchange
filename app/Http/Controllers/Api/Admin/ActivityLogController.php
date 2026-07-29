<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Activitylog\Models\Activity;

class ActivityLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $logs = Activity::with('causer')
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 50))
            ->through(fn (Activity $a) => [
                'id' => $a->id,
                'description' => $a->description,
                'causer' => $a->causer?->name,
                'subject_type' => class_basename($a->subject_type ?? ''),
                'subject_id' => $a->subject_id,
                'properties' => $a->properties,
                'created_at' => $a->created_at,
            ]);

        return response()->json($logs);
    }
}
