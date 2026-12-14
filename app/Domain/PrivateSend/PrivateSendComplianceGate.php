<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use App\Domain\Compliance\ScreeningDecision;
use App\Domain\Monitoring\Screening\SanctionsScreeningInterface;
use App\Domain\Monitoring\Screening\ScreeningResult;
use App\Domain\Monitoring\Screening\ScreeningSubject;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Always-required, fail-closed sanctions gate for Private Send (proposal 6.3).
 *
 * The shared gate returns PROCEED for any product that is not listed in a shared config list, which is empty by
 * default, so it would fail open. This gate hard-codes "required". It uses the same container binding, so a real
 * vendor driver installed there is picked up with no code change.
 *
 * PROCEED only on a definitive 'clear' from a non-null driver. Exception, timeout, 'error', 'not_screened', an unknown
 * status and the null driver all PAUSE. 'hit' pauses. The one exception: in mock and sandbox mode the null driver is
 * allowed so tests and staging can run (the transfer stores compliance_driver = 'null', and the live path refuses it).
 *
 * The subject carries the address hash only (decision 6 is open: a real vendor needs the clear address).
 */
final class PrivateSendComplianceGate
{
    public function __construct(private readonly SanctionsScreeningInterface $screening) {}

    public function subjectFor(string $quoteUuid, string $addressHash, string $assetCode, string $network, ?string $country): ScreeningSubject
    {
        return new ScreeningSubject($quoteUuid, $addressHash, $assetCode, $network, $country);
    }

    public function evaluate(ScreeningSubject $subject): ScreeningDecision
    {
        $driver = $this->driverName();
        $nullAllowed = in_array(PrivateSendFlags::mode(), [PrivateSendFlags::MODE_MOCK, PrivateSendFlags::MODE_SANDBOX], true);

        if ($driver === 'null' && $nullAllowed) {
            return new ScreeningDecision(ScreeningDecision::PROCEED, 'null', 'null_driver_non_live');
        }

        $started = hrtime(true);
        try {
            $result = $this->screening->screen($subject);
        } catch (Throwable $e) {
            // Class name only: a vendor exception message may contain request data.
            Log::warning('private_send.screening.unavailable', ['subject' => $subject->subjectId, 'error_class' => $e::class]);

            return new ScreeningDecision(ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE, 'unknown', 'exception');
        }

        $elapsedMs = intdiv(hrtime(true) - $started, 1_000_000);
        if ($elapsedMs > (int) config('private_send.compliance.timeout_ms', 10000)) {
            Log::warning('private_send.screening.unavailable', ['subject' => $subject->subjectId, 'detail' => 'timeout']);

            return new ScreeningDecision(ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE, $result->driver, 'timeout');
        }

        if ($result->driver === 'null' || $result->status === ScreeningResult::NOT_SCREENED) {
            return new ScreeningDecision(ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE, $result->driver, 'not_screened');
        }
        if ($result->status === ScreeningResult::CLEAR) {
            return new ScreeningDecision(ScreeningDecision::PROCEED, $result->driver, 'clear');
        }
        if ($result->status === ScreeningResult::HIT) {
            Log::warning('private_send.screening.hit', ['subject' => $subject->subjectId, 'driver' => $result->driver]);

            return new ScreeningDecision(ScreeningDecision::PAUSE_SCREENING_HIT, $result->driver, 'hit');
        }

        return new ScreeningDecision(ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE, $result->driver, 'unknown_status');
    }

    private function driverName(): string
    {
        try {
            return $this->screening->driver();
        } catch (Throwable) {
            return 'unknown';
        }
    }
}
