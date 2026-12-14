<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use App\Domain\PrivateSend\Enums\TransferState;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\PrivateSendStateMachine;
use App\Models\OutboxEvent;
use App\Services\Outbox\EventSchemaRegistry;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\BuildsPrivateSendRows;
use Tests\Support\PrivateSend\EnablesPrivateSend;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class OutboxTest extends TestCase
{
    use BuildsPrivateSendRows;
    use EnablesPrivateSend;
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    private function moveToAwaiting(): void
    {
        $user = $this->makeUser();
        $transfer = $this->makeTransferRow($this->makeQuoteRow(['user_id' => $user->id, 'access_token_hash' => null]), [
            'user_id' => $user->id, 'access_token_hash' => null,
        ])->refresh();
        app(PrivateSendStateMachine::class)->apply($transfer, TransferState::AwaitingDeposit, 'internal', [
            'provider_transfer_id' => 'pt-outbox-0001', 'payin_address_enc' => 'TPayinOutboxTestAddress000000000001',
            'payin_address_hash' => hash('sha256', 'outbox'),
        ]);
    }

    public function test_disabled_by_default_writes_no_outbox_rows(): void
    {
        $this->assertFalse((bool) config('private_send.outbox_enabled'));
        $before = OutboxEvent::query()->count();

        $this->moveToAwaiting();

        $this->assertSame($before, OutboxEvent::query()->count());
    }

    public function test_enabled_writes_one_envelope_without_any_address_or_identity(): void
    {
        config(['private_send.outbox_enabled' => true]);
        $before = OutboxEvent::query()->count();

        $this->moveToAwaiting();

        $this->assertSame($before + 1, OutboxEvent::query()->count());
        $row = OutboxEvent::query()->where('event_type', 'private_send.transfer.state_changed')->latest('id')->firstOrFail();
        $payload = $row->payload;
        foreach (['event_id', 'event_type', 'event_version', 'occurred_at', 'producer', 'correlation_id', 'causation_id', 'entity', 'data'] as $key) {
            $this->assertArrayHasKey($key, $payload);
        }
        $this->assertSame('create_requested', $payload['data']['from_state']);
        $this->assertSame('awaiting_deposit', $payload['data']['to_state']);
        $json = (string) json_encode($payload);
        foreach (['TRecipientAddressForTestsOnly1a2b', 'TPayinOutboxTestAddress', 'pt-outbox', 'user_id', 'recipient', 'token', 'ip'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $json, $forbidden);
        }
    }

    public function test_a_repeat_observation_writes_no_second_event(): void
    {
        config(['private_send.outbox_enabled' => true]);
        $this->moveToAwaiting();
        $count = OutboxEvent::query()->count();

        $transfer = PrivateSendTransfer::query()->latest('id')->firstOrFail();
        app(PrivateSendStateMachine::class)->apply($transfer, TransferState::AwaitingDeposit, 'poll', [], 'waiting');

        $this->assertSame($count, OutboxEvent::query()->count());
    }

    public function test_the_schema_is_registered_only_while_the_outbox_flag_is_on(): void
    {
        $this->assertFalse(EventSchemaRegistry::isCompatible('private_send.transfer.state_changed', '1.0'));

        $this->enablePrivateSend(['private_send.outbox_enabled' => true]);

        $this->assertTrue(EventSchemaRegistry::isCompatible('private_send.transfer.state_changed', '1.0'));
    }
}
