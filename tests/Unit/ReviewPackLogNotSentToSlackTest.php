<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * UNCOMMITTED-EDITS REVIEW PACK: covers the uncommitted phpunit.xml log overrides.
 * Asserts the effective test config has no Slack target and that Log::critical makes no HTTP call.
 * Never prints the webhook value.
 */
class ReviewPackLogNotSentToSlackTest extends TestCase
{
    public function test_log_critical_does_not_reach_slack(): void
    {
        Http::fake();

        $this->assertSame('', (string) config('logging.channels.slack.url'));
        $this->assertNotContains('slack', config('logging.channels.stack.channels'));

        Log::critical('review-pack: test critical log, must not reach Slack');

        Http::assertNothingSent();
    }
}
