<?php

declare(strict_types=1);

namespace Tests\Feature\Investigation;

use App\Domain\Investigation\InvestigationServiceIdentity;
use App\Models\Currency;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\Quote;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fixtures for the FE-M11 investigation API tests. Rows are inserted with the query builder so
 * the tests control every column, including free-text and payload columns that the API must
 * never expose. PII_MARKER is planted in every such column.
 */
trait InvestigationFixtures
{
    public const PII_MARKER = 'SECRET-PII-MARKER-7f3a';

    protected function bootInvestigation(bool $enabled = true): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        config(['fintech.investigation.enabled' => $enabled, 'fintech.audit.enabled' => false]);
    }

    /** Create a valid investigation token: only the read ability, 30 day expiry. Returns the plain text token. */
    protected function investigationToken(?array $abilities = null, mixed $expiresAt = 'default'): string
    {
        $user = InvestigationServiceIdentity::ensure();

        return $user->createToken(
            'test',
            $abilities ?? ['service:investigation:read'],
            $expiresAt === 'default' ? now()->addDays(30) : $expiresAt,
        )->plainTextToken;
    }

    /** @return array<string,string> */
    protected function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];
    }

    protected function base(): string
    {
        return '/api/internal/investigation/v1/';
    }

    /**
     * Seed one row of every kind plus guest rows that must never be returned.
     *
     * @return array<string, mixed>
     */
    protected function seedInvestigationData(): array
    {
        $user = User::factory()->create();
        $sell = Currency::factory()->create(['code' => 'USDT']);
        $buy  = Currency::factory()->create(['code' => 'USDC']);

        $order = $this->makeOrder($user->id, $sell, $buy);
        $guestOrder = $this->makeOrder(null, $sell, $buy);

        $walletId = DB::table('wallets')->insertGetId([
            'user_id' => $user->id, 'currency_id' => $sell->id, 'balance' => '100.5',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $provider = LiquidityProvider::factory()->create();
        $corr     = 'corr-' . Str::random(10);

        // Ledger
        $accountId = DB::table('ledger_accounts')->insertGetId([
            'code' => 'acct-' . Str::random(6), 'name' => 'Customer', 'owner_type' => 'user', 'owner_id' => $user->id,
            'currency_id' => $sell->id, 'account_type' => 'customer_liability', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $journalUuid = (string) Str::uuid();
        $journalId = DB::table('journal_entries')->insertGetId([
            'uuid' => $journalUuid, 'reference_type' => 'order', 'reference_id' => $order->id,
            'description' => self::PII_MARKER . ' description', 'status' => 'posted', 'actor_type' => 'user',
            'actor_id' => $user->id, 'correlation_id' => $corr, 'reason' => self::PII_MARKER . ' reason',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('ledger_postings')->insert([
            ['journal_entry_id' => $journalId, 'ledger_account_id' => $accountId, 'debit' => '10.123456789', 'credit' => '0',
             'currency_id' => $sell->id, 'description' => self::PII_MARKER, 'line_no' => 1, 'dim_user_id' => $user->id, 'created_at' => now()],
            ['journal_entry_id' => $journalId, 'ledger_account_id' => $accountId, 'debit' => '0', 'credit' => '10.123456789',
             'currency_id' => $sell->id, 'description' => self::PII_MARKER, 'line_no' => 2, 'dim_user_id' => null, 'created_at' => now()],
        ]);
        // Defensive: a journal that points at a guest order must be excluded.
        DB::table('journal_entries')->insert([
            'uuid' => (string) Str::uuid(), 'reference_type' => 'order', 'reference_id' => $guestOrder->id,
            'description' => 'guest journal', 'status' => 'posted', 'actor_type' => 'system', 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Wallet
        $txId = DB::table('wallet_transactions')->insertGetId([
            'wallet_id' => $walletId, 'type' => 'deposit', 'amount' => '5.25', 'balance_after' => '105.75',
            'reference_type' => 'order', 'reference_id' => $order->id, 'note' => self::PII_MARKER . ' note',
            'created_by' => $user->id, 'created_at' => now(),
        ]);
        $holdId = DB::table('balance_holds')->insertGetId(['hold_kind' => 'wallet', 
            'wallet_id' => $walletId, 'user_id' => $user->id, 'asset_id' => $sell->id, 'amount' => '3.5', 'settled_amount' => '0',
            'purpose' => 'EXCHANGE', 'reference_type' => 'order', 'reference_key' => (string) $order->id, 'state' => 'RESERVED',
            'metadata' => json_encode(['note' => self::PII_MARKER]), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $guestHoldId = DB::table('balance_holds')->insertGetId(['hold_kind' => 'wallet', 
            'wallet_id' => $walletId, 'user_id' => $user->id, 'asset_id' => $sell->id, 'amount' => '1', 'settled_amount' => '0',
            'purpose' => 'EXCHANGE', 'reference_type' => 'GuestExchange', 'reference_key' => '1', 'state' => 'RESERVED',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Workflows
        $wfId = (string) Str::uuid();
        DB::table('financial_workflows')->insert([
            'id' => $wfId, 'type' => 'withdrawal', 'reference_type' => 'order', 'reference_id' => (string) $order->id,
            'state' => 'COMPLETED', 'context' => json_encode(['correlation_id' => $corr, 'email' => self::PII_MARKER]),
            'idempotency_key' => 'idem-' . self::PII_MARKER, 'actor_id' => $user->id, 'max_retries' => 3,
            'failed_reason' => self::PII_MARKER, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $stepId = DB::table('workflow_steps')->insertGetId([
            'workflow_id' => $wfId, 'step_name' => 'reserve', 'state' => 'COMPLETED', 'max_attempts' => 3,
            'output' => json_encode(['secret' => self::PII_MARKER]),
        ]);
        DB::table('workflow_events')->insert([
            'workflow_id' => $wfId, 'step_id' => $stepId, 'event_type' => 'step.completed',
            'payload' => json_encode(['secret' => self::PII_MARKER]), 'created_at' => now(),
        ]);
        DB::table('financial_workflows')->insert([
            'id' => (string) Str::uuid(), 'type' => 'withdrawal', 'reference_type' => 'order', 'reference_id' => (string) $guestOrder->id,
            'state' => 'PENDING', 'context' => '{}', 'actor_id' => $user->id, 'max_retries' => 3,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Webhooks
        $webhookUuid = (string) Str::uuid();
        DB::table('webhook_events')->insert([
            'uuid' => $webhookUuid, 'provider_id' => $provider->id, 'provider_event_id' => 'evt-1', 'event_type' => 'payment.done',
            'payload' => json_encode(['card' => self::PII_MARKER]), 'raw_body' => '{"card":"' . self::PII_MARKER . '"}',
            'signature' => 'sig-' . self::PII_MARKER, 'order_id' => $order->id, 'status' => 'processed',
            'last_error' => self::PII_MARKER, 'received_ip' => '203.0.113.9', 'ip_address' => '203.0.113.9',
            'headers_redacted' => json_encode(['x' => self::PII_MARKER]), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('webhook_events')->insert([
            'uuid' => (string) Str::uuid(), 'provider_id' => $provider->id, 'provider_event_id' => 'evt-guest', 'event_type' => 'payment.done',
            'payload' => '{}', 'raw_body' => '{}', 'order_id' => $guestOrder->id, 'status' => 'processed',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Provider records
        $recordUuid = (string) Str::uuid();
        DB::table('provider_responses')->insert([
            'uuid' => $recordUuid, 'provider_id' => $provider->id, 'order_id' => $order->id, 'direction' => 'outbound',
            'http_method' => 'POST', 'endpoint_url' => 'https://api.provider.test/v1/pay?apikey=' . self::PII_MARKER,
            'http_status' => 200, 'latency_ms' => 120, 'operation' => 'create_order',
            'request_body_redacted' => json_encode(['addr' => self::PII_MARKER]), 'response_body_redacted' => json_encode(['addr' => self::PII_MARKER]),
            'request_headers_redacted' => json_encode(['a' => self::PII_MARKER]), 'response_headers_redacted' => json_encode(['a' => self::PII_MARKER]),
            'is_error' => false, 'error_message_redacted' => self::PII_MARKER, 'recorded_at' => now(),
        ]);
        DB::table('provider_responses')->insert([
            'uuid' => (string) Str::uuid(), 'provider_id' => $provider->id, 'order_id' => $guestOrder->id, 'direction' => 'outbound',
            'http_method' => 'POST', 'endpoint_url' => 'https://api.provider.test/v1/guest', 'http_status' => 200, 'operation' => 'create_order',
            'is_error' => false, 'recorded_at' => now(),
        ]);

        // Reconciliation
        $runUuid = (string) Str::uuid();
        $runId = DB::table('reconciliation_runs')->insertGetId([
            'uuid' => $runUuid, 'period_date' => now()->toDateString(), 'scope' => 'wallet_balance', 'status' => 'completed',
            'type' => 'WALLET_BALANCE', 'notes' => self::PII_MARKER, 'error_message' => self::PII_MARKER, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $caseUuid = (string) Str::uuid();
        DB::table('reconciliation_cases')->insert([
            'uuid' => $caseUuid, 'reconciliation_run_id' => $runId, 'order_id' => $order->id, 'case_type' => 'MISSING_INTERNAL',
            'severity' => 'medium', 'status' => 'open', 'description' => self::PII_MARKER, 'resolution' => self::PII_MARKER,
            'root_cause' => self::PII_MARKER, 'asset_code' => 'USDT', 'expected_amount' => '100.5', 'actual_amount' => '99.25',
            'difference_amount' => '1.25', 'evidence' => json_encode(['x' => self::PII_MARKER]),
            'metadata' => json_encode(['investigation_ref' => 'INV-2026-0001', 'note' => self::PII_MARKER]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('reconciliation_cases')->insert([
            'uuid' => (string) Str::uuid(), 'order_id' => $guestOrder->id, 'case_type' => 'MISSING_INTERNAL', 'severity' => 'low',
            'status' => 'open', 'description' => 'guest', 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Audit
        $auditId = DB::table('financial_audit_entries')->insertGetId([
            'stream_id' => 'stream-a', 'sequence' => 1, 'prev_hash' => str_repeat('0', 64), 'entry_hash' => hash('sha256', 'a'),
            'actor_id' => $user->id, 'actor_type' => 'user', 'action' => 'wallet.adjusted', 'entity_type' => 'wallet',
            'entity_id' => (string) $walletId, 'before_state' => json_encode(['email' => self::PII_MARKER, 'balance' => '1']),
            'after_state' => json_encode(['email' => self::PII_MARKER, 'balance' => '2']), 'reason' => self::PII_MARKER,
            'source_ip' => '203.0.113.9', 'request_id' => 'req-1', 'correlation_id' => $corr, 'created_at' => now(),
        ]);
        DB::table('financial_audit_entries')->insert([
            'stream_id' => 'stream-b', 'sequence' => 1, 'prev_hash' => str_repeat('0', 64), 'entry_hash' => hash('sha256', 'b'),
            'action' => 'guest_exchange.created', 'entity_type' => 'guest_exchange', 'entity_id' => '1', 'created_at' => now(),
        ]);

        // Approvals, permission changes, outbox
        $approvalId = (string) Str::uuid();
        DB::table('approval_requests')->insert([
            'id' => $approvalId, 'operation_type' => 'LARGE_WITHDRAWAL', 'status' => 'PENDING', 'maker_id' => $user->id,
            'payload' => json_encode(['iban' => self::PII_MARKER]), 'decision_reason' => self::PII_MARKER, 'override_reason' => self::PII_MARKER,
            'requires_step_up' => false, 'emergency_override' => false, 'expires_at' => now()->addDay(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $changeId = DB::table('permission_changes')->insertGetId([
            'user_id' => $user->id, 'changed_by' => $user->id, 'action' => 'ROLE_ASSIGNED', 'permission_or_role' => 'auditor',
            'reason' => self::PII_MARKER, 'ip_address' => '203.0.113.9', 'created_at' => now(),
        ]);
        $eventId = 'evt-' . Str::uuid();
        DB::table('outbox_events')->insert([
            'event_id' => $eventId, 'event_type' => 'order.created', 'payload' => json_encode(['email' => self::PII_MARKER]),
            'aggregate_type' => 'order', 'aggregate_id' => (string) $order->uuid, 'correlation_id' => $corr, 'status' => 'pending',
            'last_error' => self::PII_MARKER, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('outbox_events')->insert([
            'event_id' => 'evt-' . Str::uuid(), 'event_type' => 'order.created', 'payload' => '{}',
            'aggregate_type' => 'order', 'aggregate_id' => (string) $guestOrder->uuid, 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return compact(
            'user', 'order', 'guestOrder', 'walletId', 'txId', 'holdId', 'guestHoldId', 'wfId', 'webhookUuid', 'recordUuid',
            'runUuid', 'caseUuid', 'auditId', 'approvalId', 'changeId', 'eventId', 'journalUuid', 'corr', 'provider'
        );
    }

    private function makeOrder(?int $userId, Currency $sell, Currency $buy): Order
    {
        $quote = Quote::factory()->create([
            'user_id' => $userId, 'sell_currency_id' => $sell->id, 'buy_currency_id' => $buy->id,
        ]);

        return \Database\Factories\OrderFactory::new()->create([
            'user_id' => $userId, 'quote_id' => $quote->id, 'sell_currency_id' => $sell->id, 'buy_currency_id' => $buy->id,
            'risk_status' => 'cleared', 'status' => 'awaiting_deposit',
        ]);
    }

    /** @return list<string> the endpoint list paths of the allow-list. */
    protected function listPaths(): array
    {
        return [
            'ledger/journals', 'wallet-movements', 'wallet-holds', 'workflows', 'webhook-evidence', 'provider-records',
            'reconciliation/runs', 'reconciliation/cases', 'audit-events', 'approval-events', 'permission-changes', 'outbox-events',
        ];
    }
}
