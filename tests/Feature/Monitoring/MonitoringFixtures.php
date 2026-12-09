<?php

declare(strict_types=1);

namespace Tests\Feature\Monitoring;

use App\Domain\Monitoring\MonitoringEvent;
use App\Domain\Monitoring\MonitoringEventFactory;
use App\Domain\Monitoring\RiskRule;
use App\Domain\Monitoring\RuleRegistry;
use App\Models\Currency;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\GuestExchange\GuestReconciliationFixtures;

/**
 * Test-only builders for the shadow monitoring suite. Thresholds set here are TEST values, not policy.
 */
trait MonitoringFixtures
{
    use GuestReconciliationFixtures;

    protected function bootMonitoring(bool $enabled = true, array $rules = []): void
    {
        $this->bootGuestReconciliation();
        Currency::query()->whereIn('code', ['USDT', 'USDC'])->update(['rate_updated_at' => now()]);
        config(['fintech.monitoring.enabled' => $enabled]);
        foreach ($rules as $id => $values) {
            foreach ($values as $k => $v) {
                config(["fintech.monitoring.rules.{$id}.{$k}" => $v]);
            }
        }
    }

    protected function eventFor(Order $order, string $source = 'test'): MonitoringEvent
    {
        return MonitoringEventFactory::fromOrder($order, $source);
    }

    protected function rule(string $id): RiskRule
    {
        return app(RuleRegistry::class)->get($id);
    }

    protected function setIp(Order $order, string $ip): void
    {
        DB::table('orders')->where('id', $order->id)->update(['created_from_ip' => $ip]);
    }

    protected function adminWith(array $permissions): User
    {
        $admin = $this->makeAdmin();
        foreach (['view-monitoring', 'resolve-monitoring-case'] as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $admin->givePermissionTo($permissions);

        return $admin;
    }

    /** Tables that monitoring must never change. */
    protected function protectedTables(): array
    {
        return ['orders', 'order_events', 'wallets', 'wallet_transactions', 'wallet_holds', 'journal_entries',
            'ledger_postings', 'financial_workflows', 'approval_requests', 'reconciliation_cases', 'financial_audit_entries',
            'blockchain_deposits', 'blockchain_payouts', 'provider_responses', 'users', 'kyc_documents'];
    }

    /** @return array<string,string> table => md5 of all rows */
    protected function checksums(array $tables): array
    {
        $out = [];
        foreach ($tables as $t) {
            $out[$t] = md5((string) json_encode(DB::table($t)->orderBy(DB::raw('1'))->get()->map(fn ($r) => (array) $r)->sortBy(fn ($r) => json_encode($r))->values()->all()));
        }

        return $out;
    }

    protected function monitoringRowCounts(): array
    {
        return [
            'evaluations' => DB::table('monitoring_evaluations')->count(),
            'cases' => DB::table('monitoring_cases')->count(),
            'audit' => DB::table('monitoring_audit_entries')->count(),
        ];
    }

    protected function providerLimit(string $limit): void
    {
        LiquidityProvider::query()->where('identifier', 'changenow')->update(['no_kyc_limit_usd' => $limit]);
    }
}
