<?php

declare(strict_types=1);

namespace App\Domain\Monitoring;

final class RuleRegistry
{
    /** @var array<string, RiskRule> */
    private array $rules = [];

    /** @param  iterable<RiskRule>  $rules */
    public function __construct(iterable $rules = [])
    {
        foreach ($rules as $rule) {
            $this->rules[$rule->id()] = $rule;
        }
    }

    /** @return array<string, RiskRule> */
    public function all(): array
    {
        return $this->rules;
    }

    /** Rules whose toggle is on (default on when monitoring is enabled). */
    /** @return array<string, RiskRule> */
    public function enabled(): array
    {
        return array_filter($this->rules, fn (RiskRule $r) => MonitoringConfig::ruleEnabled($r->id()));
    }

    public function get(string $id): ?RiskRule
    {
        return $this->rules[$id] ?? null;
    }
}
