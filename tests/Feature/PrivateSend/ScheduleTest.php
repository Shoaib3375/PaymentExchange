<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\EnablesPrivateSend;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class ScheduleTest extends TestCase
{
    use EnablesPrivateSend;
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    /** @return list<string> */
    private function names(): array
    {
        return array_map(fn ($e) => (string) ($e->description ?? $e->command ?? ''), app(Schedule::class)->events());
    }

    public function test_flag_off_adds_nothing_to_the_schedule(): void
    {
        foreach ($this->names() as $name) {
            $this->assertStringNotContainsString('private-send', $name);
        }
    }

    public function test_flag_on_schedules_the_six_jobs_with_overlap_protection(): void
    {
        $before = count(app(Schedule::class)->events());
        $this->enablePrivateSend();

        $events = array_values(array_filter(app(Schedule::class)->events(), fn ($e) => str_contains((string) $e->description, 'private-send')));
        $this->assertCount(6, $events);
        $this->assertSame($before + 6, count(app(Schedule::class)->events()));
        foreach ($events as $event) {
            $this->assertTrue($event->withoutOverlapping, (string) $event->description);
        }
        $this->assertEqualsCanonicalizing(
            ['private-send:poll', 'private-send:stale-intents', 'private-send:expire-quotes', 'private-send:expire-transfers', 'private-send:detect-stuck', 'private-send:prune'],
            array_map(fn ($e) => (string) $e->description, $events)
        );
    }

    public function test_horizon_config_is_untouched_and_no_new_queue_is_used(): void
    {
        $this->assertStringNotContainsString('private', strtolower((string) file_get_contents(base_path('config/horizon.php'))));
    }
}
