<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend;

use App\Services\OperatorAlert;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Loud critical log (once per TTL per set of gaps) when the flag is on but production readiness fails.
 * Modeled on GuestReviewBootGuard. Unlike it, the provider also refuses to register in production.
 */
final class PrivateSendBootGuard
{
    public const TTL_SECONDS = 6 * 3600;

    /** @return bool true when a critical line was written by this call */
    public static function run(PrivateSendReadiness $readiness): bool
    {
        if (! PrivateSendFlags::enabled()) {
            return false;
        }

        try {
            $gaps = $readiness->failingKeys();
            if ($gaps === []) {
                return false;
            }
            if (! Cache::add('private_send:boot_guard:'.sha1(implode('|', $gaps)), 1, self::TTL_SECONDS)) {
                return false;
            }

            Log::critical('AGIO_PRIVATE_SEND_ENABLED is true but the readiness checklist is not complete. Run private-send:readiness.', ['gaps' => $gaps]);
            app(OperatorAlert::class)->critical('private_send.readiness_failed', ['gaps' => implode(',', $gaps)]);

            return true;
        } catch (Throwable $e) {
            Log::error('private send boot guard could not evaluate readiness', ['error_class' => $e::class]);

            return false;
        }
    }
}
