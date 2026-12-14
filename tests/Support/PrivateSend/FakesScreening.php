<?php

declare(strict_types=1);

namespace Tests\Support\PrivateSend;

use App\Domain\Monitoring\Screening\SanctionsScreeningInterface;
use App\Domain\Monitoring\Screening\ScreeningResult;
use App\Domain\Monitoring\Screening\ScreeningSubject;

trait FakesScreening
{
    /**
     * Bind a screening driver. $status is the ScreeningResult status it returns; a Throwable makes it throw.
     */
    protected function fakeScreening(string $driver = 'test_vendor', string|\Throwable $status = ScreeningResult::CLEAR): void
    {
        $this->app->instance(SanctionsScreeningInterface::class, new class($driver, $status) implements SanctionsScreeningInterface
        {
            public int $calls = 0;

            public function __construct(private string $name, private string|\Throwable $status) {}

            public function screen(ScreeningSubject $subject): ScreeningResult
            {
                $this->calls++;
                if ($this->status instanceof \Throwable) {
                    throw $this->status;
                }

                return new ScreeningResult($this->status, $this->name, 'v1', 'ref-1');
            }

            public function driver(): string
            {
                return $this->name;
            }
        });
    }
}
