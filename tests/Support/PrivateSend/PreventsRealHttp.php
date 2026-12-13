<?php

declare(strict_types=1);

namespace Tests\Support\PrivateSend;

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
}
