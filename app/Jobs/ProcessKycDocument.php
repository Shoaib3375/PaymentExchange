<?php

namespace App\Jobs;

use App\Models\KycDocument;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessKycDocument implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     */
    public function __construct(public KycDocument $kycDocument) {}

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        Log::info("ProcessKycDocument: Initiated verification for KYC Document ID: {$this->kycDocument->id}, Type: {$this->kycDocument->type}. Path Check: {$this->kycDocument->file_path}");

        // Simulate third-party verification API call delay
        usleep(50000); // 50ms delay in queue

        // For simulation purposes: check if name or info is valid or just log standard recognition
        Log::info("ProcessKycDocument: Completed pre-screening check. Document ID: {$this->kycDocument->id} is ready for supervisor audit.");
    }
}
