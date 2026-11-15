<?php

namespace App\Jobs;

use App\Mail\ExchangeStatusEmail;
use App\Models\ExchangeRequest;
use App\Models\UserNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;

class SendExchangeStatusNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public ExchangeRequest $request,
        public string $type,
        public string $title,
        public string $body
    ) {}

    public function handle(): void
    {
        if (! $this->request->user_id) {
            return;
        }

        $user = $this->request->user;
        if (! $user) {
            return;
        }

        // 1. In-app notification
        UserNotification::create([
            'user_id' => $user->id,
            'type'    => $this->type,
            'title'   => $this->title,
            'body'    => $this->body,
        ]);

        // 2. Branded HTML email
        try {
            Mail::to($user->email)->queue(
                new ExchangeStatusEmail($user, $this->request, $this->title, $this->body)
            );
            Log::info("Exchange status email queued for {$user->email} — {$this->request->reference}");
        } catch (\Throwable $e) {
            Log::error("Failed to queue exchange email for {$user->email}: " . $e->getMessage());
        }
    }
}
