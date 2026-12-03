<?php

declare(strict_types=1);

namespace Tests\Unit\Outbox;

use App\Services\Outbox\EventSchemaRegistry;
use Tests\TestCase;

/**
 * FE-M11.3 — investigation event contract (config/investigation_events.php).
 */
class InvestigationEventContractTest extends TestCase
{
    public function test_every_investigation_event_type_is_registered_with_v1(): void
    {
        foreach (array_keys(config('investigation_events.event_types')) as $type) {
            $this->assertTrue(EventSchemaRegistry::isCompatible($type, '1.0'), "{$type} not registered at 1.0");
            $this->assertSame(config('investigation_events.schema_version'), EventSchemaRegistry::currentVersion($type));
        }
    }

    public function test_previously_unregistered_emitted_types_are_now_registered(): void
    {
        foreach (['reconciliation.run.completed', 'reconciliation.case.critical'] as $type) {
            $this->assertArrayHasKey($type, EventSchemaRegistry::allSchemas());
            $this->assertTrue(EventSchemaRegistry::isCompatible($type, '1.0'));
            $this->assertFalse(EventSchemaRegistry::isCompatible($type, '2.0'));
        }
    }

    public function test_personal_data_and_guest_related_types_are_excluded(): void
    {
        $types = array_keys(config('investigation_events.event_types'));
        foreach (config('investigation_events.excluded_event_types') as $excluded) {
            $this->assertNotContains($excluded, $types);
        }
        foreach (['user.login.succeeded', 'user.login.failed', 'kyc.approved', 'kyc.rejected'] as $pii) {
            $this->assertContains($pii, config('investigation_events.excluded_event_types'));
        }
        foreach ($types as $type) {
            $this->assertStringNotContainsString('guest', $type);
        }
    }

    public function test_order_events_require_guest_filter_on_user_id(): void
    {
        foreach (['order.created', 'order.status_changed'] as $type) {
            $this->assertSame('user_id', config('investigation_events.event_types')[$type]['guest_filter']);
        }
    }

    public function test_every_entry_declares_emitted_envelope_and_entity_type(): void
    {
        foreach (config('investigation_events.event_types') as $type => $meta) {
            $this->assertIsBool($meta['emitted'], $type);
            $this->assertContains($meta['envelope'], ['factory', 'legacy_raw'], $type);
            $this->assertNotSame('', (string) $meta['entity_type'], $type);
        }
    }

    public function test_dedicated_queue_does_not_alter_existing_topology(): void
    {
        $this->assertNotSame(config('rabbitmq.queues.investigation'), config('investigation_events.queue'));
        $this->assertNotContains(config('investigation_events.queue'), array_values(config('rabbitmq.queues')));
        $this->assertSame('agio.investigation', config('rabbitmq.queues.investigation'));
        $this->assertSame('agio.events', config('rabbitmq.exchange'));
        $this->assertSame(config('rabbitmq.exchange'), config('investigation_events.exchange'));
        $this->assertSame(config('rabbitmq.dlx'), config('investigation_events.dead_letter_exchange'));
    }

    public function test_delivery_semantics_and_flag_default(): void
    {
        $this->assertSame('at-least-once', config('investigation_events.delivery'));
        $this->assertSame('event_id', config('investigation_events.dedupe_key'));
        $this->assertFalse(config('investigation_events.enabled'));
    }
}
