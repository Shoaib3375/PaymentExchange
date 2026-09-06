<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Console\Command;

/**
 * Development/testing helper — simulates an order progressing through states.
 *
 * Usage:
 *   php artisan order:simulate {uuid}
 *   php artisan order:simulate {uuid} --step=deposit_detected
 *   php artisan order:simulate {uuid} --step=completed
 *
 * DO NOT use in production. Only available when APP_ENV != production.
 */
class SimulateOrderCommand extends Command
{
    protected $signature   = 'order:simulate
                                {uuid : The order UUID}
                                {--step= : Target step (deposit_detected|deposit_confirmed|completed|failed)}';
    protected $description = '[DEV] Simulate an order state transition for testing';

    public function handle(OrderService $orderService): int
    {
        if (app()->environment('production')) {
            $this->error('This command is not available in production.');
            return self::FAILURE;
        }

        $this->warn('⚠ This command creates FAKE test data. Run cleanup after testing.');
        $this->newLine();

        $order = Order::where('uuid', $this->argument('uuid'))
            ->with(['sellCurrency', 'buyCurrency', 'quote'])
            ->first();

        if (! $order) {
            $this->error("Order not found: {$this->argument('uuid')}");
            return self::FAILURE;
        }

        $this->info("Order: {$order->uuid}  Status: {$order->status}");
        $this->info("Pair:  {$order->sellCurrency?->code} → {$order->buyCurrency?->code}");
        $this->info("Amount: {$order->sell_amount} → {$order->buy_amount}");

        $step = $this->option('step') ?? $this->choice('Choose step to simulate', [
            'deposit_detected',
            'deposit_confirmed',
            'completed',
            'failed',
        ], 0);

        $fakeTxid = 'TEST_TXID_' . strtoupper(substr(md5(uniqid()), 0, 12));

        switch ($step) {
            case 'deposit_detected':
                $orderService->markDepositDetected($order, $fakeTxid, 'system');
                $this->info("✓ deposit_detected — txid: {$fakeTxid}");
                break;

            case 'deposit_confirmed':
                // Auto-advance through detected first if needed
                if ($order->status === 'awaiting_deposit') {
                    $order = $orderService->markDepositDetected($order, $fakeTxid, 'system');
                    $this->info("  → deposit_detected");
                }
                $order = $orderService->markDepositConfirmed($order, 1, 'system');
                $this->info("✓ deposit_confirmed");
                break;

            case 'completed':
                if ($order->status === 'awaiting_deposit') {
                    $order = $orderService->markDepositDetected($order, $fakeTxid, 'system');
                    $this->info("  → deposit_detected");
                }
                if ($order->status === 'deposit_detected') {
                    $order = $orderService->markDepositConfirmed($order, 1, 'system');
                    $this->info("  → deposit_confirmed");
                }
                if ($order->status === 'deposit_confirmed') {
                    $order = $orderService->markProviderExecutionPending($order, 'TEST_EXEC_' . strtoupper(substr(md5(uniqid()), 0, 8)), 1, 'system');
                    $this->info("  → provider_execution_pending");
                }
                if ($order->status === 'provider_execution_pending') {
                    $order = $orderService->markProviderExecuted($order, 'system');
                    $this->info("  → provider_executed");
                }
                if ($order->status === 'provider_executed') {
                    $order = $orderService->markSettlementPending($order, 'system');
                    $this->info("  → settlement_pending");
                }
                if ($order->status === 'settlement_pending') {
                    $settleTxid = 'TEST_SETTLE_' . strtoupper(substr(md5(uniqid()), 0, 12));
                    $order = $orderService->complete($order, $settleTxid, 'system');
                    $this->info("✓ completed — settlement_txid: {$settleTxid}");
                } else {
                    $this->warn("Cannot complete from status: {$order->status}");
                    return self::FAILURE;
                }
                break;

            case 'failed':
                $orderService->fail($order, 'Simulated failure for testing.', 'system');
                $this->info("✓ failed");
                break;

            default:
                $this->error("Unknown step: {$step}");
                return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
