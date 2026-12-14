<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use App\Domain\PrivateSend\Enums\TransferState;
use App\Domain\PrivateSend\Exceptions\InvalidTransitionException;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\Models\PrivateSendTransferEvent;
use App\Domain\PrivateSend\PrivateSendAddressHasher;
use App\Domain\PrivateSend\PrivateSendStateMachine;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\BuildsPrivateSendRows;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class StateMachineApplyTest extends TestCase
{
    use BuildsPrivateSendRows;
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    private function machine(): PrivateSendStateMachine
    {
        return new PrivateSendStateMachine(new PrivateSendAddressHasher);
    }

    private function awaiting(): PrivateSendTransfer
    {
        return $this->makeTransferRow($this->makeQuoteRow(), [
            'state' => 'awaiting_deposit', 'provider_transfer_id' => 'abc123def45678', 'payin_address_enc' => 'payin-address-for-tests',
        ]);
    }

    public function test_a_move_writes_state_and_one_history_row(): void
    {
        $t = $this->machine()->apply($this->awaiting(), TransferState::DepositDetected, 'poll', [], 'confirming');

        $this->assertSame('deposit_detected', $t->state);
        $this->assertSame('confirming', $t->provider_status_raw);
        $event = PrivateSendTransferEvent::where('transfer_id', $t->id)->sole();
        $this->assertSame('awaiting_deposit', $event->from_state);
        $this->assertSame('deposit_detected', $event->to_state);
        $this->assertSame(1, $event->seq);
    }

    public function test_repeating_the_same_state_adds_no_history_row(): void
    {
        $t = $this->awaiting();
        $t = $this->machine()->apply($t, TransferState::Processing, 'poll', [], 'exchanging');
        $t = $this->machine()->apply($t, TransferState::Processing, 'poll', ['last_synced_at' => now()], 'exchanging');

        $this->assertSame(1, PrivateSendTransferEvent::where('transfer_id', $t->id)->count());
        $this->assertNotNull($t->last_synced_at);
    }

    public function test_forward_jump_is_allowed_and_sequence_increments(): void
    {
        $t = $this->awaiting();
        $t = $this->machine()->apply($t, TransferState::Processing, 'poll', [], 'exchanging');
        $t = $this->machine()->apply($t, TransferState::Completed, 'poll', [], 'finished');

        $this->assertSame('completed', $t->state);
        $this->assertNotNull($t->completed_at);
        $this->assertSame([1, 2], PrivateSendTransferEvent::where('transfer_id', $t->id)->orderBy('seq')->pluck('seq')->all());
    }

    public function test_backward_move_is_rejected_and_nothing_is_written(): void
    {
        $t = $this->machine()->apply($this->awaiting(), TransferState::Completed, 'poll', [], 'finished');

        try {
            $this->machine()->apply($t, TransferState::Processing, 'poll', ['sync_error_count' => 9], 'exchanging');
            $this->fail('Expected InvalidTransitionException');
        } catch (InvalidTransitionException) {
            $fresh = $t->fresh();
            $this->assertSame('completed', $fresh->state);
            $this->assertSame(0, $fresh->sync_error_count);
            $this->assertSame(1, PrivateSendTransferEvent::where('transfer_id', $t->id)->count());
        }
    }

    public function test_attributes_are_written_in_the_same_transaction_as_the_transition(): void
    {
        $quote = $this->makeQuoteRow();
        $t = $this->makeTransferRow($quote);

        $t = $this->machine()->apply($t, TransferState::AwaitingDeposit, 'internal', [
            'provider_transfer_id' => 'abc123def45678', 'payin_address_enc' => 'payin-address-for-tests',
        ]);

        $this->assertSame('abc123def45678', $t->fresh()->provider_transfer_id);
        $this->assertSame('payin-address-for-tests', $t->fresh()->payin_address_enc);
    }

    public function test_database_check_blocks_awaiting_deposit_without_payin(): void
    {
        $t = $this->makeTransferRow($this->makeQuoteRow());

        $this->expectException(QueryException::class);
        $this->machine()->apply($t, TransferState::AwaitingDeposit, 'internal');
    }

    public function test_history_evidence_is_stored_and_operator_events_do_not_dedupe_with_a_salt(): void
    {
        $t = $this->awaiting();
        $m = $this->machine();
        $m->apply($t, TransferState::AwaitingDeposit, 'operator', [], null, 'operator:1', 'noted', ['k' => 'v'], 'flag_set', 'a');
        $m->apply($t, TransferState::AwaitingDeposit, 'operator', [], null, 'operator:1', 'noted', [], 'flag_set', 'b');
        $m->apply($t, TransferState::AwaitingDeposit, 'operator', [], null, 'operator:1', 'noted', [], 'flag_set', 'b');

        $this->assertSame(2, PrivateSendTransferEvent::where('transfer_id', $t->id)->count());
        $this->assertSame(['k' => 'v'], PrivateSendTransferEvent::where('transfer_id', $t->id)->orderBy('seq')->first()->evidence);
    }
}
