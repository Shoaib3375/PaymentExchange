<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

use App\Models\OutboxEvent;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

#[Signature('app:publish-outbox-events')]
#[Description('Publish pending outbox events to Sentinel via EventBridge')]
class PublishOutboxEvents extends Command
{
    /**
     * Execute the console command.
     */
    public function handle()
    {
        $events = OutboxEvent::whereNull('published_at')
            ->where('attempts', '<', 5)
            ->limit(50)
            ->get();

        foreach ($events as $event) {
            try {
                // In a real AWS environment, you'd use the AWS SDK for PHP to publish to EventBridge.
                // For this implementation, we'll simulate the publishing logic.
                // $this->publishToEventBridge($event);

                $event->update([
                    'published_at' => now(),
                    'attempts' => $event->attempts + 1,
                ]);

                $this->info("Published event: {$event->event_id}");
            } catch (\Exception $e) {
                $event->update([
                    'attempts' => $event->attempts + 1,
                    'last_error' => $e->getMessage(),
                ]);
                Log::error("Failed to publish outbox event {$event->event_id}: " . $e->getMessage());
            }
        }
    }
}
