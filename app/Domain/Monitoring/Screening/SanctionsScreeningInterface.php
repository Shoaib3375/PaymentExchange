<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Screening;

/**
 * Provider-agnostic sanctions screening seam. No vendor is chosen and no list ships.
 * The result is recorded for human review only. It never blocks anything.
 */
interface SanctionsScreeningInterface
{
    public function screen(ScreeningSubject $subject): ScreeningResult;

    public function driver(): string;
}
