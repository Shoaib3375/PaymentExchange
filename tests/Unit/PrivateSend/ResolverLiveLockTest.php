<?php

declare(strict_types=1);

namespace Tests\Unit\PrivateSend;

use App\Domain\PrivateSend\Contracts\PrivateSendEstimatorInterface;
use App\Domain\PrivateSend\Dto\CreateRequest;
use App\Domain\PrivateSend\Exceptions\LiveCreateLockedException;
use App\Domain\PrivateSend\Providers\ChangeNowPrivateSendAdapter;
use App\Domain\PrivateSend\Providers\MockPrivateSendAdapter;
use App\Domain\PrivateSend\Providers\PrivateSendProviderResolver;
use App\Domain\PrivateSend\Providers\SandboxPrivateSendAdapter;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\FakesScreening;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class ResolverLiveLockTest extends TestCase
{
    use FakesScreening;
    use PreventsRealHttp;

    private const USER_ID = 42;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
        Http::fake();
    }

    private function configure(bool $enabled, string $mode, bool $liveCreate, bool $createEnabled, bool $allowlisted, string $driver): void
    {
        config([
            'private_send.enabled' => $enabled,
            'private_send.mode' => $mode,
            'private_send.live_create_enabled' => $liveCreate,
            'private_send.create_enabled' => $createEnabled,
            'private_send.live_create_allow_user_ids' => $allowlisted ? [self::USER_ID] : [],
        ]);
        $this->fakeScreening($driver);
    }

    public function test_exactly_one_cell_of_the_full_matrix_resolves_to_the_real_adapter(): void
    {
        $liveCells = [];
        $cells = 0;

        foreach ([true, false] as $enabled) {
            foreach (['mock', 'sandbox', 'live', 'bogus'] as $mode) {
                foreach ([true, false] as $liveCreate) {
                    foreach ([true, false] as $createEnabled) {
                        foreach ([true, false] as $allowlisted) {
                            foreach (['null', 'vendor'] as $driver) {
                                foreach ([true, false] as $guest) {
                                    $cells++;
                                    $this->configure($enabled, $mode, $liveCreate, $createEnabled, $allowlisted, $driver);
                                    $resolver = app(PrivateSendProviderResolver::class);
                                    $label = json_encode(compact('enabled', 'mode', 'liveCreate', 'createEnabled', 'allowlisted', 'driver', 'guest'));

                                    try {
                                        $adapter = $resolver->resolveForCreate($guest ? null : self::USER_ID, $guest);
                                    } catch (LiveCreateLockedException $e) {
                                        $this->assertSame('live', $mode, $label);
                                        $this->assertNotEmpty($e->reasons, $label);

                                        continue;
                                    }

                                    if ($adapter instanceof ChangeNowPrivateSendAdapter) {
                                        $liveCells[] = $label;
                                    } else {
                                        $this->assertTrue($adapter instanceof MockPrivateSendAdapter || $adapter instanceof SandboxPrivateSendAdapter, $label);
                                        $this->assertContains($mode, ['mock', 'sandbox', 'bogus'], $label);
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }

        $this->assertSame(256, $cells);
        $this->assertSame([json_encode([
            'enabled' => true, 'mode' => 'live', 'liveCreate' => true, 'createEnabled' => true,
            'allowlisted' => true, 'driver' => 'vendor', 'guest' => false,
        ])], $liveCells);
        Http::assertNothingSent();
    }

    public function test_sandbox_and_mock_create_never_send_http(): void
    {
        foreach (['mock', 'sandbox'] as $mode) {
            $this->configure(true, $mode, true, true, true, 'vendor');
            $adapter = app(PrivateSendProviderResolver::class)->resolveForCreate(self::USER_ID, false);

            $result = $adapter->create(new CreateRequest('usdt', 'trx', '100', 'TMockRecipientAddress0000000000000a', 'rate'));

            $this->assertStringStartsWith('mk', $result->providerTransferId);
        }
        Http::assertNothingSent();
    }

    public function test_unknown_mode_resolves_to_mock(): void
    {
        $this->configure(true, 'LIVE ', true, true, true, 'vendor');

        $this->assertInstanceOf(MockPrivateSendAdapter::class, app(PrivateSendProviderResolver::class)->resolve());
        $this->assertInstanceOf(MockPrivateSendAdapter::class, app(PrivateSendProviderResolver::class)->resolveForCreate(self::USER_ID, false));
    }

    public function test_estimate_and_status_adapter_follows_the_mode(): void
    {
        $this->configure(true, 'sandbox', false, true, false, 'null');
        $this->assertInstanceOf(SandboxPrivateSendAdapter::class, app(PrivateSendProviderResolver::class)->resolve());
        $this->assertSame('sandbox', app(PrivateSendProviderResolver::class)->resolve()->mode());

        $this->configure(true, 'live', false, true, false, 'null');
        $this->assertInstanceOf(ChangeNowPrivateSendAdapter::class, app(PrivateSendProviderResolver::class)->resolve());
    }

    public function test_sandbox_adapter_holds_only_the_estimator_interface_and_the_mock(): void
    {
        $params = (new \ReflectionClass(SandboxPrivateSendAdapter::class))->getConstructor()->getParameters();

        $this->assertSame(
            [PrivateSendEstimatorInterface::class, MockPrivateSendAdapter::class],
            array_map(fn ($p) => $p->getType()->getName(), $params)
        );
        $this->assertFalse((new \ReflectionClass(PrivateSendEstimatorInterface::class))->hasMethod('create'));
    }
}
