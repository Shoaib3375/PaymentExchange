<?php

namespace App\Domain\Ledger;

use App\Domain\Ledger\Exceptions\InvalidJournalException;
use App\Domain\Ledger\Exceptions\PeriodException;
use App\Domain\Ledger\Exceptions\UnbalancedJournalException;
use App\Models\AccountingPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Accounting periods (FE-M02). Periods are never auto-created
 * (fintech.ledger.auto_create_periods is false) and never reopened. Closing is a deliberate,
 * approved action; it is never scheduled or automated here.
 */
class AccountingPeriodService
{
    public function __construct(
        private readonly ?LedgerOutboxWriter $outbox = null,
        private readonly ?LedgerAuditWriter $audit = null,
        private readonly ?TrialBalance $trialBalance = null,
    ) {
    }

    /**
     * Open a period [startsAt, endsAt). Overlap is rejected by the database trigger under an
     * advisory lock; this method only validates shape and maps errors.
     *
     * @throws PeriodException
     */
    public function open(string $code, CarbonImmutable $startsAt, CarbonImmutable $endsAt): AccountingPeriod
    {
        if (! preg_match('/^[A-Za-z0-9_\-]{1,20}$/', $code)) {
            throw new PeriodException('Invalid period code.');
        }

        $startsAt = $startsAt->utc();
        $endsAt = $endsAt->utc();
        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            throw new PeriodException('Period end must be after its start.');
        }

        try {
            return AccountingPeriod::query()->create([
                'code'      => $code,
                'starts_at' => $startsAt,
                'ends_at'   => $endsAt,
                'status'    => 'open',
            ]);
        } catch (QueryException $e) {
            $state = (string) $e->getCode();
            if (in_array($state, ['23P01', '23505'], true)) {
                throw new PeriodException('Period overlaps an existing period or its code/start already exists.', 0, $e);
            }

            throw $e;
        }
    }

    /**
     * Close a period (final: no reopen). Takes the period row FOR UPDATE first, so it waits for
     * in-flight postings (which hold it FOR SHARE) and blocks new ones. Requires: no pending v2
     * journal, every posted journal has at least two postings, and debits equal credits per
     * asset over the period. Records a hash of the per-account, per-asset totals. After closing,
     * errors are corrected by compensating journals in an open period (never by editing).
     *
     * Needs a reason and, when fintech.ledger.require_approver is true, an approver who differs
     * from the actor.
     *
     * @throws PeriodException|UnbalancedJournalException|InvalidJournalException
     */
    public function close(
        string $code,
        string $actorType,
        ?int $actorId,
        string $reason,
        ?string $approverType = null,
        ?int $approverId = null,
    ): AccountingPeriod {
        LedgerFlags::assertEnabled();
        ActorRules::assert($actorType, $actorId, 'actor');
        if ($approverType !== null || $approverId !== null) {
            if ($approverType === null || $approverId === null) {
                throw new InvalidJournalException('Approver type and id must be given together.');
            }
            ActorRules::assert($approverType, $approverId, 'approver');
        }
        if (trim($reason) === '') {
            throw new InvalidJournalException('A reason is required to close a period.');
        }
        if (config('fintech.ledger.require_approver', true)) {
            if ($approverType === null) {
                throw new InvalidJournalException('An approver is required to close a period.');
            }
            if ($approverType === $actorType && $approverId === $actorId) {
                throw new InvalidJournalException('The approver must differ from the actor.');
            }
        }
        $trial = $this->trialBalance ?? new TrialBalance();
        $outbox = $this->outbox ?? new OutboxTableWriter();
        $audit = $this->audit ?? new LedgerAuditWriter(app(\App\Domain\Audit\FinancialAuditWriter::class));

        DB::transaction(function () use ($code, $actorType, $actorId, $reason, $approverType, $approverId, $trial, $outbox, $audit) {
            $period = DB::selectOne('SELECT * FROM accounting_periods WHERE code = ? FOR UPDATE', [$code]);
            if ($period === null) {
                throw new PeriodException('Period not found.');
            }
            if ($period->status !== 'open') {
                throw new PeriodException('Period is not open.');
            }
            $problems = $trial->periodProblems((int) $period->id);
            if ($problems['pending'] > 0) {
                throw new PeriodException('Period has pending journals.');
            }
            if ($problems['journals_without_two_postings'] > 0) {
                throw new PeriodException('Period has journals with fewer than two postings.');
            }
            if ($problems['unbalanced_assets'] !== []) {
                throw new UnbalancedJournalException('Period is not balanced for: ' . implode(', ', $problems['unbalanced_assets']));
            }
            $hash = $trial->periodHash((int) $period->id);
            $now = CarbonImmutable::now('UTC');
            $stamp = $now->format('Y-m-d H:i:s.uP');
            DB::update(
                "UPDATE accounting_periods SET status = 'closed', closed_at = ?, closed_by_type = ?, closed_by_id = ?,"
                . ' close_reason = ?, trial_balance_hash = ?, updated_at = ? WHERE id = ?',
                [$stamp, $actorType, $actorId, $reason, $hash, $stamp, $period->id],
            );
            $audit->write('period_closed', null, (int) $period->id, $actorType, $actorId, $approverType, $approverId, $reason, $hash, null, ['period' => $code]);
            $outbox->write('ledger.period.closed', 'accounting_period', (string) $code, [
                'period'             => $code,
                'trial_balance_hash' => $hash,
                'closed_at'          => $now->format('Y-m-d\TH:i:s.u\Z'),
            ]);
        });

        return AccountingPeriod::query()->where('code', $code)->firstOrFail();
    }

    /** The open period containing $at, or null. */
    public function openPeriodAt(CarbonImmutable $at): ?AccountingPeriod
    {
        return AccountingPeriod::query()
            ->where('status', 'open')
            ->where('starts_at', '<=', $at)
            ->where('ends_at', '>', $at)
            ->first();
    }
}
