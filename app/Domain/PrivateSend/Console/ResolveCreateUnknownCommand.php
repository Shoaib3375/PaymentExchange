<?php

declare(strict_types=1);

namespace App\Domain\PrivateSend\Console;

use App\Domain\Money\DecimalString;
use App\Domain\PrivateSend\Enums\ReconciliationKind;
use App\Domain\PrivateSend\Enums\TransferState;
use App\Domain\PrivateSend\Exceptions\ProviderCallException;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\PrivateSendAddressHasher;
use App\Domain\PrivateSend\PrivateSendReconciliationService;
use App\Domain\PrivateSend\PrivateSendStateMachine;
use App\Domain\PrivateSend\Providers\PrivateSendProviderResolver;
use Illuminate\Console\Command;
use Throwable;

/**
 * The only way out of create_unknown in V1 (proposal 4.4). An operator confirms with ChangeNOW support first, then:
 *
 *   --found-provider-id=<id>   the transfer exists at the provider. The command reads it back (server side), copies
 *                              the pay-in details from the provider answer (the operator never types an address),
 *                              checks the amounts against the quote and moves the transfer to awaiting_deposit.
 *   --not-created              the transfer does not exist at the provider. The transfer becomes create_failed.
 *
 * Exactly one of the two options is required, plus --reason=<code>. Any other state is refused. No address is printed.
 */
class ResolveCreateUnknownCommand extends Command
{
    protected $signature = 'private-send:resolve-unknown
        {uuid : Transfer uuid}
        {--found-provider-id= : Provider transfer id confirmed with ChangeNOW support}
        {--not-created : Confirmed with ChangeNOW support that no transfer was created}
        {--reason= : Reason code, letters digits and underscores (3 to 48 characters)}
        {--operator= : Operator name for the audit trail}';

    protected $description = 'Resolve a create_unknown Private Send transfer after confirming with the provider (never prints addresses).';

    public function handle(
        PrivateSendProviderResolver $resolver,
        PrivateSendStateMachine $machine,
        PrivateSendReconciliationService $reconciliation,
        PrivateSendAddressHasher $hasher,
    ): int {
        $foundId = $this->option('found-provider-id');
        $notCreated = (bool) $this->option('not-created');
        $reason = (string) $this->option('reason');

        if (($foundId === null || $foundId === '') === ! $notCreated) {
            return $this->refuse('Give exactly one of --found-provider-id=<id> or --not-created.');
        }
        if (preg_match('/\A[a-z0-9_]{3,48}\z/', $reason) !== 1) {
            return $this->refuse('--reason must be a code of 3 to 48 characters: lower-case letters, digits and underscores.');
        }
        if ($foundId !== null && preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', (string) $foundId) !== 1) {
            return $this->refuse('--found-provider-id is not a valid provider id.');
        }
        $operator = preg_replace('/[^A-Za-z0-9_.-]/', '', (string) ($this->option('operator') ?: get_current_user())) ?: 'cli';
        $actor = 'operator:'.substr($operator, 0, 40);

        $transfer = PrivateSendTransfer::query()->where('uuid', (string) $this->argument('uuid'))->first();
        if ($transfer === null) {
            return $this->refuse('No transfer with that uuid.');
        }
        if ($transfer->state !== TransferState::CreateUnknown->value) {
            return $this->refuse("The transfer is in state {$transfer->state}. Only create_unknown can be resolved here.");
        }

        if ($notCreated) {
            $machine->apply($transfer, TransferState::CreateFailed, 'operator', [], null, $actor, $reason, ['resolution' => 'not_created'], 'operator_resolution');
            $reconciliation->resolveOpen($transfer, ReconciliationKind::CreateUnknown, $actor, $reason);
            $this->info('Resolved: the transfer is now create_failed.');

            return self::SUCCESS;
        }

        try {
            $snapshot = $resolver->forStatus((string) $transfer->provider_mode)->fetchStatus((string) $foundId);
        } catch (ProviderCallException $e) {
            return $this->refuse('The provider lookup failed ('.$e->kind->value.'). Nothing was changed.');
        }
        if (! $snapshot->found) {
            return $this->refuse('The provider does not know that id. Nothing was changed. If support confirmed no transfer exists, use --not-created.');
        }
        if ($snapshot->payinAddress === null) {
            return $this->refuse('The provider answer has no pay-in address, so it cannot be copied. Nothing was changed.');
        }
        if (! $this->amountsMatch($transfer, $snapshot->amountFrom, $snapshot->amountTo)) {
            return $this->refuse('The provider amounts differ from the quote. Nothing was changed. Investigate before resolving.');
        }
        if (PrivateSendTransfer::query()->where('provider', $transfer->provider)->where('provider_mode', $transfer->provider_mode)->where('provider_transfer_id', (string) $foundId)->exists()) {
            return $this->refuse('That provider id already belongs to another transfer. Nothing was changed.');
        }

        try {
            $machine->apply($transfer, TransferState::AwaitingDeposit, 'operator', [
                'provider_transfer_id' => (string) $foundId,
                'payin_address_enc' => $snapshot->payinAddress,
                'payin_extra_id_enc' => $snapshot->payinExtraId,
                'payin_address_hash' => $hasher->hash($snapshot->payinAddress, (string) $transfer->network_code),
                'provider_deposit_amount' => $snapshot->amountFrom,
                'provider_receive_amount' => $snapshot->amountTo,
                'create_completed_at' => now(),
                'deposit_deadline_at' => now()->addHours((int) config('private_send.transfer.deposit_window_hours', 24)),
                'next_sync_at' => now(),
            ], null, $actor, $reason, ['resolution' => 'found_at_provider'], 'operator_resolution');
        } catch (Throwable $e) {
            return $this->refuse('Could not store the provider transfer ('.$e::class.'). Nothing was changed.');
        }
        $reconciliation->resolveOpen($transfer, ReconciliationKind::CreateUnknown, $actor, $reason, null, (string) $foundId);
        $this->info('Resolved: the transfer is now awaiting_deposit and will be polled.');

        return self::SUCCESS;
    }

    private function amountsMatch(PrivateSendTransfer $transfer, ?string $from, ?string $to): bool
    {
        try {
            if ($from !== null && DecimalString::parse($from)->compareTo(DecimalString::parse((string) $transfer->deposit_amount)) !== 0) {
                return false;
            }
            if ($to !== null && DecimalString::parse($to)->compareTo(DecimalString::parse((string) $transfer->receive_amount)) !== 0) {
                return false;
            }
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
