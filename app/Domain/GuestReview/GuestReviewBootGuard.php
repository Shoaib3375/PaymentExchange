<?php

declare(strict_types=1);

namespace App\Domain\GuestReview;

use App\Services\OrderManualReviewService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Loud warning when GUEST_MANUAL_REVIEW_ENABLED is true while readiness items are not PASS.
 *
 * It does NOT block: whether to refuse to boot is the owner's behavior decision. A critical log line is written
 * at most once per distinct set of failing items per TTL window (cache add), so a process restart or deploy
 * with the same gaps does not spam, and a new gap logs again. With the flag off (default) it does nothing.
 */
final class GuestReviewBootGuard
{
    public const TTL_SECONDS = 6 * 3600;

    /** @return bool true when a critical line was written by this call */
    public static function run(): bool
    {
        if (! OrderManualReviewService::enabled()) {
            return false;
        }

        try {
            $gaps = collect((new GuestReviewReadiness)->nonFlagChecks())
                ->filter(fn (array $i) => $i['status'] !== GuestReviewReadiness::PASS)
                ->map(fn (array $i) => $i['key'].'='.$i['status'])->values()->all();

            if ($gaps === []) {
                return false;
            }
            if (! Cache::add('guest_review:boot_guard:'.sha1(implode('|', $gaps)), 1, self::TTL_SECONDS)) {
                return false;
            }

            Log::critical('GUEST_MANUAL_REVIEW_ENABLED is true but the readiness checklist is not complete. Not blocking (owner decision). Run fintech:guest-manual-review-readiness.', [
                'gaps' => $gaps,
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::error('guest review boot guard could not evaluate readiness', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
