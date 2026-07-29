<?php

namespace App\Jobs;

use App\Models\Broadcast;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;

class SendBroadcast implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     */
    public function __construct(public Broadcast $broadcast) {}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $channels = $this->broadcast->channels;
        $title = $this->broadcast->title;
        $messageText = $this->broadcast->message;

        User::where('is_admin', false)
            ->where('status', 'active')
            ->chunk(200, function ($users) use ($channels, $title, $messageText) {
                // 1. In-App Notifications
                if (in_array('in_app', $channels, true)) {
                    $rows = $users->map(fn (User $u) => [
                        'user_id' => $u->id,
                        'type' => 'system',
                        'title' => $title,
                        'body' => $messageText,
                        'created_at' => now(),
                    ])->all();

                    UserNotification::insert($rows);
                }

                // 2. Email Notifications
                if (in_array('email', $channels, true)) {
                    foreach ($users as $user) {
                        try {
                            Mail::raw($messageText, function ($message) use ($user, $title) {
                                $message->to($user->email)->subject($title);
                            });
                        } catch (\Exception $e) {
                            Log::warning("Failed broadcast email for user {$user->email}: " . $e->getMessage());
                        }
                    }
                }

                // 3. SMS Notifications (Simulation)
                if (in_array('sms', $channels, true)) {
                    foreach ($users as $user) {
                        if ($user->phone) {
                            Log::info("SMS Broadcast sent to {$user->phone}: {$title} - {$messageText}");
                        }
                    }
                }
            });
    }
}
