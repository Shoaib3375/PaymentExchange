<?php

namespace App\Jobs;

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

    /**
     * Create a new job instance.
     */
    public function __construct(
        public ExchangeRequest $request,
        public string $type,
        public string $title,
        public string $body
    ) {}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        if (! $this->request->user_id) {
            return;
        }

        $user = $this->request->user;
        if (! $user) {
            return;
        }

        // 1. Create In-App Notification record
        UserNotification::create([
            'user_id' => $user->id,
            'type' => $this->type,
            'title' => $this->title,
            'body' => $this->body,
        ]);

        // 2. Send Email alert (logged in Laravel log by default)
        try {
            Mail::raw($this->body, function ($message) use ($user) {
                $message->to($user->email)
                    ->subject($this->title);
            });
            Log::info("Email notification sent to {$user->email} for Exchange {$this->request->reference}");
        } catch (\Exception $e) {
            Log::error("Failed to send email notification to {$user->email}: " . $e->getMessage());
        }
    }
}
