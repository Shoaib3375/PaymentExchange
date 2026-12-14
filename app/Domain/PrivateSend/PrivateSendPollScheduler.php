<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use App\Domain\PrivateSend\Enums\TransferState;
use Carbon\CarbonImmutable;
use Closure;

/**
 * next_sync_at computation (proposal 4.5): cadence per state, jitter of plus or minus 20 percent, error backoff.
 * Integer arithmetic only.
 */
final class PrivateSendPollScheduler
{
    /** @param Closure(int, int): int|null $random returns an int in [min, max]; injectable for tests */
    public function __construct(private readonly ?Closure $random = null) {}

    /** Base interval in seconds, or null when the state is not polled. */
    public function baseInterval(TransferState $state, int $ageSeconds): ?int
    {
        return match ($state) {
            TransferState::AwaitingDeposit => $ageSeconds < 600 ? 30 : ($ageSeconds < 3600 ? 60 : 300),
            TransferState::DepositDetected, TransferState::Processing, TransferState::PayoutPending => $ageSeconds < 900 ? 30 : 60,
            TransferState::ProviderReview, TransferState::RefundPending => 300,
            TransferState::Expired => 1800,
            TransferState::Failed => 3600,
            default => null,
        };
    }

    /** Exponential backoff after errors: min(max, 60 * 2^count). */
    public function backoffSeconds(int $errorCount): int
    {
        $max = (int) config('private_send.polling.error_backoff_max_seconds', 1800);
        $exp = min(max($errorCount, 0), 10);

        return min($max, 60 * (2 ** $exp));
    }

    public function jitter(int $seconds): int
    {
        $pct = (int) config('private_send.polling.jitter_percent', 20);
        $r = $this->random ? ($this->random)(-$pct, $pct) : random_int(-$pct, $pct);

        return max(1, intdiv($seconds * (100 + $r), 100));
    }

    /**
     * @param  int|null  $retryAfterSeconds  provider Retry-After when present (429)
     */
    public function next(TransferState $state, int $ageSeconds, int $errorCount, CarbonImmutable $now, ?int $retryAfterSeconds = null): ?CarbonImmutable
    {
        $base = $this->baseInterval($state, $ageSeconds);
        if ($base === null) {
            return null;
        }

        if ($retryAfterSeconds !== null) {
            return $now->addSeconds(max(1, $retryAfterSeconds));
        }

        $seconds = $errorCount > 0 ? $this->backoffSeconds($errorCount) : $base;

        return $now->addSeconds($this->jitter($seconds));
    }
}
