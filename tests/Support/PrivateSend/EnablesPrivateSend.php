<?php

declare(strict_types=1);

namespace Tests\Support\PrivateSend;

use App\Models\JurisdictionRule;
use App\Providers\PrivateSendServiceProvider;

/**
 * bootstrap/providers.php is evaluated once per process before test config exists, so a test that needs the routes
 * switches the flag on and registers the provider itself. Mode stays mock unless the test says otherwise.
 */
trait EnablesPrivateSend
{
    protected function enablePrivateSend(array $config = []): void
    {
        config(array_merge([
            'private_send.enabled' => true,
            'private_send.mode' => 'mock',
            'private_send.create_enabled' => true,
            'private_send.live_create_enabled' => false,
            'private_send.guests_enabled' => false,
        ], $config));
        $this->app->register(PrivateSendServiceProvider::class);
    }

    protected function allowPrivateSendIn(string $country = 'US', string $asset = '*'): JurisdictionRule
    {
        return JurisdictionRule::create([
            'country_code' => $country, 'customer_type' => '*', 'product' => 'private_send', 'asset_code' => $asset,
            'allowed' => true, 'kyc_level_required' => 0, 'manual_review_required' => false, 'active' => true,
        ]);
    }

    /** Trust the CDN country header so a guest request can carry a country. */
    protected function trustCountryHeader(): void
    {
        config(['exchange.trust_country_header' => true]);
    }
}
