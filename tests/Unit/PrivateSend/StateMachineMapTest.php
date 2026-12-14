<?php

declare(strict_types=1);

namespace Tests\Unit\PrivateSend;

use App\Domain\PrivateSend\Enums\NormalizedProviderStatus;
use App\Domain\PrivateSend\Enums\TransferState;
use App\Domain\PrivateSend\PrivateSendStateMachine;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class StateMachineMapTest extends TestCase
{
    use PreventsRealHttp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    public function test_map_covers_every_state_exactly(): void
    {
        $this->assertEqualsCanonicalizing(TransferState::values(), array_keys(PrivateSendStateMachine::TRANSITIONS));
        $this->assertCount(14, TransferState::cases());
    }

    public function test_every_edge_in_the_map_is_allowed_and_every_other_edge_is_denied(): void
    {
        foreach (TransferState::cases() as $from) {
            foreach (TransferState::cases() as $to) {
                $expected = $from === $to || in_array($to->value, PrivateSendStateMachine::TRANSITIONS[$from->value], true);
                $this->assertSame($expected, PrivateSendStateMachine::canTransition($from, $to), "{$from->value} -> {$to->value}");
            }
        }
    }

    public function test_terminal_states_only_allow_the_self_edge(): void
    {
        foreach (TransferState::cases() as $state) {
            if ($state->isTerminal()) {
                $this->assertSame([], PrivateSendStateMachine::TRANSITIONS[$state->value], $state->value);
            }
        }
        $this->assertTrue(TransferState::Completed->isTerminal());
        $this->assertFalse(TransferState::Failed->isTerminal());
    }

    public function test_backward_provider_moves_are_denied(): void
    {
        $this->assertFalse(PrivateSendStateMachine::canTransition(TransferState::Completed, TransferState::Processing));
        $this->assertFalse(PrivateSendStateMachine::canTransition(TransferState::PayoutPending, TransferState::Processing));
        $this->assertFalse(PrivateSendStateMachine::canTransition(TransferState::Processing, TransferState::AwaitingDeposit));
        $this->assertFalse(PrivateSendStateMachine::canTransition(TransferState::Refunded, TransferState::Failed));
    }

    public function test_create_unknown_only_leaves_by_operator_targets(): void
    {
        $this->assertSame(['awaiting_deposit', 'create_failed'], PrivateSendStateMachine::TRANSITIONS['create_unknown']);
        $this->assertFalse(PrivateSendStateMachine::canTransition(TransferState::CreateUnknown, TransferState::Completed));
    }

    public function test_completed_is_reachable_only_from_the_poll_states(): void
    {
        $from = array_keys(array_filter(PrivateSendStateMachine::TRANSITIONS, fn ($to) => in_array('completed', $to, true)));
        $this->assertEqualsCanonicalizing(['awaiting_deposit', 'expired', 'deposit_detected', 'processing', 'provider_review', 'payout_pending'], $from);
    }

    public function test_provider_status_normalization_never_maps_unknown_to_a_state(): void
    {
        $this->assertNull(NormalizedProviderStatus::Unmapped->toTransferState());
        $this->assertNull(NormalizedProviderStatus::NotFound->toTransferState());
        $this->assertSame(TransferState::Completed, NormalizedProviderStatus::Finished->toTransferState());
        $this->assertSame(TransferState::ProviderReview, NormalizedProviderStatus::Verifying->toTransferState());
    }

    public function test_pollable_and_provider_requirement_flags_match_the_database_check(): void
    {
        $this->assertFalse(TransferState::CreateRequested->isPollable());
        $this->assertFalse(TransferState::CreateUnknown->isPollable());
        $this->assertTrue(TransferState::AwaitingDeposit->isPollable());
        $this->assertFalse(TransferState::Completed->isPollable());
        $this->assertTrue(TransferState::Completed->requiresProviderTransfer());
        $this->assertFalse(TransferState::CreateFailed->requiresProviderTransfer());
    }
}
