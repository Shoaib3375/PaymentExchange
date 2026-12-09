<?php

declare(strict_types=1);

namespace App\Domain\Compliance;

use App\Domain\Monitoring\Screening\SanctionsScreeningInterface;
use App\Domain\Monitoring\Screening\ScreeningResult;
use App\Domain\Monitoring\Screening\ScreeningSubject;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fail-closed screening gate. Decides PROCEED or PAUSE; it never moves money and never cancels or refunds.
 *
 * - Off (fintech.compliance.fail_closed.enabled = false, the default) or product not listed in
 *   fintech.compliance.sanctions.required_products (empty by default): PROCEED, driver not called.
 * - Required: PROCEED only on a definitive 'clear' from a non-null driver. The null driver, an exception,
 *   a timeout, 'error', 'not_screened' or any unknown status is PAUSE_SCREENING_UNAVAILABLE. A 'hit' is
 *   PAUSE_SCREENING_HIT. There is no path from "could not screen" to PROCEED.
 *
 * Which products are required is a legal decision for qualified counsel. Engineering ships the list empty.
 */
final class ScreeningGate
{
    public const PRODUCT_GUEST_ORDER = 'guest_order';

    public function __construct(private readonly SanctionsScreeningInterface $screening) {}

    public static function enabled(): bool
    {
        return (bool) config('fintech.compliance.fail_closed.enabled', false);
    }

    public static function requiredFor(string $product): bool
    {
        $list = config('fintech.compliance.sanctions.required_products', []);

        return self::enabled() && is_array($list) && in_array($product, $list, true);
    }

    public function evaluate(ScreeningSubject $subject, string $product): ScreeningDecision
    {
        if (! self::requiredFor($product)) {
            return new ScreeningDecision(ScreeningDecision::PROCEED, 'n/a', 'not_required');
        }

        $started = hrtime(true);
        try {
            $result = $this->screening->screen($subject);
        } catch (Throwable $e) {
            // Class name only: an exception message from a vendor client may contain request data.
            Log::warning('compliance.screening_gate.unavailable', ['product' => $product, 'subject' => $subject->subjectId, 'error_class' => $e::class]);

            return new ScreeningDecision(ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE, 'unknown', 'exception');
        }

        $timeout = config('fintech.compliance.fail_closed.timeout_seconds');
        if (is_numeric($timeout) && (hrtime(true) - $started) / 1e9 > (float) $timeout) {
            Log::warning('compliance.screening_gate.unavailable', ['product' => $product, 'subject' => $subject->subjectId, 'detail' => 'timeout']);

            return new ScreeningDecision(ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE, $result->driver, 'timeout');
        }

        if ($result->driver === 'null' || $result->status === ScreeningResult::NOT_SCREENED) {
            Log::warning('compliance.screening_gate.unavailable', ['product' => $product, 'subject' => $subject->subjectId, 'detail' => 'not_screened']);

            return new ScreeningDecision(ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE, $result->driver, 'not_screened');
        }

        if ($result->status === ScreeningResult::CLEAR) {
            return new ScreeningDecision(ScreeningDecision::PROCEED, $result->driver, 'clear');
        }

        if ($result->status === ScreeningResult::HIT) {
            Log::warning('compliance.screening_gate.hit', ['product' => $product, 'subject' => $subject->subjectId, 'driver' => $result->driver]);

            return new ScreeningDecision(ScreeningDecision::PAUSE_SCREENING_HIT, $result->driver, 'hit');
        }

        Log::warning('compliance.screening_gate.unavailable', ['product' => $product, 'subject' => $subject->subjectId, 'detail' => 'unknown_status']);

        return new ScreeningDecision(ScreeningDecision::PAUSE_SCREENING_UNAVAILABLE, $result->driver, 'unknown_status');
    }
}
