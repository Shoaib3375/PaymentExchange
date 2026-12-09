<?php

declare(strict_types=1);

namespace App\Domain\Monitoring;

/**
 * Outcome of one rule for one event. Evidence is a list of {kind, ref, note_code}: ids and hashes only.
 */
final class RuleResult
{
    /**
     * @param  list<array{kind: string, ref: string, note_code: string}>  $evidence
     * @param  bool  $unnormalized  amount could not be converted to USD (fail-safe, not compared)
     */
    public function __construct(
        public readonly string $ruleId,
        public readonly string $ruleVersion,
        public readonly string $severity,
        public readonly bool $triggered,
        public readonly string $expected,
        public readonly string $actual,
        public readonly array $evidence,
        public readonly string $explanation,
        public readonly bool $unnormalized = false,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'rule_id' => $this->ruleId,
            'rule_version' => $this->ruleVersion,
            'severity' => $this->severity,
            'triggered' => $this->triggered,
            'expected' => $this->expected,
            'actual' => $this->actual,
            'evidence' => $this->evidence,
            'explanation' => $this->explanation,
        ];
    }
}
