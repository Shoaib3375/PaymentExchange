<?php

namespace Tests\Feature\Ledger;

use App\Domain\Ledger\Exceptions\LedgerException;
use App\Domain\Ledger\JournalLine;
use App\Domain\Ledger\TrialBalance;

/**
 * AT-M02-06: property-style test. A seeded random sequence of deposits, withdrawals, reversals,
 * corrections and difference adjustments must keep every asset balanced after every operation,
 * keep non-negative accounts at or above zero, and never raise an integrity finding.
 */
class TrialBalancePropertyTest extends LedgerTestCase
{
    private function amount(): string
    {
        return mt_rand(1, 50000) . '.' . str_pad((string) mt_rand(0, 99), 2, '0', STR_PAD_LEFT);
    }

    public function test_random_operations_keep_the_trial_balance_at_zero_per_asset(): void
    {
        mt_srand(20261122);
        $custody = $this->custody($this->bdt);
        $customers = [$this->customer($this->bdt), $this->customer($this->bdt), $this->customer($this->bdt)];
        $reversible = [];   // posting references still in state posted
        $accepted = 0;
        $refused = 0;
        $trial = new TrialBalance();

        for ($i = 0; $i < 80; $i++) {
            $customer = $customers[mt_rand(0, 2)];
            $roll = mt_rand(1, 100);
            try {
                if ($roll <= 40) {
                    $result = $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, $this->amount(), $this->key('p')));
                    $reversible[$result->postingReference] = true;
                } elseif ($roll <= 65) {
                    $balance = $this->balanceOf($customer);
                    $amount = bccomp($balance, '0.01', 2) < 0 ? '0.01' : bcdiv($balance, (string) mt_rand(1, 4), 2); // may exceed: refused
                    $amount = bccomp($amount, '0', 2) === 0 ? '0.01' : $amount;
                    $result = $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00', $this->key('w'))->with(['lines' => [
                        new JournalLine($customer->id, $this->money($this->bdt, $amount), 'D'),
                        new JournalLine($custody->id, $this->money($this->bdt, $amount), 'C'),
                    ]]));
                    $reversible[$result->postingReference] = true;
                } elseif ($roll <= 85 && $reversible !== []) {
                    $ref = array_rand($reversible);
                    $result = $this->ledger->reverse($ref, $this->request($this->key('r')));
                    unset($reversible[$ref]);
                } elseif ($reversible !== []) {
                    $ref = array_rand($reversible);
                    $original = \Illuminate\Support\Facades\DB::table('journal_entries')->where('posting_reference', $ref)->first();
                    $lines = \Illuminate\Support\Facades\DB::table('ledger_postings')->where('journal_entry_id', $original->id)->orderBy('line_no')->get();
                    $newAmount = $this->amount();
                    $targets = [];
                    foreach ($lines as $l) {
                        $targets[] = new JournalLine((int) $l->ledger_account_id, $this->money($this->bdt, $newAmount), bccomp((string) $l->debit, '0', 18) > 0 ? 'D' : 'C');
                    }
                    $this->ledger->adjustDifference($ref, $targets, $this->request($this->key('a')));
                }
                $accepted++;
            } catch (LedgerException) {
                $refused++; // refused by a rule (overdraft, double reversal, zero delta, child blocks reversal)
            }

            foreach ($trial->totalsPerAsset('v2') as $total) {
                $this->assertTrue($total['balanced'], "Unbalanced after step {$i}: {$total['difference']}");
            }
        }

        $this->assertGreaterThan(20, $accepted, 'The run must exercise real postings.');
        $this->assertGreaterThan(0, $refused, 'The run must also exercise refusals.');
        $this->assertLedgerInvariants();
        foreach ($customers as $customer) {
            $this->assertGreaterThanOrEqual(0, bccomp($this->balanceOf($customer), '0', 2));
        }
    }
}
