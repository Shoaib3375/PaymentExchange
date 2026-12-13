<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use App\Domain\PrivateSend\Models\PrivateSendProviderEvent;
use App\Domain\PrivateSend\Models\PrivateSendReconciliationRecord;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use App\Domain\PrivateSend\PrivateSendStatusSynchronizer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\BuildsPrivateSendRows;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

/** Status synchronizer. Mock transfers answer by the last character of the provider id (see MockPrivateSendAdapter). */
#[Group('private-send')]
class SyncTest extends TestCase
{
    use BuildsPrivateSendRows;
    use PreventsRealHttp;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
        Sleep::fake();
    }

    private function transfer(string $suffix, string $state = 'awaiting_deposit', string $mode = 'mock', array $o = []): PrivateSendTransfer
    {
        $this->n++;
        $quote = $this->makeQuoteRow(['provider_mode' => $mode]);

        return $this->makeTransferRow($quote, array_merge([
            'state' => $state,
            'provider_mode' => $mode,
            'provider_transfer_id' => 'mkx'.str_pad((string) $this->n, 9, '0', STR_PAD_LEFT).$suffix,
            'payin_address_enc' => 'MOCKPAYINADDRESS'.$this->n,
            'payin_address_hash' => hash('sha256', 'payin'.$this->n.microtime()),
            'next_sync_at' => now()->subSecond(),
            'deposit_deadline_at' => now()->addHours(2),
        ], $o))->refresh();
    }

    private function sync(PrivateSendTransfer $t): PrivateSendTransfer
    {
        app(PrivateSendStatusSynchronizer::class)->sync($t);

        return $t->refresh();
    }

    private function records(PrivateSendTransfer $t, string $kind): int
    {
        return PrivateSendReconciliationRecord::query()->where('transfer_id', $t->id)->where('kind', $kind)->count();
    }

    public function test_a_status_moves_the_transfer_forward_with_one_history_row(): void
    {
        $t = $this->sync($this->transfer('c'));

        $this->assertSame('processing', $t->state);
        $this->assertSame('exchanging', $t->provider_status_raw);
        $this->assertNotNull($t->next_sync_at);
        $this->assertNotNull($t->last_synced_at);
        $this->assertNull($t->sync_locked_until);
        $this->assertSame(['processing'], $t->events()->pluck('to_state')->all());
        $this->assertSame('poll', $t->events()->first()->source);
    }

    public function test_an_identical_status_adds_no_event(): void
    {
        $t = $this->sync($this->transfer('c'));
        $count = $t->events()->count();

        $t = $this->sync($t);

        $this->assertSame($count, $t->events()->count());
        $this->assertSame('processing', $t->state);
    }

    public function test_a_poll_may_skip_intermediate_states(): void
    {
        $t = $this->sync($this->transfer('f'));

        $this->assertSame('completed', $t->state);
        $this->assertNotNull($t->completed_at);
        $this->assertNotNull($t->payout_txid_enc);
        $this->assertNull($t->next_sync_at, 'a terminal transfer is not polled again');
        $this->assertSame(0, $this->records($t, 'payout_evidence_missing'));
    }

    public function test_an_unmapped_status_holds_the_transfer_and_alerts_and_never_completes(): void
    {
        $t = $this->sync($this->transfer('2'));

        $this->assertSame('awaiting_deposit', $t->state);
        $this->assertTrue($t->needs_review);
        $this->assertSame('weird_status', $t->provider_status_raw);
        $this->assertSame(1, $this->records($t, 'status_unmapped'));
        $this->assertSame('high', PrivateSendReconciliationRecord::query()->where('transfer_id', $t->id)->value('severity'));
        $this->assertNotNull($t->next_sync_at);

        $t = $this->sync($t);
        $this->assertSame(1, $this->records($t, 'status_unmapped'), 'a repeated detection does not open a second case');
        $this->assertNotSame('completed', $t->state);
    }

    public function test_a_backward_answer_is_rejected_and_recorded_as_a_regression(): void
    {
        $t = $this->sync($this->transfer('c', 'payout_pending'));

        $this->assertSame('payout_pending', $t->state);
        $this->assertSame(1, $this->records($t, 'provider_regression'));
        $this->assertSame('critical', PrivateSendReconciliationRecord::query()->where('transfer_id', $t->id)->value('severity'));
        $this->assertSame(0, $t->events()->count());
    }

    public function test_provider_waiting_after_local_expiry_is_not_a_regression(): void
    {
        $t = $this->sync($this->transfer('a', 'expired'));

        $this->assertSame('expired', $t->state);
        $this->assertSame(0, $this->records($t, 'provider_regression'));
        $this->assertNotNull($t->next_sync_at);
    }

    public function test_a_late_deposit_after_expiry_moves_the_transfer_on(): void
    {
        $t = $this->sync($this->transfer('b', 'expired'));

        $this->assertSame('deposit_detected', $t->state);
    }

    public function test_not_found_is_an_error_record_not_a_state_change(): void
    {
        $t = $this->sync($this->transfer('3'));

        $this->assertSame('awaiting_deposit', $t->state);
        $this->assertSame(1, $this->records($t, 'status_not_found'));
        $this->assertSame(1, $t->sync_error_count);
        $this->assertSame('not_found', $t->last_sync_error_kind);
    }

    public function test_provider_review_and_back_each_record_history(): void
    {
        $t = $this->transfer('d', 'processing');
        $t = $this->sync($t);
        $this->assertSame('provider_review', $t->state);

        $t->forceFill(['provider_transfer_id' => substr((string) $t->provider_transfer_id, 0, -1).'c'])->save();
        $t = $this->sync($t);
        $this->assertSame('processing', $t->state);
        $this->assertSame(['provider_review', 'processing'], $t->events()->pluck('to_state')->all());
    }

    public function test_terminal_transfers_are_not_polled(): void
    {
        $t = $this->transfer('c', 'completed');
        $t->forceFill(['completed_at' => now()])->save();

        $t = $this->sync($t);

        $this->assertSame('completed', $t->state);
        $this->assertNull($t->next_sync_at);
    }

    // ---- live adapter, faked HTTP ----

    private function liveTransfer(array $o = []): PrivateSendTransfer
    {
        return $this->transfer('z', 'awaiting_deposit', 'live', array_merge(['provider_transfer_id' => 'pt-live-0001'], $o));
    }

    public function test_a_server_side_finished_read_completes_with_payout_evidence(): void
    {
        $this->fakeHttp(['*' => Http::response(['status' => 'finished', 'amountTo' => '100', 'payoutHash' => '0xpayouthash'], 200)]);

        $t = $this->sync($this->liveTransfer());

        $this->assertSame('completed', $t->state);
        $this->assertSame('0xpayouthash', $t->payout_txid_enc);
        $this->assertSame(0, $this->records($t, 'payout_evidence_missing'));
        $this->assertSame(0, $this->records($t, 'amount_mismatch'));
        Http::assertSent(fn ($r) => $r->method() === 'GET' && $r->hasHeader('x-changenow-api-key', 'test-key-not-real') && ! str_contains($r->url(), 'test-key-not-real'));
    }

    public function test_finished_without_payout_hash_completes_and_flags_the_gap(): void
    {
        $this->fakeHttp(['*' => Http::response(['status' => 'finished'], 200)]);

        $t = $this->sync($this->liveTransfer());

        $this->assertSame('completed', $t->state);
        $this->assertSame(1, $this->records($t, 'payout_evidence_missing'));
    }

    public function test_a_different_payout_amount_is_flagged(): void
    {
        $this->fakeHttp(['*' => Http::response(['status' => 'finished', 'amountTo' => '99', 'payoutHash' => '0xh'], 200)]);

        $t = $this->sync($this->liveTransfer());

        $this->assertSame('completed', $t->state);
        $this->assertSame(1, $this->records($t, 'amount_mismatch'));
        $this->assertTrue($t->needs_review);
    }

    public function test_a_rate_limit_backs_off_by_retry_after_without_changing_state(): void
    {
        $this->fakeHttp(['*' => Http::response('', 429, ['Retry-After' => '120'])]);

        $t = $this->sync($this->liveTransfer());

        $this->assertSame('awaiting_deposit', $t->state);
        $this->assertSame(1, $t->sync_error_count);
        $this->assertSame('rate_limited', $t->last_sync_error_kind);
        $seconds = (int) now()->diffInSeconds($t->next_sync_at, false);
        $this->assertGreaterThanOrEqual(115, $seconds);
        $this->assertLessThanOrEqual(125, $seconds);
    }

    public function test_an_auth_failure_backs_off_fifteen_minutes_and_opens_a_critical_case(): void
    {
        $this->fakeHttp(['*' => Http::response('Unauthorized', 401, ['Content-Type' => 'text/plain'])]);

        $t = $this->sync($this->liveTransfer());

        $this->assertSame('awaiting_deposit', $t->state);
        $this->assertSame(1, $this->records($t, 'provider_auth_failure'));
        $this->assertGreaterThanOrEqual(14 * 60, (int) now()->diffInSeconds($t->next_sync_at, false));
    }

    public function test_a_server_error_uses_exponential_backoff_and_keeps_the_state(): void
    {
        $this->fakeHttp(['*' => Http::response('boom', 500)]);

        $t = $this->sync($this->liveTransfer());

        $this->assertSame('awaiting_deposit', $t->state);
        $this->assertSame(1, $t->sync_error_count);
        $this->assertSame('server', $t->last_sync_error_kind);
        $this->assertGreaterThan(0, (int) now()->diffInSeconds($t->next_sync_at, false));
    }

    public function test_provider_events_for_a_failed_poll_hold_no_secret(): void
    {
        $this->fakeHttp(['*' => Http::response('boom', 500)]);

        $this->sync($this->liveTransfer());

        $rows = json_encode(PrivateSendProviderEvent::query()->get()->toArray());
        $this->assertNotSame('[]', $rows);
        $this->assertStringNotContainsString('test-key-not-real', (string) $rows);
        $this->assertStringNotContainsString('pt-live-0001', (string) json_encode(PrivateSendProviderEvent::query()->pluck('redacted_response')->all()));
    }
}
