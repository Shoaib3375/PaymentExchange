<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Screening;

/**
 * Default driver. Makes no network call and screens nothing: every subject is 'not_screened'.
 * With this driver there is NO sanctions screening. That must be visible to reviewers.
 */
final class NullSanctionsScreening implements SanctionsScreeningInterface
{
    public function screen(ScreeningSubject $subject): ScreeningResult
    {
        return new ScreeningResult(ScreeningResult::NOT_SCREENED, $this->driver());
    }

    public function driver(): string
    {
        return 'null';
    }
}
