<?php

declare(strict_types=1);

namespace App\Console\Commands\Fintech;

use App\Exceptions\Fintech\HoldRepairException;
use App\Models\User;
use App\Services\Fintech\RepairWithdrawalHold;
use Illuminate\Console\Command;
use Throwable;

/**
 * fintech:withdrawal-holds-repair {withdrawal} (Phase 2B-1, O4).
 *
 * Repairs ONE approved/processing/completed withdrawal that still has an active hold. Dry-run by default:
 * prints the decision (A debit+settle, B reconcile without debit, C ambiguous case), the evidence ids and
 * a confirm token, and writes nothing.
 *
 * --execute needs ALL of: config fintech.wallet.withdrawal_holds.repair_enabled = true (default false),
 * --confirm=<token from the dry-run>, --approval=<APPROVED HOLD_REPAIR request id> (maker-checker; the
 * command can never bypass it) and --actor=<user id holding repair-wallet-hold>.
 *
 * Exit codes (distinct, never a misleading 0):
 *   0 OK                       repair applied (A or B), or a dry-run produced a plan
 *   1 FAILED                   refused or error (stale token, approval problem, exception); nothing changed
 *   2 USAGE                    missing/invalid options
 *   3 NOTHING_TO_DO            no repair needed (idempotent re-run, withdrawal pending, no active hold)
 *   4 AMBIGUOUS_CASE_CREATED   branch C: one reconciliation case opened, no financial change
 *   5 AMBIGUOUS_CASE_EXISTS    branch C re-run: the open case already exists, nothing written
 *   6 SKIPPED                  --execute requested while the repair switch is off; NOTHING was checked or done
 */
class WithdrawalHoldsRepairCommand extends Command
{
    public const EXIT_OK = 0;

    public const EXIT_FAILED = 1;

    public const EXIT_USAGE = 2;

    public const EXIT_NOTHING_TO_DO = 3;

    public const EXIT_CASE_CREATED = 4;

    public const EXIT_CASE_EXISTS = 5;

    public const EXIT_SKIPPED = 6;

    protected $signature = 'fintech:withdrawal-holds-repair
        {withdrawal : withdraw_requests.id}
        {--execute : Apply the repair (default is a dry-run that writes nothing)}
        {--confirm= : Confirm token printed by the dry-run}
        {--approval= : Id of an APPROVED HOLD_REPAIR approval request}
        {--actor= : User id of the operator (must hold repair-wallet-hold)}';

    protected $description = 'Repair an approved withdrawal that still has an active hold (dry-run by default; needs approval, token and the repair switch).';

    public function handle(RepairWithdrawalHold $repair): int
    {
        $withdrawalId = (string) $this->argument('withdrawal');
        if (! ctype_digit($withdrawalId) || $withdrawalId === '0') {
            $this->error('USAGE: withdrawal must be a positive integer id.');

            return self::EXIT_USAGE;
        }
        $withdrawalId = (int) $withdrawalId;

        if (! $this->option('execute')) {
            return $this->dryRun($repair, $withdrawalId);
        }

        if (! RepairWithdrawalHold::enabled()) {
            $this->error('SKIPPED: withdrawal hold repair is disabled (fintech.wallet.withdrawal_holds.repair_enabled=false). Nothing was checked and nothing was changed.');

            return self::EXIT_SKIPPED;
        }

        $token = (string) $this->option('confirm');
        $approval = (string) $this->option('approval');
        $actor = (string) $this->option('actor');
        if ($token === '' || $approval === '' || ! ctype_digit($actor) || $actor === '0') {
            $this->error('USAGE: --execute requires --confirm=<token from the dry-run>, --approval=<approved HOLD_REPAIR request id> and --actor=<user id>.');

            return self::EXIT_USAGE;
        }

        $user = User::find((int) $actor);
        if ($user === null || ! $user->can('repair-wallet-hold')) {
            $this->error('FAILED: the actor does not exist or lacks the repair-wallet-hold permission. Nothing was changed.');

            return self::EXIT_FAILED;
        }

        try {
            $result = $repair->executeApproved($approval, $withdrawalId, $token, (int) $actor);
        } catch (HoldRepairException $e) {
            $this->error("FAILED [{$e->errorCode}]: {$e->getMessage()} Nothing was changed.");

            return self::EXIT_FAILED;
        } catch (Throwable $e) {
            $this->error('FAILED: '.get_class($e).': '.$e->getMessage().' The transaction was rolled back; nothing was changed.');

            return self::EXIT_FAILED;
        }

        $this->line(sprintf(
            'outcome=%s branch=%s withdrawal_id=%d hold_id=%s case_id=%s reason=%s',
            $result['outcome'], $result['branch'], $result['withdrawal_id'], $result['hold_id'] ?? '-', $result['case_id'] ?? '-', $result['reason'],
        ));

        return match ($result['outcome']) {
            RepairWithdrawalHold::OUTCOME_SETTLED_WITH_DEBIT, RepairWithdrawalHold::OUTCOME_RECONCILED => self::EXIT_OK,
            RepairWithdrawalHold::OUTCOME_CASE_CREATED => self::EXIT_CASE_CREATED,
            RepairWithdrawalHold::OUTCOME_CASE_EXISTS => self::EXIT_CASE_EXISTS,
            default => self::EXIT_NOTHING_TO_DO,
        };
    }

    private function dryRun(RepairWithdrawalHold $repair, int $withdrawalId): int
    {
        $plan = $repair->plan($withdrawalId);
        $this->line('mode=DRY-RUN (nothing is written)');

        if ($plan['decision'] === RepairWithdrawalHold::BRANCH_NONE) {
            $this->line("decision=NONE reason={$plan['reason']} withdrawal_id={$withdrawalId}");

            return self::EXIT_NOTHING_TO_DO;
        }

        $ev = $plan['evidence'];
        $this->line(sprintf(
            'decision=%s withdrawal_id=%d hold_id=%d withdrawal_status=%s withdrawal_amount=%s hold_amount=%s debit_ids=[%s] journal_ids=[%s] ledger_checked=%s reasons=[%s]',
            $plan['decision'], $plan['withdrawal_id'], $plan['hold_id'], $ev['withdrawal_status'], $ev['withdrawal_amount'], $ev['hold_amount'],
            implode(',', $ev['debit_ids']), implode(',', $ev['journal_ids']), $ev['ledger_checked'] ? 'yes' : 'no', implode(',', $ev['reasons']),
        ));
        $this->line(match ($plan['decision']) {
            RepairWithdrawalHold::BRANCH_A => 'action on execute: post ONE debit and settle the hold in one transaction',
            RepairWithdrawalHold::BRANCH_B => 'action on execute: settle the hold WITHOUT any debit (the wallet balance stays unchanged)',
            default => "action on execute: open ONE reconciliation case (severity {$plan['severity']}); NO financial change",
        });
        $this->line('confirm_token='.$plan['token']);
        $this->line('To execute: file a HOLD_REPAIR approval (maker), have a different checker approve it, then run with --execute --confirm=<token> --approval=<id> --actor=<id> while repair_enabled is true.');

        return self::EXIT_OK;
    }
}
