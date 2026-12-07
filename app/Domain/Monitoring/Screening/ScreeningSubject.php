<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Screening;

/**
 * What a screening driver is given: opaque references only (hash, codes, order uuid).
 * A real vendor driver would need a legally approved path to the clear address. None exists here.
 */
final class ScreeningSubject
{
    public function __construct(
        public readonly string $subjectId,
        public readonly ?string $addressHash,
        public readonly string $assetCode,
        public readonly ?string $network,
        public readonly ?string $countryCode,
    ) {}
}
