<?php

namespace Tests\Feature\Ledger;

use App\Domain\Ledger\AccountingPeriodService;
use App\Domain\Ledger\ChartOfAccounts;
use App\Domain\Ledger\Dimensions;
use App\Domain\Ledger\Exceptions\AccountTypeNotEnabledException;
use App\Domain\Ledger\Exceptions\InvalidAccountException;
use App\Domain\Ledger\Exceptions\MappingNotApprovedException;
use App\Domain\Ledger\Exceptions\PeriodException;
use App\Domain\Ledger\LedgerWriteScope;
use App\Models\AccountingPeriod;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\LedgerAuditEvent;
use App\Models\LedgerPosting;
use App\Services\LedgerService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * FE-M02 Part 1: schema, chart of accounts, periods, dimensions and DB-level immutability.
 * Each rejected statement runs inside a savepoint so the surrounding test transaction survives.
 */
class LedgerSchemaTest extends TestCase
{
    private ChartOfAccounts $chart;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chart = new ChartOfAccounts();
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function approveTypes(array $codes): void
    {
        DB::table('ledger_account_types')->whereIn('code', $codes)->update([
            'status' => 'APPROVED', 'enabled' => true, 'approved_by' => 'test', 'approved_at' => now(),
        ]);
    }

    private ?Currency $usdt = null;

    private function usdt(): Currency
    {
        if ($this->usdt !== null) {
            return $this->usdt;
        }
        [$usdt] = $this->makeStablecoins();
        $usdt->forceFill(['asset_key' => 'TEST:USDT:' . $usdt->id])->save();

        return $this->usdt = $usdt->refresh();
    }

    private function otherCurrency(): Currency
    {
        return Currency::factory()->create([
            'code' => 'XTST', 'name' => 'Other test asset', 'symbol' => 'X', 'type' => 'stablecoin', 'status' => 'active',
            'conversion_rate' => '1.00000000', 'rate_to_base' => '1.00000000', 'decimal_places' => 6,
        ]);
    }

    private function openPeriod(): AccountingPeriod
    {
        return (new AccountingPeriodService())->open(
            'T' . random_int(1000, 9999),
            CarbonImmutable::now()->subDay(),
            CarbonImmutable::now()->addDays(30),
        );
    }

