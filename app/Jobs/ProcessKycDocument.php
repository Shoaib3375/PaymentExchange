<?php

namespace App\Jobs;

use App\Models\KycDocument;
use App\Services\ScreeningService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Process an uploaded KYC document through the screening service.
 *
 * The screening service currently uses a stub implementation that
 * returns 'clear' for all documents. Replace ScreeningService::screenKycDocument()
 * with a real provider API call (Onfido, Jumio, etc.) before production.
 *
 * On a non-clear result, the screening service automatically opens a RiskCase
 * for manual review.
 */
class ProcessKycDocument implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $backoff = 60;

    public function __construct(
        public readonly KycDocument $kycDocument,
    ) {}

    public function handle(ScreeningService $screening): void
    {
        Log::info("ProcessKycDocument: processing document #{$this->kycDocument->id} (type: {$this->kycDocument->type}) for user #{$this->kycDocument->user_id}");

        $result = $screening->screenKycDocument($this->kycDocument);

        // If the screening flags the document, leave it in 'pending' for admin review.
        // If clear, it still requires admin approval — screening is a pre-filter only.
        if ($result->isMatch()) {
            Log::warning("ProcessKycDocument: document #{$this->kycDocument->id} flagged as MATCH — risk case opened, pending admin review.");
        } elseif ($result->needsReview()) {
            Log::info("ProcessKycDocument: document #{$this->kycDocument->id} flagged for REVIEW — pending admin review.");
        } else {
            Log::info("ProcessKycDocument: document #{$this->kycDocument->id} screened CLEAR — pending admin approval.");
        }
    }
}
