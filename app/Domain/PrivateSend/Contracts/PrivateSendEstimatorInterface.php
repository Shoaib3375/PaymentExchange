<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Contracts;

use App\Domain\PrivateSend\Dto\Estimate;
use App\Domain\PrivateSend\Dto\EstimateRequest;

/** The read-only half of the provider port: it can never create anything. */
interface PrivateSendEstimatorInterface
{
    /** GET estimated-amount. Idempotent. */
    public function estimate(EstimateRequest $request): Estimate;

    /** Provider address validation, or null when it is off (default) or unsupported. */
    public function validateAddress(string $ticker, string $address): ?bool;
}
