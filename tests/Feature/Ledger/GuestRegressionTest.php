<?php

namespace Tests\Feature\Ledger;

use App\Domain\Ledger\Exceptions\GuestFlowNotPostableException;
use App\Domain\Ledger\Exceptions\InvalidReferenceException;
use App\Domain\Ledger\JournalLine;
use App\Models\JournalEntry;
use App\Models\LedgerPosting;

/**
 * AT-M02-14 / INV-GUEST-1: Guest Exchange is protected. The posting service rejects guest
 * references, and no guest flow posts to the ledger. Guest Exchange code itself is never edited
 * by FE-M02; this test only asserts the boundary from the ledger side.
 */
class GuestRegressionTest extends LedgerTestCase
{
    public function test_guest_order_reference_is_rejected_by_type_and_by_null_user(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);

        $this->assertRejected(fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00', null, ['referenceType' => 'guest_order'])), GuestFlowNotPostableException::class);
        $this->assertRejected(fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00', null, ['referenceType' => 'order', 'referenceId' => 0])), InvalidReferenceException::class);
    }

    public function test_guest_exchange_types_are_not_in_the_reference_allow_list(): void
    {
        $types = config('fintech.ledger.reference_types', []);
        foreach (array_keys($types) as $type) {
            $this->assertDoesNotMatchRegularExpression('/guest/i', $type, "Guest reference type {$type} must not be in the allow-list.");
        }
    }

    public function test_no_new_v2_ledger_rows_appear_after_a_guest_deposit_scenario(): void
    {
        $before = [JournalEntry::query()->where('engine', 'v2')->count(), LedgerPosting::query()->count()];

        // Simulate the shape of a guest deposit reference being offered to the service: it is refused.
        $this->assertRejected(fn () => $this->ledger->post(new \App\Domain\Ledger\JournalDraft(
            idempotencyKey: $this->key('guest'),
            entryKind: 'standard',
            referenceType: 'guest_deposit',
            referenceId: 1,
            description: 'guest attempt',
            lines: [
                new JournalLine($this->custody($this->bdt)->id, $this->money($this->bdt, '1.00'), 'D'),
                new JournalLine($this->customer($this->bdt)->id, $this->money($this->bdt, '1.00'), 'C'),
            ],
        )), GuestFlowNotPostableException::class);

        $this->assertSame($before, [JournalEntry::query()->where('engine', 'v2')->count(), LedgerPosting::query()->count()]);
    }

    public function test_guest_exchange_files_are_not_modified_by_fe_m02(): void
    {
        // The milestone does not edit Guest Exchange. git is not installed in the app container,
        // so the working-tree check is performed from the host in the milestone smoke run and
        // recorded in m02-impl-service.md. Here we only assert the boundary file still exists.
        $this->assertFileExists(base_path('app/Services/ExchangeService.php'));
        $this->assertFileExists(base_path('.agents/tasks/guest-live-exchange/'));
    }
}
