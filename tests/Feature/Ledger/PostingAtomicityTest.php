<?php

namespace Tests\Feature\Ledger;

use App\Domain\Ledger\LedgerOutboxWriter;
use App\Domain\Ledger\LedgerPostingService;
use App\Domain\Ledger\OutboxTableWriter;
use App\Models\JournalEntry;
use App\Models\LedgerPosting;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** AT-M02-04: journal, lines, audit evidence and outbox event commit or roll back together. */
class PostingAtomicityTest extends LedgerTestCase
{
    private function counts(): array
    {
        return [
            JournalEntry::query()->count(), LedgerPosting::query()->count(),
            DB::table('outbox_events')->count(), DB::table('ledger_audit_events')->count(),
        ];
    }

    public function test_a_posting_writes_audit_evidence_and_one_outbox_event_in_the_same_transaction(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $before = $this->counts();

        $result = $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '12.34', null, ['correlationId' => 'corr-1']));

        $after = $this->counts();
        $this->assertSame([1, 2, 1, 1], array_map(fn ($a, $b) => $a - $b, $after, $before));
        $event = DB::table('outbox_events')->where('event_type', 'ledger.journal.posted')->latest('id')->first();
        $payload = json_decode($event->payload, true);
        $this->assertSame($result->postingReference, $payload['data']['posting_reference']);
        $this->assertSame('12.34', array_values($payload['data']['assets'])[0]);
        $this->assertSame('corr-1', $payload['correlation_id']);
        $this->assertArrayNotHasKey('user_id', $payload['data']);
        $audit = DB::table('ledger_audit_events')->latest('id')->first();
        $this->assertSame('journal_posted', $audit->event);
        $this->assertSame($result->journalId, (int) $audit->journal_entry_id);
        $this->assertLedgerInvariants();
    }

    public function test_an_outbox_failure_rolls_back_journal_lines_and_audit_row(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $failing = new LedgerPostingService(outbox: new class implements LedgerOutboxWriter {
            public function write(string $eventType, string $entityType, string $entityId, array $data, ?string $correlationId = null): void
            {
                throw new RuntimeException('outbox down');
            }
        });
        $before = $this->counts();

        $this->assertRejected(fn () => $failing->post($this->depositDraft($customer, $custody, $this->bdt, '10.00', 'atom:fail:001')), RuntimeException::class);

        $this->assertSame($before, $this->counts());
        // The key is free again: a healthy service can post it.
        $ok = (new LedgerPostingService(outbox: new OutboxTableWriter()))->post($this->depositDraft($customer, $custody, $this->bdt, '10.00', 'atom:fail:001'));
        $this->assertFalse($ok->replayed);
    }

    public function test_an_outer_business_transaction_rolls_back_the_posting_too(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $before = $this->counts();

        try {
            DB::transaction(function () use ($customer, $custody) {
                $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '10.00', 'outer:tx:0001'));
                throw new RuntimeException('business failure after posting');
            });
            $this->fail('exception expected');
        } catch (RuntimeException $e) {
            $this->assertSame('business failure after posting', $e->getMessage());
        }

        $this->assertSame($before, $this->counts());
    }
}
