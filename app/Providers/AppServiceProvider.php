<?php

namespace App\Providers;

use App\Contracts\Blockchain\BlockchainScannerInterface;
use App\Domain\Audit\FinancialAuditWriter;
use App\Domain\Ledger\LedgerOutboxWriter;
use App\Domain\Ledger\OutboxTableWriter;
use App\Exchange\LiquidityRouter;
use App\Exchange\ProviderAdapterFactory;
use App\Services\Blockchain\BlockchainScannerManager;
use App\Services\Blockchain\TatumBlockchainScanner;
use App\Services\Fintech\HoldService;
use App\Services\Fintech\WalletBalanceReader;
use App\Services\LedgerService;
use App\Services\WalletLedgerService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // LedgerService is a singleton — all callers share the same instance
        $this->app->singleton(LedgerService::class);

        // OperatorAlert — singleton so deduplication cache keys are consistent
        $this->app->singleton(\App\Services\OperatorAlert::class);

        // WalletLedgerService gets LedgerService injected so every wallet
        // operation emits a balanced journal entry
        $this->app->singleton(WalletLedgerService::class, function ($app) {
            return new WalletLedgerService($app->make(LedgerService::class));
        });

        // ProviderAdapterFactory and QuoteEngine are singletons (no heavy deps)
        $this->app->singleton(ProviderAdapterFactory::class);
        $this->app->singleton(\App\Exchange\QuoteEngine::class);

        // LiquidityRouter is bound lazily (not singleton) — it depends on OrderService
        // which depends on QuoteRevalidationService which depends on LiquidityRouter.
        // Making this a regular binding breaks the circular chain and lets the
        // container resolve fresh instances only when actually needed.
        $this->app->bind(LiquidityRouter::class);

        $this->app->singleton(\App\Services\QuoteRevalidationService::class);

        // OrderService gets LedgerService injected so every deposit confirmation
        // and order completion records a balanced journal entry.
        $this->app->singleton(\App\Services\OrderService::class, function ($app) {
            return new \App\Services\OrderService(
                $app->make(\App\Services\QuoteService::class),
                $app->make(\App\Services\QuoteRevalidationService::class),
                $app->make(\App\Services\LedgerService::class),
            );
        });

        // Compliance services
        $this->app->singleton(\App\Services\JurisdictionService::class);
        $this->app->singleton(\App\Services\ScreeningService::class);

        // ── FE-M04: Wallet holds (shadow-only) ───────────────────────────────
        // Bind LedgerOutboxWriter interface to the table-backed implementation.
        // This binding is shared with the existing domain services (LedgerPostingService,
        // AccountingPeriodService). Callers that need a different implementation
        // can override in tests via $this->app->bind(LedgerOutboxWriter::class, ...).
        $this->app->singleton(LedgerOutboxWriter::class, OutboxTableWriter::class);

        $this->app->singleton(WalletBalanceReader::class);

        $this->app->singleton(HoldService::class, function ($app) {
            return new HoldService(
                balanceReader: $app->make(WalletBalanceReader::class),
                audit:         class_exists(FinancialAuditWriter::class)
                                   ? $app->make(FinancialAuditWriter::class)
                                   : null,
                outbox:        $app->make(LedgerOutboxWriter::class),
            );
        });

        // ── Blockchain scanner (Tatum adapter) ────────────────────────────────
        // Bind the interface to the Tatum implementation.
        // To swap scanners: change this binding — nothing else needs changing.
        $this->app->singleton(BlockchainScannerInterface::class, function () {
            return new TatumBlockchainScanner(
                apiKey:         config('tatum.api_key', ''),
                timeoutSeconds: (int) config('tatum.timeout_seconds', 10),
            );
        });

        $this->app->singleton(BlockchainScannerManager::class, function ($app) {
            return new BlockchainScannerManager(
                $app->make(BlockchainScannerInterface::class),
            );
        });

        // ── FE-M09b: Maker-Checker approval request service ──────────────────
        $this->app->singleton(\App\Services\ApprovalRequestService::class, function ($app) {
            return new \App\Services\ApprovalRequestService(
                audit:  $app->make(FinancialAuditWriter::class),
                outbox: $app->make(OutboxTableWriter::class),
                stepUp: $app->make(\App\Services\StepUpAuthService::class),
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Centralized wallet-ownership check for withdrawal approval.
        \Illuminate\Support\Facades\Gate::policy(\App\Models\WithdrawRequest::class, \App\Policies\WithdrawalApprovalPolicy::class);

        // Guest manual review: loud (non-blocking) warning if the flag is on while readiness items are open.
        // Does nothing while the flag is off (default). Web/queue processes only; commands call it explicitly.
        if (! $this->app->runningInConsole()) {
            \App\Domain\GuestReview\GuestReviewBootGuard::run();
        }

        // ── Prometheus metrics collector ──────────────────────────────────────
        if (class_exists(\Spatie\Prometheus\Facades\Prometheus::class)) {
            \Spatie\Prometheus\Facades\Prometheus::registerCollectorClasses([
                \App\Metrics\AppMetricsCollector::class,
            ]);
        }

        // ── API rate limits ───────────────────────────────────────────────────
        // Authenticated users get a higher bucket (keyed by user ID).
        // Unauthenticated requests are keyed by IP.

        // General API — covers all routes not given a specific limiter.
        // 600/min for authenticated users, 120/min for guests.
        RateLimiter::for('api', fn (Request $request) =>
            $request->user()
                ? Limit::perMinute(600)->by('user:' . $request->user()->id)
                : Limit::perMinute(120)->by('ip:' . $request->ip())
        );

        // FE-M11: AGIO investigation read-only API, limited per service token (or per IP when anonymous).
        RateLimiter::for('investigation', fn (Request $request) =>
            Limit::perMinute((int) config('fintech.investigation.rate_limit_per_minute', 300))
                ->by('inv:' . sha1((string) ($request->bearerToken() ?: $request->ip())))
        );

        // Reference data (currencies, networks, exchange-pairs, fee-tiers, images).
        // These are heavily cached — higher limit is safe. Frontend SPA calls
        // these on every page load.
        RateLimiter::for('ref-data', fn (Request $request) =>
            $request->user()
                ? Limit::perMinute(300)->by('user:' . $request->user()->id)
                : Limit::perMinute(200)->by('ip:' . $request->ip())
        );

        // Currency images — served with ETag/304 so most responses are tiny,
        // but pages can have 48+ images. Allow burst.
        RateLimiter::for('currency-images', fn (Request $request) =>
            Limit::perMinute(500)->by($request->ip())
        );

        // Quote creation — each quote hits external provider APIs.
        // Generous for logged-in users, tighter for guests.
        RateLimiter::for('quotes', fn (Request $request) =>
            $request->user()
                ? Limit::perMinute(30)->by('user:' . $request->user()->id)
                : Limit::perMinute(10)->by('ip:' . $request->ip())
        );

        // Auth endpoints — brute-force protection.
        RateLimiter::for('auth', fn (Request $request) =>
            Limit::perMinute(10)->by('ip:' . $request->ip())
        );

        // Guest LIVE orders (no account, provider-backed). Creation is strict;
        // reads/cancels allow 10 s polling.
        RateLimiter::for('guest-order-create', fn (Request $request) =>
            Limit::perHour(10)->by('guest-order:' . $request->ip())
        );
        RateLimiter::for('guest-order-read', fn (Request $request) =>
            Limit::perMinute(120)->by('guest-order-read:' . $request->ip())
        );

        // Guest exchange — document-based, manual process. Strict.
        RateLimiter::for('guest-exchange', fn (Request $request) =>
            Limit::perHour(20)->by('ip:' . $request->ip())
        );

        // Admin — admins should never be rate-limited on their own panel.
        RateLimiter::for('admin', fn (Request $request) =>
            Limit::perMinute(1000)->by('user:' . ($request->user()?->id ?: $request->ip()))
        );

        // SSE order stream — limit concurrent connections per user.
        // Each open EventSource holds one connection; 10/min prevents flooding.
        RateLimiter::for('sse', fn (Request $request) =>
            Limit::perMinute(10)->by('sse:' . ($request->user()?->id ?: $request->ip()))
        );

        // Tatum blockchain webhooks — Tatum sends from known IPs, high throughput OK.
        // Keyed by IP so individual IPs can't abuse. 300/min covers bursts during
        // periods of high on-chain activity.
        RateLimiter::for('tatum-webhook', fn (Request $request) =>
            Limit::perMinute(300)->by('tatum:' . $request->ip())
        );

        // 2FA challenge resolution — protects verify/recovery endpoints against
        // brute-force attacks on challenge tokens and TOTP codes.
        RateLimiter::for('2fa-verify', fn (Request $request) =>
            Limit::perMinute(10)->by('2fa:' . $request->ip())
        );
    }
}
