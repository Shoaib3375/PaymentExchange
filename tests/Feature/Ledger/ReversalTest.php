<?php

namespace Tests\Feature\Ledger;

use App\Domain\Ledger\CorrectionRequest;
use App\Domain\Ledger\Exceptions\InsufficientBalanceException;
use App\Domain\Ledger\Exceptions\InvalidJournalException;
use App\Domain\Ledger\Exceptions\NonAuthoritativeActorException;
use App\Domain\Ledger\Exceptions\ReversalException;
use App\Domain\Ledger\JournalLine;
use App\Models\JournalEntry;
use Illuminate\Support\Facades\DB;

/** AT-M02-08: full reversal, partial correction, difference adjustment. */
class ReversalTest extends LedgerTestCase
{
    private function funded(string $amount = '100.00'): array
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $posted = $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, $amount));

        return [$customer, $custody, $posted];
    }

    public function test_full_reversal_restores_balances_and_links_both_journals(): void
    {
        [$customer, $custody, $posted] = $this->funded();

        $reversal = $this->ledger->reverse($posted->postingReference, $this->request('rev:1:0001', 'customer error'));

        $this->assertSame('0.00', $this->balanceOf($customer));
        $this->assertSame('0.00', $this->balanceOf($custody));
        $original = JournalEntry::query()->findOrFail($posted->journalId);
        $this->assertSame('reversed', $original->status);
        $this->assertSame($reversal->journalId, (int) $original->reversed_by_id);
        $this->assertSame('customer error', $original->reversal_reason);
        $rev = JournalEntry::query()->findOrFail($reversal->journalId);
        $this->assertSame('reversal', $rev->entry_kind);
        $this->assertSame($posted->journalId, (int) $rev->reversal_of);
        $this->assertSame('admin', $rev->actor_type);
        $this->assertSame(1002, (int) $rev->approver_id);
        $this->assertSame('customer error', $rev->reason);
        $this->assertNotNull($rev->booked_at);
        $this->assertNotNull($rev->value_date);
        $this->assertSame(1, DB::table('outbox_events')->where('event_type', 'ledger.journal.reversed')->count());
        $audit = DB::table('ledger_audit_events')->where('event', 'journal_reversed')->first();
        $this->assertSame('customer error', $audit->reason);
        $this->assertSame(1001, (int) $audit->actor_id);
        $this->assertSame(1002, (int) $audit->approver_id);
        $this->assertLedgerInvariants();
    }

    public function test_reversal_replay_returns_the_same_reference(): void
    {
        [, , $posted] = $this->funded();
        $first = $this->ledger->reverse($posted->postingReference, $this->request('rev:replay:01'));
        $second = $this->ledger->reverse($posted->postingReference, $this->request('rev:replay:01'));
        $this->assertTrue($second->replayed);
        $this->assertSame($first->postingReference, $second->postingReference);
    }

    public function test_reason_actor_and_approver_rules(): void
    {
        [, , $posted] = $this->funded();
        $ref = $posted->postingReference;

        $this->assertRejected(fn () => $this->ledger->reverse($ref, new CorrectionRequest('rev:a:0001', '  ', 'admin', 1, 'admin', 2)), InvalidJournalException::class);
        $this->assertRejected(fn () => $this->ledger->reverse($ref, new CorrectionRequest('rev:b:0001', 'why', 'admin', 1)), InvalidJournalException::class);
        $this->assertRejected(fn () => $this->ledger->reverse($ref, new CorrectionRequest('rev:c:0001', 'why', 'admin', 1, 'admin', 1)), InvalidJournalException::class);
        $this->assertRejected(fn () => $this->ledger->reverse($ref, new CorrectionRequest('rev:d:0001', 'why', 'admin', null, 'admin', 2)), InvalidJournalException::class);

        config(['fintech.ledger.require_approver' => false]);
        $this->ledger->reverse($ref, new CorrectionRequest('rev:e:0001', 'why', 'admin', 1));
        $this->assertLedgerInvariants();
    }

    public function test_agio_can_never_act_or_approve(): void
    {
        [$customer, $custody, $posted] = $this->funded();

        $this->assertRejected(fn () => $this->ledger->reverse($posted->postingReference, new CorrectionRequest('rev:agio:01', 'why', 'agio', 1, 'admin', 2)), NonAuthoritativeActorException::class);
        $this->assertRejected(fn () => $this->ledger->reverse($posted->postingReference, new CorrectionRequest('rev:agio:02', 'why', 'admin', 1, 'AGIO-agent', 2)), NonAuthoritativeActorException::class);
        $this->assertRejected(fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00', null, ['actorType' => 'agio'])), NonAuthoritativeActorException::class);
        $this->assertSame('100.00', $this->balanceOf($customer));
    }

    public function test_a_journal_cannot_be_reversed_twice_and_a_reversal_cannot_be_reversed(): void
    {
        [, , $posted] = $this->funded();
        $reversal = $this->ledger->reverse($posted->postingReference, $this->request('rev:two:0001'));

        $this->assertRejected(fn () => $this->ledger->reverse($posted->postingReference, $this->request('rev:two:0002')), ReversalException::class);
        $this->assertRejected(fn () => $this->ledger->reverse($reversal->postingReference, $this->request('rev:two:0003')), ReversalException::class);
        $this->assertLedgerInvariants();
    }

    public function test_the_database_allows_only_one_reversal_per_original(): void
    {
        [, , $posted] = $this->funded();
        $this->ledger->reverse($posted->postingReference, $this->request('rev:db:00001'));

        $this->assertRejected(fn () => DB::statement(
            "INSERT INTO journal_entries (uuid, reference_type, reference_id, description, status, reversal_of, actor_type, engine, entry_kind, reason, idempotency_key, created_at, updated_at)"
            . " VALUES (gen_random_uuid(), 'adjustment', 1, 'dup reversal', 'pending', ?, 'system', 'v2', 'reversal', 'x', 'rev:db:other01', now(), now())",
            [$posted->journalId],
        ));
    }

    public function test_reversal_is_refused_when_it_would_overdraw(): void
    {
        [$customer, $custody, $posted] = $this->funded();
        $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00')->with([
            'idempotencyKey' => $this->key('wd'),
            'lines' => [
                new JournalLine($customer->id, $this->money($this->bdt, '100.00'), 'D'),
                new JournalLine($custody->id, $this->money($this->bdt, '100.00'), 'C'),
            ],
        ]));

        $this->assertRejected(fn () => $this->ledger->reverse($posted->postingReference, $this->request('rev:over:0001')), InsufficientBalanceException::class);
        $this->assertSame('0.00', $this->balanceOf($customer));
        $this->assertLedgerInvariants();
    }

    public function test_partial_correction_posts_compensating_lines_and_keeps_the_original(): void
    {
        [$customer, $custody, $posted] = $this->funded();
        $compensating = $this->depositDraft($customer, $custody, $this->bdt, '1.00', 'corr:part:0001', [
            'reason' => 'fee was charged twice', 'actorType' => 'admin', 'actorId' => 1, 'approverType' => 'admin', 'approverId' => 2,
            'lines' => [
                new JournalLine($customer->id, $this->money($this->bdt, '30.00'), 'D'),
                new JournalLine($custody->id, $this->money($this->bdt, '30.00'), 'C'),
            ],
        ]);

        $result = $this->ledger->correct($posted->postingReference, $compensating);

        $this->assertSame('70.00', $this->balanceOf($customer));
        $this->assertSame('posted', JournalEntry::query()->findOrFail($posted->journalId)->status);
        $correction = JournalEntry::query()->findOrFail($result->journalId);
        $this->assertSame('correction', $correction->entry_kind);
        $this->assertSame($posted->journalId, (int) $correction->adjustment_of_id);
        $this->assertSame(1, DB::table('outbox_events')->where('event_type', 'ledger.journal.adjusted')->count());
        $this->assertLedgerInvariants();

        // Without a reason or approver a correction is refused.
        $this->assertRejected(fn () => $this->ledger->correct($posted->postingReference, $compensating->with(['idempotencyKey' => $this->key('c'), 'approverType' => null, 'approverId' => null])), InvalidJournalException::class);
    }

    public function test_reversal_is_blocked_by_an_unreversed_correction_until_it_is_reversed(): void
    {
        [$customer, $custody, $posted] = $this->funded();
        $correction = $this->ledger->correct($posted->postingReference, $this->depositDraft($customer, $custody, $this->bdt, '1.00', 'corr:blk:0001', [
            'reason' => 'x', 'actorType' => 'admin', 'actorId' => 1, 'approverType' => 'admin', 'approverId' => 2,
            'lines' => [
                new JournalLine($customer->id, $this->money($this->bdt, '10.00'), 'D'),
                new JournalLine($custody->id, $this->money($this->bdt, '10.00'), 'C'),
            ],
        ]));

        $this->assertRejected(fn () => $this->ledger->reverse($posted->postingReference, $this->request('rev:blk:0001')), ReversalException::class);

        $this->ledger->reverse($correction->postingReference, $this->request('rev:blk:0002'));
        $this->ledger->reverse($posted->postingReference, $this->request('rev:blk:0003'));
        $this->assertSame('0.00', $this->balanceOf($customer));
        $this->assertLedgerInvariants();
    }

    public function test_difference_adjustment_posts_only_the_delta(): void
    {
        [$customer, $custody, $posted] = $this->funded('100.00');

        $result = $this->ledger->adjustDifference($posted->postingReference, [
            new JournalLine($custody->id, $this->money($this->bdt, '80.00'), 'D'),
            new JournalLine($customer->id, $this->money($this->bdt, '80.00'), 'C'),
        ], $this->request('adj:delta:001', 'amount was entered wrong'));

        $this->assertSame('80.00', $this->balanceOf($customer));
        $this->assertSame('80.00', $this->balanceOf($custody));
        $adjustment = JournalEntry::query()->findOrFail($result->journalId);
        $this->assertSame('adjustment', $adjustment->entry_kind);
        $this->assertSame($posted->journalId, (int) $adjustment->adjustment_of_id);
        $this->assertSame('amount was entered wrong', $adjustment->reason);
        $this->assertSame(2, DB::table('ledger_postings')->where('journal_entry_id', $result->journalId)->count());
        $this->assertSame(0, bccomp((string) DB::table('ledger_postings')->where('journal_entry_id', $result->journalId)->max('debit'), '20', 18));
        $this->assertLedgerInvariants();
    }

    public function test_difference_adjustment_rejects_zero_delta_and_missing_accounts(): void
    {
        [$customer, $custody, $posted] = $this->funded('100.00');

        $same = [
            new JournalLine($custody->id, $this->money($this->bdt, '100.00'), 'D'),
            new JournalLine($customer->id, $this->money($this->bdt, '100.00'), 'C'),
        ];
        $this->assertRejected(fn () => $this->ledger->adjustDifference($posted->postingReference, $same, $this->request('adj:zero:001')), ReversalException::class);
        $this->assertRejected(fn () => $this->ledger->adjustDifference($posted->postingReference, [$same[0]], $this->request('adj:miss:001')), ReversalException::class);

        // Targets that are not balanced per asset produce an unbalanced delta and are rejected.
        $lopsided = [
            new JournalLine($custody->id, $this->money($this->bdt, '90.00'), 'D'),
            new JournalLine($customer->id, $this->money($this->bdt, '80.00'), 'C'),
        ];
        $this->assertRejected(fn () => $this->ledger->adjustDifference($posted->postingReference, $lopsided, $this->request('adj:lops:001')));
        $this->assertSame('100.00', $this->balanceOf($customer));
        $this->assertLedgerInvariants();
    }

    public function test_reversal_kinds_cannot_be_posted_directly_and_manual_kinds_are_disabled(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        foreach (['reversal', 'correction', 'adjustment', 'opening_balance', 'reclass'] as $kind) {
            $this->assertRejected(fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00', null, [
                'entryKind' => $kind, 'reason' => 'x', 'approverType' => 'admin', 'approverId' => 9, 'actorType' => 'admin', 'actorId' => 1,
            ])), InvalidJournalException::class);
        }
    }
}
