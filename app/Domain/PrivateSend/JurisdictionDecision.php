<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

/** Result of the strict jurisdiction policy. $reason is an internal code, never shown to the customer. */
final readonly class JurisdictionDecision
{
    private function __construct(
        public bool $allowed,
        public string $reason,
        public ?string $country = null,
        public ?string $ruleRef = null,
    ) {}

    public static function allow(string $country, string $ruleRef): self
    {
        return new self(true, 'allowed', $country, $ruleRef);
    }

    public static function deny(string $reason, ?string $country = null, ?string $ruleRef = null): self
    {
        return new self(false, $reason, $country, $ruleRef);
    }
}