    private function assertRejected(callable $work, string $messagePart = ''): void
    {
        try {
            DB::transaction($work);
        } catch (\Throwable $e) {
            if ($messagePart !== '') {
                $this->assertStringContainsString($messagePart, $e->getMessage());
            }
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Expected the statement to be rejected.');
    }

    /** @return array{0:int,1:int,2:int,3:Currency} journal id, debit account id, credit account id, currency */
    private function pendingV2Journal(AccountingPeriod $period, bool $withLines = true): array
    {
        $usdt = $this->usdt();
        $this->approveTypes(['CUSTODY', 'USER_LIABILITY']);
        $user = $this->makeUser();
        $custody = $this->chart->createOrGetAccount('platform', null, $usdt->id, 'CUSTODY');
        $liability = $this->chart->createOrGetAccount('user', $user->id, $usdt->id, 'USER_LIABILITY');

        $journalId = DB::table('journal_entries')->insertGetId([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'reference_type' => 'deposit_request', 'reference_id' => 1, 'description' => 'schema test',
            'status' => 'pending', 'actor_type' => 'system', 'engine' => 'v2',
            'idempotency_key' => 'test:' . bin2hex(random_bytes(6)), 'content_hash' => str_repeat('a', 64),
            'posting_reference' => 'LJ-' . strtoupper(bin2hex(random_bytes(8))), 'entry_kind' => 'standard',
            'booked_at' => now(), 'value_date' => now()->toDateString(), 'accounting_period_id' => $period->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        if ($withLines) {
            foreach ([[$custody->id, '10', '0', 1], [$liability->id, '0', '10', 2]] as [$accountId, $debit, $credit, $line]) {
                DB::table('ledger_postings')->insert([
                    'journal_entry_id' => $journalId, 'ledger_account_id' => $accountId, 'debit' => $debit,
                    'credit' => $credit, 'currency_id' => $usdt->id, 'line_no' => $line,
                ]);
            }
        }

        return [$journalId, $custody->id, $liability->id, $usdt];
    }

    private function postJournal(int $journalId): void
    {
        DB::table('journal_entries')->where('id', $journalId)->update(['status' => 'posted', 'posted_at' => now()]);
    }

    // ── feature flags and seeds ──────────────────────────────────────────────

    public function test_ledger_flags_default_off(): void
    {
        $this->assertFalse(config('fintech.ledger.enabled'));
        $this->assertFalse(config('fintech.ledger.authoritative'));
        $this->assertFalse(config('fintech.ledger.allow_manual_kinds'));
        $this->assertTrue(config('fintech.ledger.require_approver'));
    }

    public function test_seeded_chart_is_proposed_and_disabled(): void
    {
        $types = DB::table('ledger_account_types')->get();
        $this->assertCount(count(config('fintech.ledger.chart_of_accounts.types')), $types);
        foreach (['CASH', 'BANK', 'CUSTODY', 'USER_LIABILITY', 'PROVIDER_RECEIVABLE', 'PROVIDER_PAYABLE', 'CLEARING',
            'SUSPENSE', 'FEE_REVENUE', 'NETWORK_FEE_EXPENSE', 'FX_GAIN', 'FX_LOSS', 'OPERATIONAL_EXPENSE'] as $code) {
            $this->assertTrue($types->contains('code', $code), "{$code} missing");
        }
        $this->assertSame(0, $types->where('enabled', true)->count());
        $this->assertSame(0, $types->where('status', '!=', 'PROPOSED')->count());
        $this->assertSame(0, DB::table('ledger_account_mappings')->where('enabled', true)->count());
        $this->assertSame(0, DB::table('ledger_account_mappings')->where('status', '!=', 'PROPOSED')->count());
    }

    public function test_database_refuses_enabled_without_approval(): void
    {
        $this->assertRejected(fn () => DB::table('ledger_account_types')->where('code', 'CASH')->update(['enabled' => true]));
    }

    public function test_sync_is_idempotent_and_never_overwrites_approved_rows(): void
    {
        $this->approveTypes(['CASH']);
        $result = $this->chart->syncProposedDefaults();
        $this->assertSame(['types' => 0, 'mappings' => 0], $result);
        $this->assertSame('APPROVED', DB::table('ledger_account_types')->where('code', 'CASH')->value('status'));
    }

    // ── chart of accounts validation ─────────────────────────────────────────

    public function test_proposed_type_cannot_create_account(): void
    {
        $usdt = $this->usdt();
        $this->expectException(AccountTypeNotEnabledException::class);
        $this->chart->createOrGetAccount('platform', null, $usdt->id, 'CUSTODY');
    }

    public function test_unknown_type_cannot_create_account(): void
    {
        $usdt = $this->usdt();
        $this->expectException(AccountTypeNotEnabledException::class);
        $this->chart->createOrGetAccount('platform', null, $usdt->id, 'NOPE');
    }

    public function test_enabled_type_creates_v2_account_idempotently(): void
    {
        $usdt = $this->usdt();
        $this->approveTypes(['CUSTODY']);

        $a = $this->chart->createOrGetAccount('platform', null, $usdt->id, 'CUSTODY');
        $b = $this->chart->createOrGetAccount('platform', null, $usdt->id, 'CUSTODY');

        $this->assertSame($a->id, $b->id);
        $this->assertSame('v2', $a->engine);
        $this->assertSame('ASSET', $a->account_class);
        $this->assertSame('D', $a->normal_side);
        $this->assertFalse($a->allow_negative);
        $this->assertSame(1, LedgerAccount::query()->where('currency_id', $usdt->id)->count());
    }

    public function test_owner_type_and_owner_id_rules(): void
    {
        $usdt = $this->usdt();
        $this->approveTypes(['USER_LIABILITY', 'CUSTODY']);

        foreach ([
            fn () => $this->chart->createOrGetAccount('platform', null, $usdt->id, 'USER_LIABILITY'),
            fn () => $this->chart->createOrGetAccount('user', null, $usdt->id, 'USER_LIABILITY'),
            fn () => $this->chart->createOrGetAccount('platform', 5, $usdt->id, 'CUSTODY'),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected InvalidAccountException');
            } catch (InvalidAccountException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_currency_rules_and_negative_escalation(): void
    {
        $usdt = $this->usdt();
        $this->approveTypes(['CUSTODY', 'CLEARING']);

        try {
            $this->chart->createOrGetAccount('platform', null, $usdt->id, 'CUSTODY', null, null, true);
            $this->fail('Negative escalation must be rejected');
        } catch (InvalidAccountException) {
            $this->addToAssertionCount(1);
        }

        $this->assertTrue($this->chart->createOrGetAccount('platform', null, $usdt->id, 'CLEARING')->allow_negative);

        $usdt->forceFill(['legacy_pooled' => true])->save();
        $this->expectException(InvalidAccountException::class);
        $this->chart->createOrGetAccount('platform', null, $usdt->id, 'CUSTODY');
    }

    public function test_currency_without_asset_key_is_rejected(): void
    {
        [$usdt] = $this->makeStablecoins();
        $usdt->forceFill(['asset_key' => null])->save();
        $this->approveTypes(['CUSTODY']);
        $this->expectException(InvalidAccountException::class);
        $this->chart->createOrGetAccount('platform', null, $usdt->id, 'CUSTODY');
    }

    public function test_parent_must_match_currency_and_class(): void
    {
        $usdt = $this->usdt();
        $this->approveTypes(['CUSTODY', 'BANK', 'FEE_REVENUE']);
        $custody = $this->chart->createOrGetAccount('platform', null, $usdt->id, 'CUSTODY');

        $child = $this->chart->createOrGetAccount('platform', null, $usdt->id, 'BANK', 'child', $custody->id);
        $this->assertSame($custody->id, $child->parent_id);

        $this->expectException(InvalidAccountException::class);
        $this->chart->createOrGetAccount('platform', null, $usdt->id, 'FEE_REVENUE', null, $custody->id);
    }

    public function test_mapping_resolves_only_when_mapping_and_type_are_approved(): void
    {
        try {
            $this->chart->resolveMapping('deposit_confirmed', 'customer', 'C');
            $this->fail('PROPOSED mapping must not resolve');
        } catch (MappingNotApprovedException) {
            $this->addToAssertionCount(1);
        }

        DB::table('ledger_account_mappings')->where(['event_type' => 'deposit_confirmed', 'leg_role' => 'customer'])
            ->update(['status' => 'APPROVED', 'enabled' => true, 'approved_by' => 'test', 'approved_at' => now()]);

        try {
            $this->chart->resolveMapping('deposit_confirmed', 'customer', 'C');
            $this->fail('Mapping with a disabled account type must not resolve');
        } catch (MappingNotApprovedException) {
            $this->addToAssertionCount(1);
        }

        $this->approveTypes(['USER_LIABILITY']);
        $this->assertSame('USER_LIABILITY', $this->chart->resolveMapping('deposit_confirmed', 'customer', 'C')->code);
    }

    public function test_type_class_and_side_must_be_consistent(): void
    {
        $this->assertRejected(fn () => DB::table('ledger_account_types')->insert([
            'code' => 'BAD_TYPE', 'account_class' => 'ASSET', 'normal_side' => 'C',
            'allowed_owner_types' => '["platform"]', 'created_at' => now(), 'updated_at' => now(),
        ]));

        $this->expectException(InvalidAccountException::class);
        $this->chart->assertTypeDefinition('BAD', 'LIABILITY', 'D', ['platform']);
    }

    // ── dimensions ───────────────────────────────────────────────────────────

    public function test_dimensions_default_from_account_and_reject_contradictions(): void
    {
        $account = new LedgerAccount(['owner_type' => 'user', 'owner_id' => 7]);
        $account->owner_id = 7;
        $dims = (new Dimensions(null, 3))->resolveFor($account);
        $this->assertSame(7, $dims->userId);
        $this->assertSame(3, $dims->walletId);
        $this->assertSame('7', (string) $dims->toColumns()['dim_user_id']);

        $this->expectException(InvalidAccountException::class);
        (new Dimensions(8))->resolveFor($account);
    }

    public function test_dimension_ids_must_be_positive(): void
    {
        $this->expectException(InvalidAccountException::class);
        new Dimensions(0);
    }

    // ── periods ──────────────────────────────────────────────────────────────

    public function test_periods_reject_overlap_and_bad_range(): void
    {
        $svc = new AccountingPeriodService();
        $start = CarbonImmutable::parse('2040-01-01 00:00:00', 'UTC');
        $svc->open('2040-01', $start, $start->addMonth());

        foreach ([
            fn () => $svc->open('2040-X', $start->addDays(10), $start->addDays(40)),
            fn () => $svc->open('2040-Y', $start->addMonth(), $start),
        ] as $call) {
            try {
                DB::transaction($call);
                $this->fail('Expected PeriodException');
            } catch (PeriodException) {
                $this->addToAssertionCount(1);
            }
        }

        $svc->open('2040-02', $start->addMonth(), $start->addMonths(2));
        $this->assertSame('2040-02', $svc->openPeriodAt($start->addMonth()->addHour())->code);
    }

    public function test_period_closes_once_and_is_final(): void
    {
        $period = $this->openPeriod();

        $this->assertRejected(fn () => DB::table('accounting_periods')->where('id', $period->id)->update(['starts_at' => now()]));
        $this->assertRejected(fn () => DB::table('accounting_periods')->where('id', $period->id)->update(['status' => 'closed']));

        DB::table('accounting_periods')->where('id', $period->id)->update([
            'status' => 'closed', 'closed_at' => now(), 'closed_by_type' => 'admin', 'trial_balance_hash' => str_repeat('b', 64),
        ]);

        $this->assertRejected(fn () => DB::table('accounting_periods')->where('id', $period->id)->update(['status' => 'open', 'closed_at' => null, 'trial_balance_hash' => null]));
        $this->assertRejected(fn () => DB::table('accounting_periods')->where('id', $period->id)->delete());
        $this->assertRejected(fn () => DB::statement('TRUNCATE accounting_periods CASCADE'));

        $this->expectException(\LogicException::class);
        $period->refresh()->update(['close_reason' => 'x']);
    }

    // ── DB-level immutability ────────────────────────────────────────────────

    public function test_balanced_v2_journal_posts_and_is_then_immutable(): void
    {
        $period = $this->openPeriod();
        [$journalId] = $this->pendingV2Journal($period);

        $this->postJournal($journalId);
        $this->assertSame('posted', DB::table('journal_entries')->where('id', $journalId)->value('status'));

        $postingId = DB::table('ledger_postings')->where('journal_entry_id', $journalId)->value('id');

        $this->assertRejected(fn () => DB::table('ledger_postings')->where('id', $postingId)->update(['debit' => '99']), 'immutable');
        $this->assertRejected(fn () => DB::table('ledger_postings')->where('id', $postingId)->delete(), 'immutable');
        $this->assertRejected(fn () => DB::statement('TRUNCATE ledger_postings'), 'immutable');
        $this->assertRejected(fn () => DB::statement('TRUNCATE ledger_postings CASCADE'), 'immutable');
        $this->assertRejected(fn () => DB::table('journal_entries')->where('id', $journalId)->update(['description' => 'edited']), 'immutable');
        $this->assertRejected(fn () => DB::table('journal_entries')->where('id', $journalId)->update(['status' => 'pending']), 'transition');
        $this->assertRejected(fn () => DB::table('journal_entries')->where('id', $journalId)->delete(), 'immutable');
        $this->assertRejected(fn () => DB::statement('TRUNCATE journal_entries CASCADE'), 'immutable');
        $this->assertRejected(fn () => DB::table('journal_entries')->where('id', $journalId)->update(['status' => 'reversed', 'reversed_at' => now(), 'reversal_reason' => 'r', 'reversed_by_id' => $journalId]), 'reversal');

        $this->assertSame(2, DB::table('ledger_postings')->where('journal_entry_id', $journalId)->count());
    }

    public function test_cannot_add_postings_to_posted_journal(): void
    {
        $period = $this->openPeriod();
        [$journalId, $debitAcc, , $usdt] = $this->pendingV2Journal($period);
        $this->postJournal($journalId);

        $this->assertRejected(fn () => DB::table('ledger_postings')->insert([
            'journal_entry_id' => $journalId, 'ledger_account_id' => $debitAcc, 'debit' => '1', 'credit' => '0', 'currency_id' => $usdt->id,
        ]), 'posted');
    }

    public function test_unbalanced_or_short_journal_cannot_be_posted(): void
    {
        $period = $this->openPeriod();

        [$empty] = $this->pendingV2Journal($period, false);
        $this->assertRejected(fn () => $this->postJournal($empty), 'at least 2');

        [$one, $acc, , $usdt] = $this->pendingV2Journal($period, false);
        DB::table('ledger_postings')->insert(['journal_entry_id' => $one, 'ledger_account_id' => $acc, 'debit' => '5', 'credit' => '0', 'currency_id' => $usdt->id]);
        DB::table('ledger_postings')->insert(['journal_entry_id' => $one, 'ledger_account_id' => $acc, 'debit' => '5', 'credit' => '0', 'currency_id' => $usdt->id]);
        $this->assertRejected(fn () => $this->postJournal($one), 'balanced');
    }

    public function test_v2_posting_rules_are_enforced_by_the_database(): void
    {
        $period = $this->openPeriod();
        [$journalId, $acc, , $usdt] = $this->pendingV2Journal($period, false);
        $other = $this->otherCurrency();

        $base = ['journal_entry_id' => $journalId, 'ledger_account_id' => $acc, 'currency_id' => $usdt->id];
        $this->assertRejected(fn () => DB::table('ledger_postings')->insert($base + ['debit' => '1', 'credit' => '1']), 'one positive');
        $this->assertRejected(fn () => DB::table('ledger_postings')->insert($base + ['debit' => '0', 'credit' => '0']), 'one positive');
        $this->assertRejected(fn () => DB::table('ledger_postings')->insert($base + ['debit' => '-1', 'credit' => '0']), 'one positive');
        $this->assertRejected(fn () => DB::table('ledger_postings')->insert(['currency_id' => $other->id] + $base + ['debit' => '1', 'credit' => '0']), 'currency');

        DB::table('ledger_accounts')->where('id', $acc)->update(['active' => false]);
        $this->assertRejected(fn () => DB::table('ledger_postings')->insert($base + ['debit' => '1', 'credit' => '0']), 'active v2');
    }

    public function test_period_must_be_open_and_contain_booking_time_to_post(): void
    {
        $closed = $this->openPeriod();
        [$journalId] = $this->pendingV2Journal($closed);
        DB::table('accounting_periods')->where('id', $closed->id)->update([
            'status' => 'closed', 'closed_at' => now(), 'closed_by_type' => 'admin', 'trial_balance_hash' => str_repeat('c', 64),
        ]);
        $this->assertRejected(fn () => $this->postJournal($journalId), 'period');
    }

    public function test_booking_time_outside_period_cannot_post(): void
    {
        $period = $this->openPeriod();
        [$journalId] = $this->pendingV2Journal($period);
        // booked_at is immutable after insert, so build a second journal booked outside the period.
        $outside = DB::table('journal_entries')->insertGetId([
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'reference_type' => 'deposit_request', 'reference_id' => 2,
            'description' => 'outside', 'status' => 'pending', 'actor_type' => 'system', 'engine' => 'v2',
            'idempotency_key' => 'test:' . bin2hex(random_bytes(6)), 'content_hash' => str_repeat('a', 64),
            'posting_reference' => 'LJ-' . strtoupper(bin2hex(random_bytes(8))), 'entry_kind' => 'standard',
            'booked_at' => now()->addYears(5), 'value_date' => now()->toDateString(), 'accounting_period_id' => $period->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (DB::table('ledger_postings')->where('journal_entry_id', $journalId)->get() as $p) {
            DB::table('ledger_postings')->insert([
                'journal_entry_id' => $outside, 'ledger_account_id' => $p->ledger_account_id, 'debit' => $p->debit,
                'credit' => $p->credit, 'currency_id' => $p->currency_id,
            ]);
        }
        $this->assertRejected(fn () => $this->postJournal($outside), 'outside');
    }

    public function test_v2_journal_must_be_inserted_pending_and_complete_when_posted(): void
    {
        $period = $this->openPeriod();
        $row = [
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'reference_type' => 'deposit_request', 'reference_id' => 3,
            'description' => 'x', 'actor_type' => 'system', 'engine' => 'v2', 'created_at' => now(), 'updated_at' => now(),
        ];
        $this->assertRejected(fn () => DB::table('journal_entries')->insert($row + ['status' => 'posted']), 'pending');

        // Reason is required for non-standard kinds; a reversal needs reversal_of.
        $this->assertRejected(fn () => DB::table('journal_entries')->insert($row + ['status' => 'pending', 'entry_kind' => 'reversal']));
        $this->assertRejected(fn () => DB::table('journal_entries')->insert($row + ['status' => 'pending', 'entry_kind' => 'adjustment']));
        $this->assertRejected(fn () => DB::table('journal_entries')->insert($row + ['status' => 'pending', 'entry_kind' => 'bogus']));
        $this->assertNotNull($period);
    }

    public function test_audit_events_are_append_only(): void
    {
        $id = DB::table('ledger_audit_events')->insertGetId(['event' => 'period_opened', 'actor_type' => 'system', 'created_at' => now()]);

        $this->assertRejected(fn () => DB::table('ledger_audit_events')->where('id', $id)->update(['reason' => 'x']), 'immutable');
        $this->assertRejected(fn () => DB::table('ledger_audit_events')->where('id', $id)->delete(), 'immutable');
        $this->assertRejected(fn () => DB::statement('TRUNCATE ledger_audit_events'), 'immutable');

        $event = LedgerAuditEvent::query()->create(['event' => 'period_closed', 'actor_type' => 'system']);
        $this->expectException(\LogicException::class);
        $event->update(['reason' => 'x']);
    }

    public function test_account_identity_is_frozen_once_it_has_postings(): void
    {
        $period = $this->openPeriod();
        [$journalId, $debitAcc] = $this->pendingV2Journal($period);
        $this->postJournal($journalId);
        $other = $this->otherCurrency();

        $this->assertRejected(fn () => DB::table('ledger_accounts')->where('id', $debitAcc)->update(['currency_id' => $other->id]), 'identity');
        $this->assertRejected(fn () => DB::table('ledger_accounts')->where('id', $debitAcc)->update(['account_class' => 'LIABILITY']), 'identity');
        $this->assertRejected(fn () => DB::table('ledger_accounts')->where('id', $debitAcc)->delete(), 'immutable');
        $this->assertRejected(fn () => DB::table('currencies')->where('id', $this->usdtIdOf($debitAcc))->delete());
        DB::table('ledger_accounts')->where('id', $debitAcc)->update(['active' => false]);
        $this->assertFalse((bool) DB::table('ledger_accounts')->where('id', $debitAcc)->value('active'));
    }

    private function usdtIdOf(int $accountId): int
    {
        return (int) DB::table('ledger_accounts')->where('id', $accountId)->value('currency_id');
    }

    public function test_account_type_class_frozen_once_used(): void
    {
        $usdt = $this->usdt();
        $this->approveTypes(['CUSTODY']);
        $this->chart->createOrGetAccount('platform', null, $usdt->id, 'CUSTODY');

        $this->assertRejected(fn () => DB::table('ledger_account_types')->where('code', 'CUSTODY')->update(['account_class' => 'EXPENSE', 'normal_side' => 'D']), 'immutable');
    }

    // ── model guards ─────────────────────────────────────────────────────────

    public function test_v2_models_reject_writes_outside_the_scope(): void
    {
        $period = $this->openPeriod();
        $attrs = [
            'reference_type' => 'deposit_request', 'reference_id' => 1, 'description' => 'm', 'status' => 'pending',
            'actor_type' => 'system', 'engine' => 'v2', 'entry_kind' => 'standard',
            'accounting_period_id' => $period->id,
        ];

        try {
            JournalEntry::query()->create($attrs);
            $this->fail('v2 journal outside scope must be rejected');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }

        $entry = LedgerWriteScope::run(fn () => JournalEntry::query()->create($attrs + [
            'idempotency_key' => 'm:' . bin2hex(random_bytes(5)), 'content_hash' => str_repeat('d', 64),
            'posting_reference' => 'LJ-' . strtoupper(bin2hex(random_bytes(8))), 'booked_at' => now(),
            'value_date' => now()->toDateString(),
        ]));
        $this->assertTrue($entry->isV2());

        $entry->description = 'changed';
        try {
            LedgerWriteScope::run(fn () => $entry->save());
            $this->fail('v2 immutable column change must be rejected');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(\LogicException::class);
        $entry->delete();
    }

    public function test_v2_posting_attributes_need_the_scope(): void
    {
        $this->expectException(\LogicException::class);
        LedgerPosting::query()->create([
            'journal_entry_id' => 1, 'ledger_account_id' => 1, 'debit' => '1', 'credit' => '0', 'currency_id' => 1, 'line_no' => 1,
        ]);
    }

    public function test_new_columns_are_hidden_from_serialised_legacy_shape(): void
    {
        $period = $this->openPeriod();
        [$journalId] = $this->pendingV2Journal($period);
        $json = JournalEntry::query()->with('postings')->find($journalId)->toArray();

        foreach (['engine', 'idempotency_key', 'posting_reference', 'dim_user_id'] as $hidden) {
            $this->assertArrayNotHasKey($hidden, $json);
            $this->assertArrayNotHasKey($hidden, $json['postings'][0]);
        }
        $this->assertSame(['id', 'uuid', 'reference_type', 'reference_id', 'description', 'status', 'reversal_of', 'actor_type', 'actor_id', 'created_at', 'updated_at', 'postings'],
            array_keys($json));
    }

    // ── foreign keys and legacy compatibility ────────────────────────────────

    public function test_new_foreign_keys_use_restrict(): void
    {
        $rows = DB::select("
            SELECT conrelid::regclass::text AS tbl, conname, confdeltype
              FROM pg_constraint
             WHERE contype = 'f'
               AND conrelid::regclass::text IN ('ledger_account_mappings','ledger_audit_events')
             UNION ALL
            SELECT conrelid::regclass::text, conname, confdeltype FROM pg_constraint
             WHERE contype = 'f' AND conname IN (
                'journal_entries_accounting_period_id_foreign','journal_entries_adjustment_of_id_foreign',
                'journal_entries_reversed_by_id_foreign','journal_entries_rate_snapshot_id_foreign',
                'ledger_accounts_account_type_code_foreign','ledger_accounts_parent_id_foreign')");

        $this->assertGreaterThanOrEqual(9, count($rows));
        foreach ($rows as $row) {
            $this->assertSame('r', $row->confdeltype, "{$row->conname} on {$row->tbl} must be RESTRICT");
        }
    }

    public function test_legacy_ledger_service_still_posts_and_reverses(): void
    {
        [$usdt] = $this->makeStablecoins();
        $user = $this->makeUser();
        $ledger = app(LedgerService::class);

        $entry = $ledger->post('order', 1, 'legacy', 'system', null, [
            ['account' => $ledger->platformTreasuryAccount($usdt->id), 'debit' => '5.00000000'],
            ['account' => $ledger->customerAssetAccount($user->id, $usdt->id), 'credit' => '5.00000000'],
            ['account' => $ledger->feeRevenueAccount($usdt->id), 'debit' => '0', 'credit' => '0'],
        ]);

        $this->assertSame('legacy', DB::table('journal_entries')->where('id', $entry->id)->value('engine'));

        $reversal = $ledger->reverse($entry, 'test reversal', 'system', null);
        $this->assertSame('reversed', $entry->fresh()->status);
        $this->assertSame($entry->id, $reversal->fresh()->reversal_of);
    }

    public function test_wide_scale_amounts_are_stored_exactly(): void
    {
        $period = $this->openPeriod();
        [$journalId, $acc, , $usdt] = $this->pendingV2Journal($period, false);
        DB::table('ledger_postings')->insert([
            'journal_entry_id' => $journalId, 'ledger_account_id' => $acc, 'debit' => '0.123456789012345678', 'credit' => '0', 'currency_id' => $usdt->id,
        ]);

        $stored = DB::table('ledger_postings')->where('journal_entry_id', $journalId)->value('debit');
        $this->assertSame('0.123456789012345678', rtrim((string) $stored, '') );
    }
}
