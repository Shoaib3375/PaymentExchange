<?php

namespace App\Services;

use App\Models\Setting;
use App\Services\CacheService;
use Illuminate\Support\Facades\Cache;

class SettingService
{
    public static function defaults(): array
    {
        return [
            'base_currency' => 'BDT',
            'registrations_open' => true,
            'guest_exchange_enabled' => true,
            'kyc_required_before_exchange' => false,
            'maintenance_mode' => false,
            'email_notifications' => true,
            'api_enabled' => true,
        ];
    }

    public static function all(): array
    {
        return Cache::remember(CacheService::KEY_SETTINGS, CacheService::TTL_SETTINGS, function () {
            $stored = Setting::pluck('value', 'key')->map(fn ($v) => is_array($v) ? ($v['value'] ?? $v['enabled'] ?? $v) : $v)->toArray();

            return array_merge(self::defaults(), self::flatten($stored));
        });
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = self::all();

        return $all[$key] ?? $default;
    }

    public static function update(array $settings, ?int $adminId = null): array
    {
        foreach ($settings as $key => $value) {
            Setting::setValue($key, ['value' => $value], $adminId);
        }

        CacheService::flushSettings();

        return self::all(); // re-populates cache fresh
    }

    private static function flatten(array $stored): array
    {
        $out = [];
        foreach ($stored as $key => $value) {
            $out[$key] = is_array($value) ? ($value['value'] ?? $value['enabled'] ?? $value) : $value;
        }

        return $out;
    }
}
