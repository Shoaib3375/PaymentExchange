<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use App\Domain\Monitoring\Screening\SanctionsScreeningInterface;
use App\Models\JurisdictionRule;
use Throwable;

/**
 * Read-only readiness checklist. Modeled on GuestReviewReadiness. Nothing here enables anything.
 * productionAllowed() is the single answer used by the provider guard and the per-request middleware.
 */
final class PrivateSendReadiness
{
    public const PASS = 'PASS';

    public const FAIL = 'FAIL';

    /** @return list<array{key: string, status: string, detail: string}> */
    public function checks(): array
    {
        return [
            $this->check('mode_valid', PrivateSendFlags::modeIsValid(), 'AGIO_PRIVATE_SEND_MODE is one of mock, sandbox, live (an unknown value is treated as mock).'),
            $this->check('mode_live', PrivateSendFlags::modeConfigured() === PrivateSendFlags::MODE_LIVE, 'Mode is live (required in production).'),
            $this->check('screening_driver', $this->screeningDriver() !== null && $this->screeningDriver() !== 'null', 'A sanctions screening driver other than the null driver is bound.'),
            $this->check('jurisdiction_rows', $this->hasStrictJurisdictionRows(), 'At least one active jurisdiction_rules row with product private_send exists.'),
            $this->check('data_key', $this->keyIsSet('data_key'), 'AGIO_PRIVATE_SEND_DATA_KEY is set.'),
            $this->check('hash_key', $this->keyIsSet('hash_key'), 'AGIO_PRIVATE_SEND_HASH_KEY is set.'),
            $this->check('compliance_attested', PrivateSendFlags::complianceAttested(), 'AGIO_PRIVATE_SEND_COMPLIANCE_ATTESTED is true (human attestation).'),
        ];
    }

    public function productionAllowed(): bool
    {
        foreach ($this->checks() as $item) {
            if ($item['key'] === 'mode_valid') {
                continue;
            }
            if ($item['status'] !== self::PASS) {
                return false;
            }
        }

        return PrivateSendFlags::modeIsValid();
    }

    /** @return list<string> keys of failing items */
    public function failingKeys(): array
    {
        return array_values(array_map(
            fn (array $i) => $i['key'],
            array_filter($this->checks(), fn (array $i) => $i['status'] !== self::PASS)
        ));
    }

    private function check(string $key, bool $pass, string $detail): array
    {
        return ['key' => $key, 'status' => $pass ? self::PASS : self::FAIL, 'detail' => $detail];
    }

    private function screeningDriver(): ?string
    {
        try {
            return app(SanctionsScreeningInterface::class)->driver();
        } catch (Throwable) {
            return null;
        }
    }

    private function hasStrictJurisdictionRows(): bool
    {
        try {
            return JurisdictionRule::query()->active()->where('product', 'private_send')->exists();
        } catch (Throwable) {
            return false;
        }
    }

    private function keyIsSet(string $key): bool
    {
        $value = config("private_send.{$key}");

        return is_string($value) && $value !== '';
    }
}
