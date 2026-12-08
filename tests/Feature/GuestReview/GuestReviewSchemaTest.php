<?php

declare(strict_types=1);

namespace Tests\Feature\GuestReview;

use App\Domain\GuestReview\GuestReviewAuditWriter;
use App\Domain\GuestReview\Models\GuestReviewCase;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('guest-manual-review-schema')]
class GuestReviewSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function caseRow(array $o = []): array
    {
        return $o + [
            'order_uuid' => (string) Str::uuid(),
            'state' => 'pending_review',
            'reason_code' => 'NO_DEPOSIT_ADDRESS',
            'initial_review_due_at' => now()->addMinutes(60),
            'resolution_due_at' => now()->addMinutes(1440),
        ];
    }

    private function refundFields(array $o = []): array
    {
        return $o + [
            'refund_asset' => 'USDT', 'refund_network' => 'TRON', 'refund_amount' => '10.500000000000000000',
            'refund_destination_hash' => str_repeat('a', 64), 'refund_destination_last4' => 'wxyz',
            'refund_reason_code' => 'LATE_DEPOSIT', 'refund_recommended_by_id' => 11,
        ];
    }

    private function assertDbRejects(callable $fn, string $needle): void
    {
        try {
            DB::transaction($fn);
            $this->fail('expected the database to reject the write');
        } catch (QueryException $e) {
            $this->assertStringContainsString($needle, $e->getMessage());
        }
    }

    public function test_tables_and_resolved_marker_exist_and_orders_has_no_pii_columns_added(): void
    {
        foreach (['guest_review_cases', 'guest_review_transitions', 'guest_review_sla_markers', 'guest_review_audit_entries'] as $t) {
            $this->assertTrue(Schema::hasTable($t), $t);
        }
        $this->assertTrue(Schema::hasColumn('orders', 'manual_review_resolved_at'));
        $this->assertFalse(Schema::hasColumn('guest_review_cases', 'guest_email'));
        $this->assertFalse(Schema::hasColumn('guest_review_cases', 'refund_destination'));
    }

    public function test_state_check_rejects_unknown_state_and_accepts_all_known_states(): void
    {
        $this->assertDbRejects(fn () => DB::table('guest_review_cases')->insert($this->caseRow(['state' => 'bogus'])), 'chk_guest_review_cases_state');

        foreach (['pending_review', 'in_review', 'resolved_release', 'cancel_requested', 'escalated_compliance', 'cancelled'] as $s) {
            DB::table('guest_review_cases')->insert($this->caseRow(['state' => $s]));
        }
        $this->assertSame(6, GuestReviewCase::count());
    }

    public function test_one_case_per_order(): void
    {
        $row = $this->caseRow();
        DB::table('guest_review_cases')->insert($row);
        $this->assertDbRejects(fn () => DB::table('guest_review_cases')->insert($row), 'uq_guest_review_cases_order');
    }

    public function test_separation_of_duties_checks(): void
    {
        $base = $this->refundFields(['state' => 'refund_approved', 'refund_approver_id' => 22, 'refund_decided_at' => now()]);

        DB::table('guest_review_cases')->insert($this->caseRow($base));

        // recommender == approver
        $same = $this->caseRow(array_merge($base, ['refund_approver_id' => 11]));
        $this->assertDbRejects(fn () => DB::table('guest_review_cases')->insert($same), 'chk_grc_sod_recommender_approver');

        // approver == recorder
        $rec = $this->caseRow(array_merge($base, [
            'state' => 'refund_recorded', 'refund_recorded_by_id' => 22, 'refund_external_tx_ref' => 'EXT-1',
            'refund_executed_amount' => '10.5', 'refund_recorded_at' => now(),
        ]));
        $this->assertDbRejects(fn () => DB::table('guest_review_cases')->insert($rec), 'chk_grc_sod_approver_recorder');

        // compliance decider == refund approver
        $comp = $this->caseRow(array_merge($base, [
            'compliance_decider_id' => 22, 'compliance_decision' => 'clear', 'compliance_decided_at' => now(),
        ]));
        $this->assertDbRejects(fn () => DB::table('guest_review_cases')->insert($comp), 'chk_grc_sod_compliance_approver');

        // distinct people are accepted
        DB::table('guest_review_cases')->insert($this->caseRow(array_merge($base, [
            'state' => 'refund_recorded', 'refund_recorded_by_id' => 33, 'refund_external_tx_ref' => 'EXT-2',
            'refund_executed_amount' => '10.5', 'refund_recorded_at' => now(),
            'compliance_decider_id' => 44, 'compliance_decision' => 'clear', 'compliance_decided_at' => now(),
        ])));
        $this->assertSame(2, GuestReviewCase::count());
    }

    public function test_refund_states_require_their_fields(): void
    {
        $this->assertDbRejects(fn () => DB::table('guest_review_cases')->insert($this->caseRow(['state' => 'refund_recommended'])), 'chk_grc_refund_recommended_fields');
        $this->assertDbRejects(fn () => DB::table('guest_review_cases')->insert($this->caseRow($this->refundFields(['state' => 'refund_recorded', 'refund_approver_id' => 22, 'refund_decided_at' => now()]))), 'chk_grc_refund_recorded_fields');
        $this->assertDbRejects(fn () => DB::table('guest_review_cases')->insert($this->caseRow(['state' => 'cleared'])), 'chk_grc_compliance_decided_fields');
    }

    public function test_transitions_and_sla_markers(): void
    {
        $case = GuestReviewCase::create($this->caseRow());
        $tid = DB::table('guest_review_transitions')->insertGetId([
            'case_id' => $case->id, 'order_uuid' => $case->order_uuid, 'from_state' => null,
            'to_state' => 'pending_review', 'actor_id' => 5, 'actor_role' => 'operations_reviewer',
        ]);
        $this->assertGreaterThan(0, $tid);
        $this->assertDbRejects(fn () => DB::table('guest_review_transitions')->insert([
            'case_id' => $case->id, 'order_uuid' => $case->order_uuid, 'to_state' => 'nope',
        ]), 'chk_grt_to_state');
        $this->assertDbRejects(fn () => DB::table('guest_review_transitions')->where('id', $tid)->update(['actor_id' => 6]), 'append-only');
        $this->assertDbRejects(fn () => DB::table('guest_review_transitions')->where('id', $tid)->delete(), 'append-only');

        DB::table('guest_review_sla_markers')->insert(['case_id' => $case->id, 'sla_type' => 'initial_review']);
        $this->assertDbRejects(fn () => DB::table('guest_review_sla_markers')->insert(['case_id' => $case->id, 'sla_type' => 'initial_review']), 'uq_grsm_case_type');
        $this->assertDbRejects(fn () => DB::table('guest_review_sla_markers')->insert(['case_id' => $case->id, 'sla_type' => 'other']), 'chk_grsm_sla_type');
        DB::table('guest_review_sla_markers')->insert(['case_id' => $case->id, 'sla_type' => 'resolution']);
    }

    public function test_audit_table_is_append_only_and_hash_chained(): void
    {
        $w = new GuestReviewAuditWriter;
        $id1 = $w->write('case.opened', 'order-1', null, 'system', 1, null, 'pending_review', 'NO_DEPOSIT_ADDRESS', ['k' => 'v']);
        $id2 = $w->write('case.review_started', 'order-1', 7, 'operations_reviewer', 1, 'pending_review', 'in_review');

        $a = DB::table('guest_review_audit_entries')->where('id', $id1)->first();
        $b = DB::table('guest_review_audit_entries')->where('id', $id2)->first();
        $this->assertSame(str_repeat('0', 64), $a->prev_hash);
        $this->assertSame($a->entry_hash, $b->prev_hash);
        $this->assertSame($a->sequence + 1, $b->sequence);

        $recomputed = GuestReviewAuditWriter::computeHash([
            'action' => 'case.review_started', 'actor_id' => 7, 'actor_role' => 'operations_reviewer', 'case_id' => 1,
            'created_at' => Carbon::parse($b->created_at)->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'from_state' => 'pending_review', 'metadata' => null, 'order_uuid' => 'order-1', 'prev_hash' => $a->entry_hash,
            'reason_code' => null, 'sequence' => $b->sequence, 'stream_id' => $b->stream_id, 'to_state' => 'in_review',
        ]);
        $this->assertSame($b->entry_hash, $recomputed);

        $this->assertDbRejects(fn () => DB::table('guest_review_audit_entries')->where('id', $id1)->update(['action' => 'x']), 'immutable');
        $this->assertDbRejects(fn () => DB::table('guest_review_audit_entries')->where('id', $id1)->delete(), 'immutable');
        $this->assertDbRejects(fn () => DB::statement('TRUNCATE guest_review_audit_entries'), 'immutable');
    }
}
