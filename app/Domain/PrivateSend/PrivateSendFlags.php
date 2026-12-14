<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

/**
 * The only reader of Private Send flags. Everything else asks this class.
 * An unknown mode value is treated as mock, the safest mode, and readiness reports it.
 */
final class PrivateSendFlags
{
    public const MODE_MOCK = 'mock';

    public const MODE_SANDBOX = 'sandbox';

    public const MODE_LIVE = 'live';

    public const MODES = [self::MODE_MOCK, self::MODE_SANDBOX, self::MODE_LIVE];

    public static function enabled(): bool
    {
        return config('private_send.enabled', false) === true;
    }

    public static function modeConfigured(): string
    {
        return (string) config('private_send.mode', self::MODE_MOCK);
    }

    public static function modeIsValid(): bool
    {
        return in_array(self::modeConfigured(), self::MODES, true);
    }

    public static function mode(): string
    {
        return self::modeIsValid() ? self::modeConfigured() : self::MODE_MOCK;
    }

    public static function createEnabled(): bool
    {
        return config('private_send.create_enabled', true) === true;
    }

    public static function liveCreateEnabled(): bool
    {
        return config('private_send.live_create_enabled', false) === true;
    }

    /** @return list<int> */
    public static function liveCreateAllowUserIds(): array
    {
        $ids = config('private_send.live_create_allow_user_ids', []);

        return is_array($ids) ? array_values(array_map('intval', $ids)) : [];
    }

    public static function guestsEnabled(): bool
    {
        return config('private_send.guests_enabled', false) === true;
    }

    public static function outboxEnabled(): bool
    {
        return config('private_send.outbox_enabled', false) === true;
    }

    public static function complianceAttested(): bool
    {
        return config('private_send.compliance_attested', false) === true;
    }
}
