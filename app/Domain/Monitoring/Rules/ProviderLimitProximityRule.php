<?php

declare(strict_types=1);

namespace App\Domain\Monitoring\Rules;

use App\Domain\Monitoring\MonitoringConfig;
use App\Domain\Monitoring\MonitoringEvent;
use App\Domain\Monitoring\RiskRule;
use App\Domain\Monitoring\RuleResult;
use App\Domain\Monitoring\SeverityMapper;
use App\Models\LiquidityProvider;
use Closure;

/**
 * MON-PLIM-001: order amount at or above X% of the provider's no_kyc_limit_usd.
 *
 * Flags only. The creation-time cap is enforced elsewhere and is untouched. X is a PLACEHOLDER
 * (null = inert). The amount is normalized to USD with the reconciliation AssetUsdRateResolver.
 * When it cannot be normalized the amount is NOT compared; the result is not triggered, carries
 * unnormalized=true and a severity bumped one level (capped at high), same convention as reconciliation.
 */
final class ProviderLimitProximityRule implements RiskRule
{
    private const SCALE = 16;

    /** @param  Closure(string): array{ok: bool, rate: ?string, source: ?string, timestamp: ?string, reason: ?string}  $usdRate */
    public function __construct(private readonly Closure $usdRate) {}

    public function id(): string
    {
        return 'MON-PLIM-001';
    }

    public function version(): string
    {
        return '0.1.0-placeholder';
    }

    public function family(): string
    {
        return 'provider_limits';
    }

    public function evaluate(MonitoringEvent $event): ?RuleResult
    {
        $pct = MonitoringConfig::decimal($this->id(), 'threshold_pct');
        if ($pct === null || $event->providerId === null || ! ctype_digit($event->providerId)) {
            return null;
        }
        $limit = LiquidityProvider::query()->whereKey((int) $event->providerId)->value('no_kyc_limit_usd');
        $limit = $limit === null ? null : (string) $limit;
        if ($limit === null || preg_match('/^\d+(\.\d+)?$/', $limit) !== 1 || bccomp($limit, '0', self::SCALE) <= 0) {
            return null;
        }

        $base = MonitoringConfig::severity($this->id());
        $evidence = [
            ['kind' => 'order', 'ref' => $event->subjectId, 'note_code' => 'subject'],
            ['kind' => 'provider', 'ref' => (string) $event->providerId, 'note_code' => 'no_kyc_limit_usd='.$limit],
        ];
        $trigger = bcdiv(bcmul($limit, $pct, self::SCALE), '100', self::SCALE);
        $expected = 'usd_amount < '.rtrim(rtrim($trigger, '0'), '.');

        $rate = ($this->usdRate)($event->assetCode);
        if (($rate['ok'] ?? false) !== true || ! is_string($rate['rate'] ?? null)) {
            $evidence[] = ['kind' => 'rate', 'ref' => $event->assetCode, 'note_code' => 'unnormalized_amount:'.(string) ($rate['reason'] ?? 'no_rate')];

            return new RuleResult(
                $this->id(), $this->version(), SeverityMapper::bumpCappedAtHigh($base), false, $expected, 'unnormalized',
                $evidence,
                'Amount could not be converted to USD with a trustworthy rate, so it was not compared with the provider limit.',
                unnormalized: true,
            );
        }

        $usd = bcmul($event->amount, $rate['rate'], self::SCALE);
        $usdText = rtrim(rtrim($usd, '0'), '.') ?: '0';
        $evidence[] = ['kind' => 'rate', 'ref' => $event->assetCode, 'note_code' => 'rate_source='.(string) ($rate['source'] ?? '')];
        $triggered = bccomp($usd, $trigger, self::SCALE) >= 0;

        return new RuleResult(
            $this->id(), $this->version(), $base, $triggered, $expected, $usdText, $evidence,
            $triggered
                ? "Order USD value {$usdText} is at or above {$pct}% of the provider no-KYC limit {$limit}. Flagged for review only."
                : "Order USD value {$usdText} is below {$pct}% of the provider no-KYC limit {$limit}.",
        );
    }
}
