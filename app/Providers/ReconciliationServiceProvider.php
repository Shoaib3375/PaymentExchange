<?php

namespace App\Providers;

use App\Services\Reconciliation\SourceRegistry;
use App\Services\Reconciliation\Sources\BankSettlementSource;
use App\Services\Reconciliation\Sources\BlockchainDepositSource;
use App\Services\Reconciliation\Sources\BlockchainPayoutSource;
use App\Services\Reconciliation\Sources\GuestOrderSource;
use App\Services\Reconciliation\Sources\LedgerSource;
use App\Services\Reconciliation\Sources\LiquidityProviderSource;
use App\Services\Reconciliation\Sources\LocalPaymentSource;
use App\Services\Reconciliation\Sources\NetworkFeeSource;
use App\Services\Reconciliation\Sources\ProviderApiLogSource;
use App\Services\Reconciliation\Sources\ProviderFeeSource;
use App\Services\Reconciliation\Sources\TatumSource;
use App\Services\Reconciliation\Sources\WalletBalanceSource;
use App\Services\Reconciliation\Sources\WebhookEventSource;
use Illuminate\Support\ServiceProvider;

/**
 * FE-M08 — ReconciliationServiceProvider.
 *
 * Registers the SourceRegistry singleton and all source implementations.
 * This provider is conditionally registered in bootstrap/providers.php only
 * when config('fintech.reconciliation.enabled') is true (lazy registration).
 *
 * Shadow-only: nothing in the reconciliation engine runs unless this provider
 * is registered, which only happens when the feature flag is on.
 *
 * Future singletons to add once built:
 *   ReconciliationService (M08 Phase 2)
 *   ReconciliationMatcher (M08 Phase 2)
 */
class ReconciliationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SourceRegistry::class, function () {
            $registry = new SourceRegistry();

            // Real sources (query existing tables)
            $registry->register(new LedgerSource());
            $registry->register(new WalletBalanceSource());
            $registry->register(new BlockchainDepositSource());
            $registry->register(new BlockchainPayoutSource());
            $registry->register(new ProviderApiLogSource());
            $registry->register(new WebhookEventSource());
            $registry->register(new GuestOrderSource());

            // Stub sources (fetch() returns []; blocked by future milestones)
            $registry->register(new TatumSource());
            $registry->register(new LiquidityProviderSource());
            $registry->register(new LocalPaymentSource());
            $registry->register(new BankSettlementSource());
            $registry->register(new ProviderFeeSource());
            $registry->register(new NetworkFeeSource());

            return $registry;
        });

        // ReconciliationService and ReconciliationMatcher will be bound here
        // in M08 Phase 2 once their implementations exist.
    }

    public function boot(): void
    {
        //
    }
}
