<?php

declare(strict_types=1);

namespace Tests\Feature\GuestExchange;

use App\Models\Currency;
use App\Models\LiquidityProvider;
use App\Models\Network;
use App\Models\Order;
use App\Models\Quote;
use App\Services\Reconciliation\GuestOrderReconciliationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Row builders for guest-order reconciliation tests. Rows are inserted directly so each test controls
 * status, ages and evidence. Every order is a guest order (user_id NULL) unless a user id is passed.
 */
trait GuestReconciliationFixtures
{
    protected const PII_EMAIL = 'pii-guest@example.com';

    protected const PII_DESTINATION = 'TGuestDestinationPII9999';

    protected const PII_REFUND = 'TGuestRefundPII8888';

    protected const PII_DEPOSIT = 'TGuestDepositAddrPII7777';

    /** @var array{0: Currency, 1: Currency} */
    protected array $coins;

    protected Network $net;

    protected function bootGuestReconciliation(): void
    {
        config(['fintech.reconciliation.enabled' => true]);
        $this->coins = $this->makeStablecoins();
        $this->net = $this->makeTrc20Network();
        LiquidityProvider::firstOrCreate(['identifier' => 'changenow'], [
            'legal_name' => 'ChangeNOW Ltd', 'status' => 'production', 'risk_rating' => 'low',
            'max_unsettled_exposure' => '100000', 'max_daily_volume' => '500000', 'circuit_open' => false,
            'consecutive_failures' => 0, 'active' => true,
        ]);
    }

    /** @param array<string,mixed> $attrs  minutes_old / updated_minutes_old control created_at / updated_at */
    protected function makeGuestOrder(string $status = 'awaiting_deposit', array $attrs = [], ?int $userId = null): Order
    {
        [$usdt, $usdc] = $this->coins;
        $created = (int) ($attrs['minutes_old'] ?? 600);
        $updated = (int) ($attrs['updated_minutes_old'] ?? $created);
        unset($attrs['minutes_old'], $attrs['updated_minutes_old']);

        $quote = Quote::create([
            'uuid' => (string) Str::uuid(), 'user_id' => $userId, 'sell_currency_id' => $usdt->id, 'buy_currency_id' => $usdc->id,
            'sell_network_id' => $this->net->id, 'buy_network_id' => $this->net->id, 'sell_amount' => '100.000000',
            'buy_amount' => '99.500000', 'fee_amount' => '0.500000', 'fee_percent' => '0.5000', 'rate' => '0.99500000',
            'provider_quote_id' => 'Q-'.uniqid(), 'status' => 'accepted', 'expires_at' => now()->addMinutes(30),
        ]);

        $order = Order::create(array_merge([
            'uuid' => (string) Str::uuid(), 'user_id' => $userId, 'quote_id' => $quote->id,
            'sell_currency_id' => $usdt->id, 'buy_currency_id' => $usdc->id,
            'sell_network_id' => $this->net->id, 'buy_network_id' => $this->net->id,
            'sell_amount' => '100.000000', 'buy_amount' => '99.500000', 'fee_amount' => '0.500000', 'rate' => '0.99500000',
            'deposit_address' => self::PII_DEPOSIT.Str::random(4), 'destination_address' => self::PII_DESTINATION,
            'risk_status' => 'cleared', 'status' => $status, 'idempotency_key' => (string) Str::uuid(),
            'provider_id' => LiquidityProvider::where('identifier', 'changenow')->value('id'),
            'provider_execution_id' => 'EXEC-'.Str::random(6),
        ], $attrs));

        DB::table('orders')->where('id', $order->id)->update([
            'created_at' => now()->subMinutes($created), 'updated_at' => now()->subMinutes($updated),
            'guest_email' => $userId === null ? self::PII_EMAIL : null,
            'refund_address' => $userId === null ? self::PII_REFUND : null,
            'completed_at' => $status === 'completed' ? now()->subMinutes($updated) : null,
        ]);

        return $order->fresh();
    }

    protected function addDeposit(Order $o, array $attrs = []): int
    {
        return DB::table('blockchain_deposits')->insertGetId(array_merge([
            'order_id' => $o->id, 'tx_hash' => 'DEP-'.Str::random(12), 'network_identifier' => 'TRON', 'currency_code' => 'USDT',
            'deposit_address' => (string) $o->deposit_address, 'received_amount' => '100.000000', 'expected_amount' => '100.000000',
            'amount_difference' => '0.000000', 'status' => 'confirmed', 'confirmations' => 20, 'required_confirmations' => 20,
            'detected_at' => now()->subMinutes(120), 'confirmed_at' => now()->subMinutes(100),
            'created_at' => now()->subMinutes(120), 'updated_at' => now()->subMinutes(100),
        ], $attrs));
    }

    protected function addPayout(Order $o, array $attrs = []): int
    {
        return DB::table('blockchain_payouts')->insertGetId(array_merge([
            'order_id' => $o->id, 'tx_hash' => 'PAY-'.Str::random(12), 'network_identifier' => 'TRC20', 'currency_code' => 'USDC',
            'payout_address' => self::PII_DESTINATION, 'expected_address' => self::PII_DESTINATION,
            'received_amount' => '99.500000', 'expected_amount' => '99.500000', 'amount_difference' => '0.000000',
            'status' => 'verified', 'address_verified' => true, 'network_verified' => true, 'currency_verified' => true,
            'amount_verified' => true, 'confirmations_verified' => true,
            'created_at' => now()->subMinutes(100), 'updated_at' => now()->subMinutes(100), 'verified_at' => now()->subMinutes(90),
        ], $attrs));
    }

    /** @return array<string,mixed>|null the finding of $type for $o in a dry run */
    protected function findingOf(Order $o, string $type): ?array
    {
        $result = app(GuestOrderReconciliationService::class)->run(dryRun: true);
        foreach ($result['findings'] as $f) {
            if ($f['internal_ref'] === $o->uuid && $f['case_type'] === $type) {
                return $f;
            }
        }

        return null;
    }

    /** @return list<string> case types found for the order in a dry run */
    protected function typesOf(Order $o): array
    {
        $result = app(GuestOrderReconciliationService::class)->run(dryRun: true);

        return array_values(array_map(fn ($f) => $f['case_type'], array_filter($result['findings'], fn ($f) => $f['internal_ref'] === $o->uuid)));
    }

    /** @param list<string> $tables @return array<string,int> */
    protected function countTables(array $tables): array
    {
        $out = [];
        foreach ($tables as $t) {
            $out[$t] = DB::table($t)->count();
        }

        return $out;
    }

    /** @return array<string,int> row counts of every table that holds balances or ledger entries */
    protected function financialCounts(): array
    {
        $out = [];
        foreach (['wallets', 'wallet_transactions', 'wallet_holds', 'journal_entries', 'ledger_postings', 'orders', 'blockchain_deposits', 'blockchain_payouts', 'webhook_events', 'unmatched_deposits', 'order_events'] as $t) {
            $out[$t] = DB::table($t)->count();
        }
        $out['sum_wallet_balance'] = (string) DB::table('wallets')->sum('balance');
        $out['sum_deposit_received'] = (string) DB::table('blockchain_deposits')->sum('received_amount');
        $out['sum_payout_received'] = (string) DB::table('blockchain_payouts')->sum('received_amount');
        $out['orders_fingerprint'] = md5(json_encode(DB::table('orders')->orderBy('id')->get()));

        return $out;
    }
}
