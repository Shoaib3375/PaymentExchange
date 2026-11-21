<?php

namespace App\Domain\Money;

use App\Domain\Money\Exceptions\MoneyException;

/**
 * Rounding policy resolver (FE-M01, Q4).
 *
 * PROPOSED, pending owner approval (Q4): the default mode is FLOOR for every
 * operation, which equals today's truncation for positive values. Overrides are
 * resolved most specific first: "operation|asset_key", then "operation", then the
 * default. `fromConfig()` returns a default-only policy while the flag
 * `fintech.money.rounding_policies` is false (its shipped value), so no override
 * takes effect until the owner enables it. No existing code reads this class.
 */
final class RoundingPolicy
{
    /**
     * @param array<string, RoundingMode> $overrides keys "operation" or "operation|asset_key"
     */
    public function __construct(
        private readonly RoundingMode $default = RoundingMode::FLOOR,
        private readonly array $overrides = [],
    ) {
        foreach ($overrides as $key => $mode) {
            if (! is_string($key) || $key === '' || ! $mode instanceof RoundingMode) {
                throw new MoneyException('Rounding overrides must map "operation[|asset_key]" to a RoundingMode.');
            }
        }
    }

    /**
     * @param array<string, mixed> $config the `fintech.money` config array
     */
    public static function fromConfig(array $config): self
    {
        $default = RoundingMode::from((string) ($config['default_rounding_mode'] ?? 'FLOOR'));
        if (empty($config['rounding_policies'])) {
            return new self($default);
        }

        $overrides = [];
        foreach ((array) ($config['rounding_overrides'] ?? []) as $key => $mode) {
            $overrides[(string) $key] = RoundingMode::from((string) $mode);
        }

        return new self($default, $overrides);
    }

    public function resolve(string $operation, ?string $assetKey = null): RoundingMode
    {
        if ($assetKey !== null && isset($this->overrides[$operation.'|'.$assetKey])) {
            return $this->overrides[$operation.'|'.$assetKey];
        }

        return $this->overrides[$operation] ?? $this->default;
    }
}
