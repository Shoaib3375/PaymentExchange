<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\SupportTicketResource;
use App\Http\Resources\TicketMessageResource;
use App\Models\SupportTicket;
use App\Models\TicketMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SupportTicketController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = SupportTicket::with('user');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $tickets = $query->orderByDesc('updated_at')->paginate($request->integer('per_page', 20));

        return response()->json(SupportTicketResource::collection($tickets)->response()->getData(true));
    }

    public function show(SupportTicket $supportTicket): JsonResponse
    {
        $supportTicket->load(['user', 'messages']);

        return response()->json(['data' => new SupportTicketResource($supportTicket)]);
    }

    public function reply(Request $request, SupportTicket $supportTicket): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string']]);

        $message = TicketMessage::create([
            'ticket_id' => $supportTicket->id,
            'sender_type' => 'admin',
            'sender_id' => $request->user()->id,
            'body' => $data['body'],
            'created_at' => now(),
        ]);

        $supportTicket->touch();

        return response()->json(['data' => new TicketMessageResource($message)], 201);
    }

    public function close(SupportTicket $supportTicket): JsonResponse
    {
        $supportTicket->update(['status' => 'closed']);

        return response()->json(['data' => new SupportTicketResource($supportTicket->fresh()->load('user'))]);
    }
}
