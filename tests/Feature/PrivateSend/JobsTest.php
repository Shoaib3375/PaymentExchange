<?php

declare(strict_types=1);

namespace Tests\Feature\PrivateSend;

use App\Domain\PrivateSend\Jobs\DetectStuckPrivateSendTransfers;
use App\Domain\PrivateSend\Jobs\ExpirePrivateSendQuotes;
use App\Domain\PrivateSend\Jobs\ExpirePrivateSendTransfers;
use App\Domain\PrivateSend\Jobs\PollPrivateSendTransfers;
use App\Domain\PrivateSend\Jobs\PrunePrivateSendSensitiveData;
use App\Domain\PrivateSend\Jobs\ResolveStaleCreateIntents;
use App\Domain\PrivateSend\Jobs\SyncPrivateSendTransfer;
use App\Domain\PrivateSend\Models\PrivateSendQuote;
use App\Domain\PrivateSend\Models\PrivateSendReconciliationRecord;
use App\Domain\PrivateSend\Models\PrivateSendTransfer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\PrivateSend\BuildsPrivateSendRows;
use Tests\Support\PrivateSend\PreventsRealHttp;
use Tests\TestCase;

#[Group('private-send')]
class JobsTest extends TestCase
{
    use BuildsPrivateSendRows;
    use PreventsRealHttp;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preventRealHttp();
    }

    private function transfer(string $state, array $o = []): PrivateSendTransfer
    {
        $this->n++;
        $needsProvider = ! in_array($state, ['create_requested', 'create_unknown', 'create_failed'], true);

        return $this->makeTransferRow($this->makeQuoteRow(), array_merge([
            'state' => $state,
            'provider_transfer_id' => $needsProvider ? 'mkj'.str_pad((string) $this->n, 9, '0', STR_PAD_LEFT).'a' : null,
            'payin_address_enc' => $needsProvider ? 'MOCKPAYIN'.$this->n : null,
            'payin_address_hash' => $needsProvider ? hash('sha256', 'p'.$this->n.microtime()) : null,
        ], $o))->refresh();
    }

    public function test_poll_leases_due_pollable_rows_and_dispatches_one_sync_each(): void
    {
        Queue::fake();
        $due = $this->transfer('awaiting_deposit', ['next_sync_at' => now()->subMinute()]);
        $due2 = $this->transfer('processing', ['next_sync_at' => now()->subSeconds(5)]);
        $this->transfer('awaiting_deposit', ['next_sync_at' => now()->addMinutes(5)]);
        $this->transfer('awaiting_deposit', ['next_sync_at' => now()->subMinute(), 'sync_locked_until' => now()->addMinute()]);
        $this->transfer('completed', ['next_sync_at' => now()->subMinute()]);
        $this->transfer('create_unknown', ['next_sync_at' => now()->subMinute()]);

        $ids = (new PollPrivateSendTransfers)->handle();

        $this->assertEqualsCanonicalizing([$due->id, $due2->id], $ids);
        Queue::assertPushed(SyncPrivateSendTransfer::class, 2);
        $this->assertNotNull($due->refresh()->sync_locked_until);
        $this->assertSame([], (new PollPrivateSendTransfers)->handle(), 'a leased row is not taken twice');
    }

    public function test_poll_respects_the_batch_size_and_orders_by_due_time(): void
    {
        Queue::fake();
        config(['private_send.polling.batch_size' => 2]);
        $oldest = $this->transfer('awaiting_deposit', ['next_sync_at' => now()->subMinutes(30)]);
        $next = $this->transfer('awaiting_deposit', ['next_sync_at' => now()->subMinutes(20)]);
        $this->transfer('awaiting_deposit', ['next_sync_at' => now()->subMinutes(10)]);

        $ids = (new PollPrivateSendTransfers)->handle();

        $this->assertSame([$oldest->id, $next->id], $ids);
    }

    public function test_sync_job_runs_the_synchronizer_and_failure_releases_the_lease(): void
    {
        $t = $this->transfer('awaiting_deposit', ['next_sync_at' => now()->subMinute(), 'sync_locked_until' => now()->addMinute()]);
        $t->forceFill(['provider_transfer_id' => 'mkjsyncjob00c'])->save();

        app()->call([new SyncPrivateSendTransfer($t->id), 'handle']);
        $this->assertSame('processing', $t->refresh()->state);

        $t->forceFill(['sync_locked_until' => now()->addMinute()])->save();
        (new SyncPrivateSendTransfer($t->id))->failed(new \RuntimeException('x'));
        $this->assertNull($t->refresh()->sync_locked_until);
        $this->assertSame(1, (new SyncPrivateSendTransfer($t->id))->tries);
        $this->assertSame(30, (new SyncPrivateSendTransfer($t->id))->timeout);
    }

    public function test_a_claimed_intent_without_an_outcome_becomes_create_unknown(): void
    {
        $stale = $this->transfer('create_requested', ['create_attempted_at' => now()->subMinutes(2)]);
        $fresh = $this->transfer('create_requested', ['create_attempted_at' => now()->subSeconds(5)]);

        $result = app()->call([new ResolveStaleCreateIntents, 'handle']);

        $this->assertSame(1, $result['unknown']);
        $this->assertSame('create_unknown', $stale->refresh()->state);
        $this->assertSame('create_requested', $fresh->refresh()->state);
        $this->assertSame(1, PrivateSendReconciliationRecord::query()->where('transfer_id', $stale->id)->where('kind', 'create_unknown')->count());
    }

    public function test_an_intent_nobody_claimed_fails_safely_because_nothing_was_posted(): void
    {
        $old = $this->transfer('create_requested', ['create_attempted_at' => null, 'created_at' => now()->subHour()]);
        $new = $this->transfer('create_requested', ['create_attempted_at' => null]);

        $result = app()->call([new ResolveStaleCreateIntents, 'handle']);

        $this->assertSame(1, $result['failed']);
        $this->assertSame('create_failed', $old->refresh()->state);
        $this->assertSame('create_requested', $new->refresh()->state);
        $this->assertSame(0, PrivateSendReconciliationRecord::query()->count(), 'no provider call, so no reconciliation case');
    }

    public function test_quotes_expire_and_transfers_follow_the_deposit_and_abandon_clocks(): void
    {
        $q = $this->makeQuoteRow(['expires_at' => now()->subSecond()]);
        $live = $this->makeQuoteRow(['expires_at' => now()->addMinute()]);
        $this->assertSame(1, (new ExpirePrivateSendQuotes)->handle());
        $this->assertSame('expired', $q->refresh()->status);
        $this->assertSame('active', $live->refresh()->status);

        $late = $this->transfer('awaiting_deposit', ['deposit_deadline_at' => now()->subMinute()]);
        $open = $this->transfer('awaiting_deposit', ['deposit_deadline_at' => now()->addHour()]);
        $old = $this->transfer('expired');
        DB::table('private_send_transfers')->where('id', $old->id)->update(['state_changed_at' => now()->subDays(31)]);

        $result = app()->call([new ExpirePrivateSendTransfers, 'handle']);

        $this->assertSame(['expired' => 1, 'abandoned' => 1], $result);
        $this->assertSame('expired', $late->refresh()->state);
        $this->assertSame('awaiting_deposit', $open->refresh()->state);
        $this->assertSame('abandoned', $old->refresh()->state);
        $this->assertNull($old->next_sync_at);
    }

    public function test_stuck_detection_opens_one_case_per_transfer_and_does_not_resolve_anything(): void
    {
        $stuck = $this->transfer('processing');
        DB::table('private_send_transfers')->where('id', $stuck->id)->update(['state_changed_at' => now()->subHours(7)]);
        $fine = $this->transfer('processing');

        app()->call([new DetectStuckPrivateSendTransfers, 'handle']);
        app()->call([new DetectStuckPrivateSendTransfers, 'handle']);

        $this->assertSame(1, PrivateSendReconciliationRecord::query()->where('transfer_id', $stuck->id)->where('kind', 'stale_no_progress')->count());
        $this->assertSame(0, PrivateSendReconciliationRecord::query()->where('transfer_id', $fine->id)->count());
        $this->assertSame('processing', $stuck->refresh()->state);
    }

    public function test_prune_deletes_nothing(): void
    {
        $t = $this->transfer('completed');
        (new PrunePrivateSendSensitiveData)->handle();
        config(['private_send.retention.sensitive_days' => 30]);
        (new PrunePrivateSendSensitiveData)->handle();

        $this->assertSame('TRecipientAddressForTestsOnly1a2b', $t->refresh()->recipient_address_enc);
        $this->assertSame(1, PrivateSendQuote::query()->count());
    }

    public function test_jobs_use_the_existing_queues_only(): void
    {
        foreach ([new PollPrivateSendTransfers, new SyncPrivateSendTransfer(1), new ResolveStaleCreateIntents] as $job) {
            $this->assertSame('default', $job->queue);
        }
        foreach ([new ExpirePrivateSendQuotes, new ExpirePrivateSendTransfers, new DetectStuckPrivateSendTransfers, new PrunePrivateSendSensitiveData] as $job) {
            $this->assertSame('low', $job->queue);
        }
    }
}
