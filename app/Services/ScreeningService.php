<?php

namespace App\Services;

use App\Models\KycDocument;
use App\Models\OutboxEvent;
use App\Models\RiskCase;
use App\Models\ScreeningResult;
use App\Models\User;
use App\Services\OutboxEventFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * ScreeningService — KYC/AML screening checks.
 *
 * This service provides a structured interface for running screening checks.
 * The current implementation uses an "internal" stub — it logs, records the
 * result, and flags for manual review.
 *
 * To integrate a real provider (e.g. ComplyAdvantage, Elliptic, Chainalysis):
 *   1. Implement the actual API call in the respective method.
 *   2. Parse the provider response into the standard result shape.
 *   3. Update the 'provider' field on the ScreeningResult.
 *
 * Rules (09_risk_compliance.md):
 *   - Flags do not automatically mean wrongdoing — they create a review case.
 *   - Never bypass KYC/AML controls.
 *   - Audit all screening results.
 */
class ScreeningService
{
    /**
     * Screen a KYC document.
     * Called by ProcessKycDocument job when a document is uploaded.
     *
     * Returns the ScreeningResult — caller decides what to do based on result.
     */
    public function screenKycDocument(KycDocument $document): ScreeningResult
    {
        Log::info("ScreeningService: screening KYC document #{$document->id} (type: {$document->type}) for user #{$document->user_id}");

        // ── Stub: replace with real provider API call ────────────────────────
        // Real implementation would:
        //   1. Send document to ID verification provider (Onfido, Jumio, etc.)
        //   2. Parse response (match / no-match / requires-review)
        //   3. Return structured result
        $result = $this->stubScreeningResult('kyc_document', $document->id);

        $screening = ScreeningResult::create([
            'subject_type' => 'user',
            'subject_id'   => $document->user_id,
            'provider'     => 'internal_stub',
            'check_type'   => 'kyc_document',
            'result'       => $result['result'],
            'risk_score'   => $result['risk_score'],
            'raw_response' => ['document_id' => $document->id, 'stub' => true],
            'notes'        => 'Stub result — replace with real provider integration.',
            'screened_at'  => now(),
        ]);

        Log::info("ScreeningService: KYC document #{$document->id} screened — result: {$result['result']}");

        return $screening;
    }

    /**
     * Run a sanctions screening check on a user.
     */
    public function screenUserSanctions(User $user): ScreeningResult
    {
        Log::info("ScreeningService: sanctions screening for user #{$user->id}");

        // Stub — replace with ComplyAdvantage / Chainalysis / etc.
        $result = $this->stubScreeningResult('sanctions', $user->id);

        $screening = ScreeningResult::create([
            'subject_type' => 'user',
            'subject_id'   => $user->id,
            'provider'     => 'internal_stub',
            'check_type'   => 'sanctions',
            'result'       => $result['result'],
            'risk_score'   => $result['risk_score'],
            'raw_response' => ['stub' => true],
            'notes'        => 'Stub result.',
            'screened_at'  => now(),
        ]);

        if (! $screening->isClear()) {
            $this->openRiskCase($user, null, "Sanctions screening returned '{$result['result']}' for user #{$user->id}.", 'high');
        }

        return $screening;
    }

    /**
     * Screen a blockchain wallet address (e.g. deposit address from customer).
     */
    public function screenWalletAddress(User $user, string $address, string $network): ScreeningResult
    {
        Log::info("ScreeningService: wallet screening address={$address} network={$network} user={$user->id}");

        // Stub — replace with Elliptic / Chainalysis / etc.
        $result = $this->stubScreeningResult('wallet', $user->id);

        $screening = ScreeningResult::create([
            'subject_type' => 'user',
            'subject_id'   => $user->id,
            'provider'     => 'internal_stub',
            'check_type'   => 'wallet_address',
            'result'       => $result['result'],
            'risk_score'   => $result['risk_score'],
            'raw_response' => ['address' => $address, 'network' => $network, 'stub' => true],
            'notes'        => 'Stub result.',
            'screened_at'  => now(),
        ]);

        if ($screening->isMatch()) {
            $this->openRiskCase($user, null, "Wallet address screening MATCH: {$address} on {$network}.", 'critical');
        }

        return $screening;
    }

    /**
     * Open a risk case for manual review.
     */
    public function openRiskCase(
        User $user,
        ?int $orderId,
        string $reason,
        string $severity = 'medium',
    ): RiskCase {
        return DB::transaction(function () use ($user, $orderId, $reason, $severity): RiskCase {
            $case = RiskCase::create([
                'user_id'  => $user->id,
                'order_id' => $orderId,
                'reason'   => $reason,
                'severity' => $severity,
                'status'   => 'open',
            ]);

            Log::warning("ScreeningService: risk case #{$case->uuid} opened for user #{$user->id} — {$reason}");

            OutboxEvent::create([
                'event_id'   => (string) Str::uuid(),
                'event_type' => 'risk_case.opened',
                'payload'    => OutboxEventFactory::riskCaseOpened($case),
            ]);

            return $case;
        });
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Stub screening result — always returns 'clear' in development.
     * Replace with real provider API response parsing in production.
     */
    private function stubScreeningResult(string $type, int $subjectId): array
    {
        return [
            'result'     => 'clear',
            'risk_score' => '0.00',
        ];
    }
}
