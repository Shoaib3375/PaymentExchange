<?php

declare(strict_types=1);

namespace Tests\Feature\Investigation;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** FE-M11.1: behaviour of every read-only endpoint of the allow-list. */
class InvestigationEndpointsTest extends TestCase
{
    use InvestigationFixtures;
    use RefreshDatabase;

    /** @var array<string, mixed> */
    private array $d;

    /** @var array<string,string> */
    private array $h;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInvestigation();
        $this->d = $this->seedInvestigationData();
        $this->h = $this->bearer($this->investigationToken());
        // Spatie events are enabled: creating the service identity records role-assignment
        // history rows. These tests assert exact counts over the fixture rows only, so drop
        // the service identity's rows and keep the fixture's own row.
        DB::table('permission_changes')->where('user_id', '!=', $this->d['user']->id)->delete();
    }

    /** Amounts keep the database scale, so compare numerically as decimal strings. */
    private function assertDecimal(string $expected, mixed $actual): void
    {
        $this->assertIsString($actual);
        $this->assertSame(0, bccomp($expected, $actual, 18), "{$actual} != {$expected}");
    }

    private function list(string $path, string $query = ''): \Illuminate\Testing\TestResponse
    {
        return $this->getJson($this->base() . $path . ($query === '' ? '' : '?' . $query), $this->h);
    }

    public function test_every_list_returns_exactly_the_non_guest_rows(): void
    {
        $expected = [
            'ledger/journals' => 1, 'wallet-movements' => 1, 'wallet-holds' => 1, 'workflows' => 1,
            'webhook-evidence' => 1, 'provider-records' => 1, 'reconciliation/runs' => 1, 'reconciliation/cases' => 1,
            'audit-events' => 1, 'approval-events' => 1, 'permission-changes' => 1, 'outbox-events' => 1,
        ];

        foreach ($expected as $path => $count) {
            $this->list($path)->assertOk()->assertJsonCount($count, 'data');
        }
    }

    public function test_every_detail_endpoint_returns_the_record_and_404_for_unknown_ids(): void
    {
        foreach ($this->listPaths() as $path) {
            $id = $this->list($path)->json('data.0.id');
            $this->getJson($this->base() . "{$path}/{$id}", $this->h)->assertOk()->assertJsonPath('data.id', $id);
        }

        $this->getJson($this->base() . 'ledger/journals/' . Str::uuid(), $this->h)->assertNotFound();
        $this->getJson($this->base() . 'ledger/journals/not-a-uuid', $this->h)->assertNotFound();
        $this->getJson($this->base() . 'wallet-movements/wtx_AAAAAAAAAAAAAAAAAAAAAA', $this->h)->assertNotFound();
        $this->getJson($this->base() . 'wallet-movements/1', $this->h)->assertNotFound();
        $this->getJson($this->base() . 'outbox-events/unknown', $this->h)->assertNotFound();
    }

    public function test_guest_records_are_not_retrievable_by_id(): void
    {
        $guestWebhook = DB::table('webhook_events')->where('order_id', $this->d['guestOrder']->id)->value('uuid');
        $guestRecord  = DB::table('provider_responses')->where('order_id', $this->d['guestOrder']->id)->value('uuid');
        $guestCase    = DB::table('reconciliation_cases')->where('order_id', $this->d['guestOrder']->id)->value('uuid');
        $guestJournal = DB::table('journal_entries')->where('reference_id', $this->d['guestOrder']->id)->value('uuid');
        $guestWf      = DB::table('financial_workflows')->where('reference_id', (string) $this->d['guestOrder']->id)->value('id');
        $guestEvent   = DB::table('outbox_events')->where('aggregate_id', (string) $this->d['guestOrder']->uuid)->value('event_id');

        $this->getJson($this->base() . "webhook-evidence/{$guestWebhook}", $this->h)->assertNotFound();
        $this->getJson($this->base() . "provider-records/{$guestRecord}", $this->h)->assertNotFound();
        $this->getJson($this->base() . "reconciliation/cases/{$guestCase}", $this->h)->assertNotFound();
        $this->getJson($this->base() . "ledger/journals/{$guestJournal}", $this->h)->assertNotFound();
        $this->getJson($this->base() . "workflows/{$guestWf}", $this->h)->assertNotFound();
        $this->getJson($this->base() . "outbox-events/{$guestEvent}", $this->h)->assertNotFound();
    }

    public function test_guest_filters_cannot_surface_guest_rows(): void
    {
        $guest = (string) $this->d['guestOrder']->uuid;

        foreach (['webhook-evidence', 'provider-records', 'reconciliation/cases', 'ledger/journals', 'workflows'] as $path) {
            $this->list($path, 'order_id=' . $guest)->assertOk()->assertJsonCount(0, 'data');
        }
    }

    public function test_journal_detail_has_entries_with_decimal_string_amounts(): void
    {
        $r = $this->getJson($this->base() . 'ledger/journals/' . $this->d['journalUuid'], $this->h)->assertOk();

        $this->assertCount(2, $r->json('data.entries'));
        $this->assertDecimal('10.123456789', $r->json('data.entries.0.debit'));
        $this->assertDecimal('10.123456789', $r->json('data.entries.1.credit'));
        $this->assertDecimal('10.123456789', $r->json('data.total_debit'));
        $this->assertDecimal('10.123456789', $r->json('data.total_credit'));
        $this->assertSame((string) $this->d['order']->uuid, $r->json('data.reference.id'));
        $this->assertNull($this->list('ledger/journals')->json('data.0.entries'));
    }

    public function test_workflow_detail_has_steps_and_events_but_no_payloads(): void
    {
        $r = $this->getJson($this->base() . 'workflows/' . $this->d['wfId'], $this->h)->assertOk();

        $this->assertSame('reserve', $r->json('data.steps.0.step_name'));
        $this->assertSame('step.completed', $r->json('data.events.0.event_type'));
        $this->assertSame(64, strlen($r->json('data.steps.0.output_hash')));
        $this->assertSame($this->d['corr'], $r->json('data.correlation_id'));
        $this->assertTrue($r->json('data.has_failure'));
    }

    public function test_correlation_filters(): void
    {
        foreach (['ledger/journals', 'workflows', 'audit-events', 'outbox-events'] as $path) {
            $this->list($path, 'correlation_id=' . $this->d['corr'])->assertOk()->assertJsonCount(1, 'data');
            $this->list($path, 'correlation_id=other-corr')->assertOk()->assertJsonCount(0, 'data');
        }
    }

    public function test_entity_filters_use_opaque_ids(): void
    {
        $wallet = $this->list('wallet-movements')->json('data.0.wallet_id');
        $user   = $this->list('wallet-movements')->json('data.0.user_id');

        $this->list('wallet-movements', 'wallet_id=' . $wallet)->assertOk()->assertJsonCount(1, 'data');
        $this->list('wallet-holds', 'user_id=' . $user)->assertOk()->assertJsonCount(1, 'data');
        $this->list('ledger/journals', 'user_id=' . $user)->assertOk()->assertJsonCount(1, 'data');
        $this->list('permission-changes', 'user_id=' . $user)->assertOk()->assertJsonCount(1, 'data');
        $this->list('audit-events', 'entity_type=wallet&entity_id=' . $wallet)->assertOk()->assertJsonCount(1, 'data');

        $this->list('wallet-movements', 'wallet_id=1')->assertStatus(422);
        $this->list('wallet-movements', 'wallet_id=' . $user)->assertStatus(422);
        $this->list('audit-events', 'entity_id=5')->assertStatus(422);
        $this->list('webhook-evidence', 'order_id=not-a-uuid')->assertStatus(422);
        $this->list('webhook-evidence', 'order_id=' . $this->d['order']->uuid)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_date_range_filter(): void
    {
        $this->list('permission-changes', 'from=' . now()->subDay()->toDateString())->assertOk()->assertJsonCount(1, 'data');
        $this->list('permission-changes', 'from=' . now()->addDay()->toDateString())->assertOk()->assertJsonCount(0, 'data');
        $this->list('permission-changes', 'to=' . now()->subDay()->toDateString())->assertOk()->assertJsonCount(0, 'data');
        $this->list('permission-changes', 'from=2030-01-02&to=2030-01-01')->assertStatus(422);
        $this->list('permission-changes', 'from=garbage')->assertStatus(422);
    }

    public function test_cursor_pagination_walks_every_row_once(): void
    {
        for ($i = 0; $i < 4; $i++) {
            DB::table('permission_changes')->insert([
                'user_id' => $this->d['user']->id, 'changed_by' => $this->d['user']->id, 'action' => 'ROLE_ASSIGNED',
                'permission_or_role' => "role-{$i}", 'created_at' => now(),
            ]);
        }

        $seen = [];
        $cursor = null;
        $pages = 0;

        do {
            $r = $this->list('permission-changes', 'limit=2' . ($cursor ? '&cursor=' . urlencode($cursor) : ''))->assertOk();
            $seen = array_merge($seen, array_column($r->json('data'), 'id'));
            $cursor = $r->json('meta.next_cursor');
            $pages++;
        } while ($cursor !== null && $pages < 10);

        $this->assertCount(5, $seen);
        $this->assertCount(5, array_unique($seen));
        $this->assertSame(3, $pages);
        $this->list('permission-changes', 'limit=2&cursor=garbage')->assertStatus(200);
    }

    public function test_reconciliation_case_exposes_the_read_only_investigation_reference(): void
    {
        $this->assertSame('INV-2026-0001', $this->list('reconciliation/cases')->json('data.0.investigation_ref'));
        $this->assertNull($this->list('ledger/journals')->json('data.0.investigation_ref'));
        $this->assertDecimal('1.25', $this->list('reconciliation/cases')->json('data.0.difference_amount'));
    }

    public function test_provider_record_exposes_host_and_path_only(): void
    {
        $r = $this->list('provider-records')->assertOk();

        $this->assertSame('api.provider.test', $r->json('data.0.endpoint.host'));
        $this->assertSame('/v1/pay', $r->json('data.0.endpoint.path'));
        $this->assertSame(64, strlen($r->json('data.0.request_body_hash')));
    }

    public function test_webhook_evidence_is_metadata_with_payload_hash(): void
    {
        $r = $this->list('webhook-evidence')->assertOk();

        $this->assertSame(hash('sha256', '{"card":"' . self::PII_MARKER . '"}'), $r->json('data.0.payload_hash'));
        $this->assertTrue($r->json('data.0.signature_present'));
        $this->assertTrue($r->json('data.0.has_error'));
    }

    public function test_audit_event_exposes_keys_and_hashes_not_state(): void
    {
        $r = $this->list('audit-events')->assertOk();

        $this->assertSame(['balance', 'email'], $r->json('data.0.before_state_keys'));
        $this->assertSame(64, strlen($r->json('data.0.after_state_hash')));
        $this->assertTrue($r->json('data.0.has_reason'));
    }

    public function test_no_response_contains_planted_pii_or_secrets(): void
    {
        $bodies = [];
        foreach ($this->listPaths() as $path) {
            $list = $this->list($path)->assertOk();
            $bodies[] = $list->getContent();
            $bodies[] = $this->getJson($this->base() . $path . '/' . $list->json('data.0.id'), $this->h)->getContent();
        }

        $all = implode("\n", $bodies);
        $this->assertStringNotContainsString(self::PII_MARKER, $all);
        $this->assertStringNotContainsString('203.0.113.9', $all);
        $this->assertStringNotContainsString('apikey', $all);
        $this->assertStringNotContainsString('@', $all, 'no email address may appear');
    }

    public function test_ids_are_opaque_not_internal_integers(): void
    {
        $user = $this->list('wallet-movements')->json('data.0.user_id');

        $this->assertMatchesRegularExpression('/^usr_[A-Za-z0-9_-]{22}$/', $user);
        $this->assertStringNotContainsString((string) $this->d['user']->id . '"', json_encode($this->list('wallet-movements')->json('data.0')) ?: '');
        $this->assertSame($user, $this->list('wallet-holds')->json('data.0.user_id'), 'same user yields the same opaque id on every endpoint');
    }
}
