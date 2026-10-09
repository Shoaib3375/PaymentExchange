<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * Central cache key registry + flush helpers.
 * All TTLs in seconds.
 */
class CacheService
{
    // TTLs
    const TTL_RATES       = 60;
    const TTL_DASHBOARD   = 30;
    const TTL_SETTINGS    = 600;
    const TTL_NOTIF_BADGE = 60;
    const TTL_2FA         = 300;   // 5 min
    const TTL_IDEMPOTENCY = 600;   // 10 min

    // Keys
    const KEY_CURRENCIES      = 'ref.currencies';
    const KEY_CURRENCIES_TYPES = ['fiat', 'crypto', 'stablecoin']; // all type-filtered variants
    const KEY_PAYMENT_METHODS = 'ref.payment_methods';
    const KEY_FEE_TIERS       = 'ref.fee_tiers';
    const KEY_SETTINGS        = 'settings.all';
    const KEY_DASHBOARD_STATS = 'admin.dashboard.stats';
    const KEY_POPULAR_PAIRS   = 'ref.exchange_pairs.popular';  // public landing page pairs

    public static function notifBadgeKey(int $userId): string
    {
        return "user.{$userId}.notif_badge";
    }

    public static function twoFaKey(int $userId): string
    {
        return "2fa.challenge.{$userId}";
    }

    public static function idempotencyKey(string $key): string
    {
        return "idempotency.{$key}";
    }

    // ── DB replica metrics keys (atomic-increment pattern) ────────────────────
    public static function dbReadsKey(string $host): string
    {
        return "metrics:db_reads:{$host}";
    }

    public static function dbRoleKey(string $host): string
    {
        return "metrics:db_role:{$host}";
    }

    public static function flushRefData(): void
    {
        Cache::forget(self::KEY_CURRENCIES);
        Cache::forget(self::KEY_PAYMENT_METHODS);
        Cache::forget(self::KEY_FEE_TIERS);
        // Clear all type-filtered currency variants
        foreach (self::KEY_CURRENCIES_TYPES as $type) {
            Cache::forget(self::KEY_CURRENCIES . '.' . $type);
        }
    }

    public static function flushCurrencies(): void
    {
        Cache::forget(self::KEY_CURRENCIES);
        Cache::forget(self::KEY_CURRENCIES . '.json');
        Cache::forget(self::KEY_FEE_TIERS);
        // Clear all type-filtered currency cache variants
        foreach (self::KEY_CURRENCIES_TYPES as $type) {
            Cache::forget(self::KEY_CURRENCIES . '.' . $type);
            Cache::forget(self::KEY_CURRENCIES . '.' . $type . '.json');
        }
    }

    public static function flushPopularPairs(): void
    {
        Cache::forget(self::KEY_POPULAR_PAIRS);
    }

    public static function flushPaymentMethods(): void
    {
        Cache::forget(self::KEY_PAYMENT_METHODS);
    }

    public static function flushSettings(): void
    {
        Cache::forget(self::KEY_SETTINGS);
    }

    public static function flushDashboard(): void
    {
        Cache::forget(self::KEY_DASHBOARD_STATS);
    }

    public static function flushNotifBadge(int $userId): void
    {
        Cache::forget(self::notifBadgeKey($userId));
    }
}
