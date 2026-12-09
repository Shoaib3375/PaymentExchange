<?php

declare(strict_types=1);

namespace App\Domain\Compliance\Fraud;

/**
 * Vendor adapter seam for fraud signals. No vendor is chosen. Only opaque references are passed
 * (order uuid, hashes, codes). A real driver needs qualified approval and a privacy review first.
 */
interface FraudSignalProviderInterface
{
    /** @param array<string, scalar|null> $opaqueSignals */
    public function assess(string $subjectId, array $opaqueSignals): FraudSignalResult;

    public function driver(): string;
}
