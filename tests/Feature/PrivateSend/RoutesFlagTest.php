<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\EnablesPrivateSend;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class RoutesFlagTest extends TestCase
{
    use EnablesPrivateSend;
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    private function privateSendRoutes(): array
    {
        return array_values(array_filter(
            array_map(fn ($r) => $r->uri(), Route::getRoutes()->getRoutes()),
            fn (string $uri) => str_contains($uri, 'private-send')
        ));
    }

    public function test_flag_off_has_no_routes_and_every_path_is_404(): void
    {
        $this->assertSame([], $this->privateSendRoutes());
        $this->getJson('/api/v1/private-send/assets')->assertNotFound();
        $this->postJson('/api/v1/private-send/quote', [])->assertNotFound();
        $this->getJson('/api/v1/private-send/transfers')->assertNotFound();
    }

    public function test_flag_on_registers_only_the_private_send_prefix(): void
    {
        $before = array_map(fn ($r) => $r->uri(), Route::getRoutes()->getRoutes());
        $this->enablePrivateSend();

        $after = array_map(fn ($r) => $r->uri(), Route::getRoutes()->getRoutes());
        $added = array_values(array_diff($after, $before));
        $this->assertNotEmpty($added);
        foreach ($added as $uri) {
            $this->assertMatchesRegularExpression('#^api/v1/(admin/)?private-send#', $uri);
        }
    }

    public function test_assets_endpoint_lists_enabled_assets_without_server_only_fields(): void
    {
        $this->enablePrivateSend();

        $res = $this->getJson('/api/v1/private-send/assets')->assertOk();

        $codes = array_map(fn ($a) => $a['asset'].'/'.$a['network'], $res->json('data'));
        $this->assertContains('USDT/TRX', $codes);
        $this->assertNotContains('XMR/XMR', $codes);
        $this->assertStringNotContainsString('address_regex', $res->getContent());
        $this->assertArrayHasKey('image_url', $res->json('data.0'));
        $res->assertJsonPath('meta.mode', 'mock')->assertJsonPath('meta.guests_enabled', false);
    }
}
