<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\SendBroadcast;
use App\Models\Broadcast;
use App\Models\ExchangeRequest;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BroadcastController extends Controller
{
    public function index(): JsonResponse
    {
        $broadcasts = Broadcast::with('sender')->orderByDesc('sent_at')->limit(50)->get();

        return response()->json(['data' => $broadcasts]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string'],
            'channels' => ['required', 'array'],
            'channels.*' => ['in:in_app,email,sms'],
        ]);

        $broadcast = Broadcast::create([
            'title' => $data['title'],
            'message' => $data['message'],
            'channels' => $data['channels'],
            'sent_by' => $request->user()->id,
            'sent_at' => now(),
        ]);

        SendBroadcast::dispatch($broadcast);

        activity()->performedOn($broadcast)->causedBy($request->user())->log('Broadcast sent');

        return response()->json(['data' => $broadcast], 201);
    }
}
