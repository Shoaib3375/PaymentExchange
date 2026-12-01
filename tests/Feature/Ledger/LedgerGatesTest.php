<?php

namespace Tests\Feature\Ledger;

use App\Domain\Ledger\AccountingPeriodService;
use App\Domain\Ledger\CorrectionRequest;
use App\Domain\Ledger\Exceptions\LedgerDisabledException;
use App\Domain\Ledger\LedgerFlags;
use App\Domain\Ledger\LedgerPostingService;
use App\Models\JournalEntry;
use App\Models\LedgerPosting;
use Illuminate\Support\Facades\DB;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

/**
 * Feature flag (INV-GATE-1) and off-ledger reservations (INV-HOLD-1/2, AT-M02-09).
 */
class LedgerGatesTest extends LedgerTestCase
{
    public function test_the_flags_default_to_off(): void
    {
        $defaults = (include config_path('fintech.php'))['ledger'];
        $this->assertFalse($defaults['enabled']);
        $this->assertFalse($defaults['authoritative']);
        $this->assertFalse($defaults['allow_manual_kinds']);
        $this->assertTrue($defaults['require_approver']);
    }

    public function test_every_operation_refuses_to_run_while_disabled(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $posted = $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '10.00'));
        $before = [JournalEntry::query()->count(), LedgerPosting::query()->count(), DB::table('outbox_events')->count()];

        config(['fintech.ledger.enabled' => false]);

        $this->assertRejected(fn () => $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '1.00')), LedgerDisabledException::class);
        $this->assertRejected(fn () => $this->ledger->reverse($posted->postingReference, $this->request('rev:off:0001')), LedgerDisabledException::class);
        $this->assertRejected(fn () => $this->ledger->adjustDifference($posted->postingReference, [], $this->request('adj:off:0001')), LedgerDisabledException::class);
        $this->assertRejected(fn () => (new AccountingPeriodService())->close($this->period->code, 'admin', 1, 'x', 'admin', 2), LedgerDisabledException::class);
        $this->assertSame($before, [JournalEntry::query()->count(), LedgerPosting::query()->count(), DB::table('outbox_events')->count()]);
        $this->assertFalse(LedgerFlags::enabled());
    }

    public function test_authoritative_mode_is_refused_until_governance_exists(): void
    {
        $this->expectException(RuntimeException::class);
        LedgerFlags::assertAuthoritativeAllowed();
    }

    public function test_the_service_has_no_hold_or_reservation_api_and_never_touches_holds(): void
    {
        foreach ((new ReflectionClass(LedgerPostingService::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $this->assertDoesNotMatchRegularExpression('/hold|reserv|encumb/i', $method->getName());
        }
        foreach (glob(app_path('Domain/Ledger') . '/{,Exceptions/}*.php', GLOB_BRACE) as $file) {
            $this->assertDoesNotMatchRegularExpression('/balance_holds|BalanceHold|Models\\\\Wallet|ExchangeRequest|ExchangeService/', file_get_contents($file), basename($file));
        }
    }

    public function test_posting_does_not_change_balance_holds(): void
    {
        $customer = $this->customer($this->bdt);
        $custody = $this->custody($this->bdt);
        $holdsBefore = DB::table('balance_holds')->count();

        $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '10.00'));
        $this->ledger->reverse(
            $this->ledger->post($this->depositDraft($customer, $custody, $this->bdt, '5.00'))->postingReference,
            new CorrectionRequest($this->key('rev'), 'test', 'admin', 1, 'admin', 2),
        );

        $this->assertSame($holdsBefore, DB::table('balance_holds')->count());
        $this->assertLedgerInvariants();
    }
}
