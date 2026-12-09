<?php

declare(strict_types=1);

namespace App\Domain\Compliance\Fraud;

/** Default driver: assesses nothing and makes no network call. */
final class NullFraudSignalProvider implements FraudSignalProviderInterface
{
    public function assess(string $subjectId, array $opaqueSignals): FraudSignalResult
    {
        return new FraudSignalResult(FraudSignalResult::NOT_ASSESSED, $this->driver());
    }

    public function driver(): string
    {
        return 'null';
    }
}
