<?php

namespace Tests\Feature\Ledger;

use App\Domain\Ledger\Exceptions\IdempotencyConflictException;
use App\Domain\Ledger\Exceptions\InvalidJournalException;
use App\Domain\Ledger\JournalLine;
use App\Models\JournalEntry;
use App\Models\LedgerPosting;
use Illuminate\Support\Facades\DB;

/** AT-M02-02: idempotency, enforced by the database unique key. */
class PostingIdempotencyTest extends LedgerTestCase
{
    public function test_replay_returns_the_original_reference_and_creates_nothing(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $draft = $this->depositDraft($customer, $custody, $this->bdt, '25.00');

        $first = $this->ledger->post($draft);
        $counts = [JournalEntry::query()->count(), LedgerPosting::query()->count(), DB::table('outbox_events')->count(), DB::table('ledger_audit_events')->count()];
        $second = $this->ledger->post($draft);

        $this->assertTrue($second->replayed);
        $this->assertSame($first->postingReference, $second->postingReference);
        $this->assertSame($first->journalId, $second->journalId);
        $this->assertSame($counts, [JournalEntry::query()->count(), LedgerPosting::query()->count(), DB::table('outbox_events')->count(), DB::table('ledger_audit_events')->count()]);
        $this->assertSame('25.00', $this->balanceOf($customer));
        $this->assertLedgerInvariants();
    }

    public function test_replay_ignores_trace_ids_and_line_order(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $draft = $this->depositDraft($customer, $custody, $this->bdt, '25.00');
        $first = $this->ledger->post($draft);

        $again = $draft->with(['correlationId' => 'other-trace', 'lines' => array_reverse($draft->lines)]);
        $this->assertSame($first->postingReference, $this->ledger->post($again)->postingReference);
    }

    public function test_same_key_with_different_content_is_a_conflict(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '25.00', 'dup:key:0001'));

        $this->assertRejected(
            fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '26.00', 'dup:key:0001')),
            IdempotencyConflictException::class,
        );
        $this->assertSame('25.00', $this->balanceOf($customer));
    }

    public function test_the_database_unique_key_rejects_a_second_row_with_the_same_key(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '5.00', 'db:unique:001'));

        $this->assertRejected(fn () => DB::statement(
            "INSERT INTO journal_entries (uuid, reference_type, reference_id, description, status, actor_type, engine, idempotency_key, created_at, updated_at)"
            . " VALUES (gen_random_uuid(), 'adjustment', 1, 'dup', 'pending', 'system', 'v2', 'db:unique:001', now(), now())"
        ));
    }

    public function test_key_format_is_validated(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        foreach (['', 'short', 'has space in it', str_repeat('a', 192)] as $bad) {
            $this->assertRejected(fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00', $bad)), InvalidJournalException::class);
        }
    }

    public function test_replay_does_not_hit_the_overdraft_check(): void
    {
        // A duplicate of a withdrawal must replay even though the balance is now too low to repeat it.
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '10.00'));
        $withdraw = $this->depositDraft($customer, $custody, $this->bdt, '1.00', 'wd:replay:001')->with(['lines' => [
            new JournalLine($customer->id, $this->money($this->bdt, '10.00'), 'D'),
            new JournalLine($custody->id, $this->money($this->bdt, '10.00'), 'C'),
        ]]);
        $first = $this->ledger->post($withdraw);
        $second = $this->ledger->post($withdraw);
        $this->assertTrue($second->replayed);
        $this->assertSame($first->postingReference, $second->postingReference);
        $this->assertSame('0.00', $this->balanceOf($customer));
    }
}