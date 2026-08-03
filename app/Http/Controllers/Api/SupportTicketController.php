<?php

namespace App\Http\Controllers\Api;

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
        $tickets = $request->user()->supportTickets()
            ->withCount('messages')
            ->orderByDesc('updated_at')
            ->paginate($request->integer('per_page', 15));

        return response()->json(SupportTicketResource::collection($tickets)->response()->getData(true));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string'],
        ]);

        $ticket = SupportTicket::create([
            'user_id' => $request->user()->id,
            'subject' => $data['subject'],
            'status' => 'open',
        ]);

        TicketMessage::create([
            'ticket_id' => $ticket->id,
            'sender_type' => 'user',
            'sender_id' => $request->user()->id,
            'body' => $data['body'],
            'created_at' => now(),
        ]);

        $ticket->load('messages');

        return response()->json(['data' => new SupportTicketResource($ticket)], 201);
    }

    public function show(Request $request, SupportTicket $supportTicket): JsonResponse
    {
        if ($supportTicket->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $supportTicket->load(['messages', 'user']);

        return response()->json(['data' => new SupportTicketResource($supportTicket)]);
    }

    public function addMessage(Request $request, SupportTicket $supportTicket): JsonResponse
    {
        if ($supportTicket->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $data = $request->validate([
            'body' => ['required', 'string'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf,gif,webp', 'max:5120'],
        ]);

        $attachmentPath = $request->hasFile('attachment')
            ? $request->file('attachment')->store('ticket-attachments', 'local')
            : null;

        $message = TicketMessage::create([
            'ticket_id' => $supportTicket->id,
            'sender_type' => 'user',
            'sender_id' => $request->user()->id,
            'body' => $data['body'],
            'attachment_path' => $attachmentPath,
            'created_at' => now(),
        ]);

        $supportTicket->touch();

        return response()->json(['data' => new TicketMessageResource($message)], 201);
    }
}
