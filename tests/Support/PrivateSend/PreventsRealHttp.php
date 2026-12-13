<?php

declare(strict_types=1);

namespace Tests\Support\PrivateSend;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

/**
 * Every Private Send test uses this trait: no real HTTP request can leave the process, and the
 * ChangeNOW key is a fake value. Call preventRealHttp() from setUp() after parent::setUp().
 */
trait PreventsRealHttp
{
    protected function preventRealHttp(): void
    {
        Http::preventStrayRequests();
        config(['providers.changenow.api_key' => 'test-key-not-real']);
    }

    /**
     * Replace the Http factory with a fresh one (so earlier fakes and recorded requests do not leak in), keep stray
     * requests forbidden, and register the given fakes. With no argument every request gets an empty 200.
     */
    protected function fakeHttp(array|callable|null $fakes = null): Factory
    {
        $factory = new Factory;
        $factory->preventStrayRequests();
        $factory->fake($fakes);
        Http::swap($factory);

        return $factory;
    }
}
