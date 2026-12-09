<?php

declare(strict_types=1);

namespace Tests\Feature\GuestReview;

use App\Domain\GuestReview\GuestReviewSlaService;
use App\Domain\GuestReview\Models\GuestReviewCase;
use App\Models\ReconciliationCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('guest-manual-review-ops')]
class GuestReviewSlaAndAuditTest extends TestCase
{
    use GuestReviewOpsFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOps();
    }

    /** Moves a case's clock: it was opened $minutes ago, with the configured windows. */
    private function age(GuestReviewCase $case, int $minutes, int $initial = 60, int $resolution = 1440): void
    {
        $opened = now()->subMinutes($minutes);
        DB::table('guest_review_cases')->where('id', $case->id)->update([
            'opened_at' => $opened, 'initial_review_due_at' => $opened->copy()->addMinutes($initial), 'resolution_due_at' => $opened->copy()->addMinutes($resolution),
        ]);
    }

    private function sla(GuestReviewCase $case): array
    {
        return app(GuestReviewSlaService::class)->status(GuestReviewCase::find($case->id));
    }

    // ── SLA ──────────────────────────────────────────────────────────────────

    public function test_due_dates_come_from_config_defaults_60_and_1440(): void
    {
        $this->assertSame(60, config('fintech.guest.manual_review.sla.initial_review_minutes'));
        $this->assertSame(1440, config('fintech.guest.manual_review.sla.resolution_minutes'));
        [, $case] = $this->newCase();
        $c = GuestReviewCase::find($case->id);
        $this->assertSame(60, (int) $c->opened_at->diffInMinutes($c->initial_review_due_at, true));
        $this->assertSame(1440, (int) $c->opened_at->diffInMinutes($c->resolution_due_at, true));

        config(['fintech.guest.manual_review.sla.initial_review_minutes' => 30, 'fintech.guest.manual_review.sla.resolution_minutes' => 120]);
        [, $other] = $this->newCase();
        $o = GuestReviewCase::find($other->id);
        $this->assertSame(30, (int) $o->opened_at->diffInMinutes($o->initial_review_due_at, true));
        $this->assertSame(120, (int) $o->opened_at->diffInMinutes($o->resolution_due_at, true));
    }

    public function test_at_risk_and_breached_classification_and_dashboard(): void
    {
        [, $fresh] = $this->newCase();
        [, $risk] = $this->newCase();
        [, $late] = $this->newCase();
        [, $reviewedLate] = $this->newCase();
        $this->age($risk, 50);                    // 83 percent of 60 minutes
        $this->age($late, 61);
        $this->age($reviewedLate, 61);
        $this->act($this->staff('operations_reviewer'), 'review', $reviewedLate->uuid)->assertOk();

        $this->assertSame(['initial_review' => 'ok', 'resolution' => 'ok'], $this->sla($fresh));
        $this->assertSame(['initial_review' => 'at_risk', 'resolution' => 'ok'], $this->sla($risk));
        $this->assertSame(['initial_review' => 'breached', 'resolution' => 'ok'], $this->sla($late));
        $this->assertSame(['initial_review' => 'not_applicable', 'resolution' => 'ok'], $this->sla($reviewedLate), 'a started review satisfies the initial window');

        $this->age($late, 1441);
        $this->assertSame('breached', $this->sla($late)['resolution']);

        $dash = $this->actingAs($this->staff('auditor'), 'sanctum')->getJson(self::BASE.'/dashboard')->assertOk()->json();
        $this->assertSame(4, $dash['open_cases']);
        $this->assertSame(1, $dash['sla']['initial_review']['at_risk']);
        $this->assertSame(1, $dash['sla']['initial_review']['breached']);
        $this->assertSame(1, $dash['sla']['resolution']['breached']);
        $this->assertGreaterThanOrEqual(1441, $dash['ages_minutes']['oldest']);
        $this->assertSame(3, $dash['by_state']['pending_review']);
        $this->assertTrue($dash['targets_minutes']['proposed_by_owner']);
    }

    public function test_sla_command_is_read_only_and_lists_flagged_cases(): void
    {
        [$order, $risk] = $this->newCase();
        [$order2, $late] = $this->newCase();
        $this->age($risk, 50);
        $this->age($late, 70);
        $before = [DB::table('guest_review_cases')->get()->toJson(), DB::table('guest_review_sla_markers')->count(), DB::table('outbox_events')->count(), DB::table('guest_review_audit_entries')->count()];

        $this->assertSame(0, Artisan::call('fintech:guest-manual-review-sla'));
        $out = Artisan::output();
        $this->assertStringContainsString($order->uuid, $out);
        $this->assertStringContainsString('at_risk', $out);
        $this->assertStringContainsString($order2->uuid, $out);
        $this->assertStringContainsString('breached', $out);
        $this->assertStringNotContainsString(self::PII_EMAIL, $out);

        $after = [DB::table('guest_review_cases')->get()->toJson(), DB::table('guest_review_sla_markers')->count(), DB::table('outbox_events')->count(), DB::table('guest_review_audit_entries')->count()];
        $this->assertSame($before, $after);

        Artisan::call('fintech:guest-manual-review-report');
        $this->assertStringContainsString('Operator case SLA', Artisan::output(), 'the report includes the SLA section');
    }

    public function test_breach_event_is_emitted_once_per_case_and_sla_type_and_nothing_acts_automatically(): void
    {
        [$order, $case] = $this->newCase();
        $this->age($case, 70);
        $reconBefore = ReconciliationCase::count();
        $orderBefore = DB::table('orders')->where('id', $order->id)->first();
        $transitions = DB::table('guest_review_transitions')->count();

        Artisan::call('fintech:guest-manual-review-sla', ['--emit-breaches' => true]);
        Artisan::call('fintech:guest-manual-review-sla', ['--emit-breaches' => true]);

        $events = DB::table('outbox_events')->where('event_type', 'guest_review.sla_breached')->get();
        $this->assertCount(1, $events, 'initial_review breach only, emitted once');
        $payload = json_decode($events[0]->payload, true);
        $this->assertSame('initial_review', $payload['data']['sla_type']);
        $this->assertSame($order->uuid, $payload['data']['order_reference']);
        $this->assertSame($case->uuid, $events[0]->aggregate_id);
        $this->assertStringNotContainsString(self::PII_EMAIL, $events[0]->payload);
        $this->assertSame(1, DB::table('guest_review_sla_markers')->where('case_id', $case->id)->count());
        $this->assertSame(1, DB::table('guest_review_audit_entries')->where('case_id', $case->id)->where('action', 'sla.breached')->count());

        // The resolution window breaches later and is a separate, single event.
        $this->age($case, 1441);
        Artisan::call('fintech:guest-manual-review-sla', ['--emit-breaches' => true]);
        Artisan::call('fintech:guest-manual-review-sla', ['--emit-breaches' => true]);
        $this->assertSame(2, DB::table('outbox_events')->where('event_type', 'guest_review.sla_breached')->count());
        $this->assertSame(2, DB::table('guest_review_sla_markers')->where('case_id', $case->id)->count());

        // No automatic action: state, order and counts are untouched.
        $this->assertSame('pending_review', $this->caseRow($case)->state);
        $this->assertEquals($orderBefore, DB::table('orders')->where('id', $order->id)->first());
        $this->assertSame($reconBefore, ReconciliationCase::count());
        $this->assertSame($transitions, DB::table('guest_review_transitions')->count());
    }

    public function test_no_breach_events_while_the_flag_is_off_and_terminal_cases_are_not_flagged(): void
    {
        [, $case] = $this->newCase();
        $this->age($case, 70);
        config(['fintech.guest.manual_review.enabled' => false]);
        Artisan::call('fintech:guest-manual-review-sla', ['--emit-breaches' => true]);
        $this->assertSame(0, DB::table('outbox_events')->where('event_type', 'guest_review.sla_breached')->count());
        $this->assertStringContainsString('disabled', Artisan::output());

        config(['fintech.guest.manual_review.enabled' => true]);
        $ops = $this->staff('operations_reviewer');
        $this->act($ops, 'review', $case->uuid)->assertOk();
        $this->act($ops, 'cancel', $case->uuid)->assertOk();
        $this->assertSame([], app(GuestReviewSlaService::class)->flagged());
    }

    // ── audit ────────────────────────────────────────────────────────────────

    private function activity(): GuestReviewCase
    {
        [, $case] = $this->newCase();
        $ops = $this->staff('operations_reviewer');
        $this->act($ops, 'review', $case->uuid, ['note' => 'looked at provider status'])->assertOk();
        $this->act($ops, 'recommend-refund', $case->uuid, self::REFUND)->assertOk();
        $this->act($this->staff('finance_approver'), 'approve-refund', $case->uuid, ['reason_code' => 'APPROVED_OK'])->assertOk();

        return $case;
    }

    public function test_audit_and_transition_rows_are_append_only(): void
    {
        $case = $this->activity();

        foreach (['guest_review_audit_entries' => 'immutable', 'guest_review_transitions' => 'append-only'] as $table => $word) {
            foreach (["UPDATE {$table} SET actor_id = 1", "DELETE FROM {$table}", "TRUNCATE {$table} CASCADE"] as $sql) {
                try {
                    DB::transaction(fn () => DB::unprepared($sql));
                    $this->fail("{$sql} should have been rejected");
                } catch (QueryException $e) {
                    $this->assertStringContainsString($word, $e->getMessage(), $sql);
                }
            }
        }
        $this->assertGreaterThan(0, DB::table('guest_review_audit_entries')->where('case_id', $case->id)->count());
    }

    public function test_hash_chain_verifies_after_real_activity_and_tampering_is_detected(): void
    {
        $this->activity();
        $this->assertSame(0, Artisan::call('fintech:guest-review-audit-verify'));
        $this->assertStringContainsString('verified', Artisan::output());

        // A privileged edit (triggers disabled inside this rolled-back test transaction) breaks the chain.
        DB::unprepared('ALTER TABLE guest_review_audit_entries DISABLE TRIGGER trg_grae_no_update');
        $victim = DB::table('guest_review_audit_entries')->orderBy('id')->skip(1)->first();
        DB::table('guest_review_audit_entries')->where('id', $victim->id)->update(['reason_code' => 'TAMPERED']);

        $this->assertSame(1, Artisan::call('fintech:guest-review-audit-verify'));
        $this->assertStringContainsString('entry_hash does not match', Artisan::output());
    }

    public function test_a_removed_entry_is_detected_as_a_sequence_gap(): void
    {
        $this->activity();
        DB::unprepared('ALTER TABLE guest_review_audit_entries DISABLE TRIGGER trg_grae_no_delete');
        $victim = DB::table('guest_review_audit_entries')->orderBy('id')->skip(1)->first();
        DB::table('guest_review_audit_entries')->where('id', $victim->id)->delete();

        $this->assertSame(1, Artisan::call('fintech:guest-review-audit-verify'));
        $this->assertStringContainsString('sequence gap', Artisan::output());
    }

    public function test_audit_trail_covers_the_actions_and_holds_no_personal_data(): void
    {
        $case = $this->activity();
        $actions = DB::table('guest_review_audit_entries')->where('case_id', $case->id)->orderBy('id')->pluck('action')->all();
        $this->assertSame(['case.created', 'case.review', 'case.recommend_refund', 'case.approve_refund'], $actions);

        $rows = DB::table('guest_review_audit_entries')->where('case_id', $case->id)->get();
        foreach ($rows as $r) {
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', trim($r->entry_hash));
            if ($r->action !== 'case.created') {
                $this->assertNotNull($r->actor_id);
                $this->assertNotNull($r->actor_role);
            }
        }
        $text = json_encode($rows);
        foreach ([self::PII_EMAIL, self::PII_DESTINATION, self::PII_REFUND, self::REFUND['destination'], 'looked at provider status'] as $pii) {
            $this->assertStringNotContainsString($pii, (string) $text);
        }
    }
}
