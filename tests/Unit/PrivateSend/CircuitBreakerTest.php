<?php

declare(strict_types=1);

namespace Tests\Unit\PrivateSend;

use App\Domain\PrivateSend\Enums\ProviderErrorKind;
use App\Domain\PrivateSend\PrivateSendCircuitBreaker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class CircuitBreakerTest extends TestCase
{
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
        Cache::flush();
    }

    public function test_opens_after_five_provider_failures(): void
    {
        $b = new PrivateSendCircuitBreaker;

        for ($i = 0; $i < 4; $i++) {
            $b->recordFailure(ProviderErrorKind::Server);
        }
        $this->assertFalse($b->isOpen());

        $b->recordFailure(ProviderErrorKind::Timeout);
        $this->assertTrue($b->isOpen());
    }

    public function test_client_errors_do_not_count(): void
    {
        $b = new PrivateSendCircuitBreaker;

        for ($i = 0; $i < 10; $i++) {
            $b->recordFailure(ProviderErrorKind::AmountTooSmall);
            $b->recordFailure(ProviderErrorKind::RecipientInvalid);
            $b->recordFailure(ProviderErrorKind::RateLimited);
        }

        $this->assertFalse($b->isOpen());
    }

    public function test_success_resets_the_count(): void
    {
        $b = new PrivateSendCircuitBreaker;
        for ($i = 0; $i < 4; $i++) {
            $b->recordFailure(ProviderErrorKind::Server);
        }
        $b->recordSuccess();
        $b->recordFailure(ProviderErrorKind::Server);

        $this->assertFalse($b->isOpen());
    }

    public function test_it_closes_after_the_open_window_and_a_failed_probe_reopens_at_once(): void
    {
        $b = new PrivateSendCircuitBreaker;
        for ($i = 0; $i < 5; $i++) {
            $b->recordFailure(ProviderErrorKind::Server);
        }
        $this->assertTrue($b->isOpen());

        Cache::put('private_send:breaker:open_until', time() - 1, 60);
        $this->assertFalse($b->isOpen());

        $b->recordFailure(ProviderErrorKind::Server);
        $this->assertTrue($b->isOpen(), 'half-open probe failure reopens immediately');
    }

    public function test_it_never_touches_the_shared_liquidity_provider_table(): void
    {
        $before = DB::table('liquidity_providers')->count();
        $b = new PrivateSendCircuitBreaker;
        for ($i = 0; $i < 6; $i++) {
            $b->recordFailure(ProviderErrorKind::Auth);
        }

        $this->assertSame($before, DB::table('liquidity_providers')->count());
    }
}
