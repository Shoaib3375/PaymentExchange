<?php

use App\Http\Controllers\Api\Admin\ActivityLogController;
use App\Http\Controllers\Api\Admin\BroadcastController;
use App\Http\Controllers\Api\Admin\ComplianceController as AdminComplianceController;
use App\Http\Controllers\Api\Admin\CurrencyController as AdminCurrencyController;
use App\Http\Controllers\Api\Admin\DashboardController;
use App\Http\Controllers\Api\Admin\DepositRequestController as AdminDepositRequestController;
use App\Http\Controllers\Api\Admin\ExchangeRequestController as AdminExchangeRequestController;
use App\Http\Controllers\Api\Admin\FileServeController;
use App\Http\Controllers\Api\Admin\KycController as AdminKycController;
use App\Http\Controllers\Api\Admin\LiquidityProviderController as AdminLiquidityProviderController;
use App\Http\Controllers\Api\Admin\NetworkController as AdminNetworkController;
use App\Http\Controllers\Api\Admin\OrderController as AdminOrderController;
use App\Http\Controllers\Api\Admin\QuoteController as AdminQuoteController;
use App\Http\Controllers\Api\Admin\ReconciliationController as AdminReconciliationController;
use App\Http\Controllers\Api\Admin\ReconciliationCasesController as AdminReconciliationCasesController;
use App\Http\Controllers\Api\Admin\RecoveryActionsController as AdminRecoveryActionsController;
use App\Http\Controllers\Admin\ReconciliationController as M08ReconciliationController;
use App\Http\Controllers\Api\Admin\ReportController;
use App\Http\Controllers\Api\Admin\WebhookEventController as AdminWebhookEventController;
use App\Http\Controllers\Admin\WebhookExplorerController;
use App\Http\Controllers\Api\Admin\RoleController;
use App\Http\Controllers\Api\Admin\SettingController;
use App\Http\Controllers\Api\Admin\SubscriptionOrderController as AdminSubscriptionOrderController;
use App\Http\Controllers\Api\Admin\SubscriptionServiceController as AdminSubscriptionServiceController;
use App\Http\Controllers\Api\Admin\SubscriptionPaymentMethodController as AdminSubscriptionPaymentMethodController;
use App\Http\Controllers\Api\Admin\SubscriptionPlanController as AdminSubscriptionPlanController;
use App\Http\Controllers\Api\Admin\SupportTicketController as AdminSupportTicketController;
use App\Http\Controllers\Api\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\Admin\WalletAddressController as AdminWalletAddressController;
use App\Http\Controllers\Api\Admin\WalletController as AdminWalletController;
use App\Http\Controllers\Api\Admin\WithdrawRequestController as AdminWithdrawRequestController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\TwoFactorController;
use App\Http\Controllers\Api\CurrencyController;
use App\Http\Controllers\Api\NetworkController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\OrderStreamController;
use App\Http\Controllers\Api\QuoteController;
use App\Http\Controllers\Api\WebhookController;
use App\Http\Controllers\Webhooks\TatumWebhookController;
use App\Http\Controllers\Api\SubscriptionOrderController;
use App\Http\Controllers\Api\SubscriptionPaymentMethodController;
use App\Http\Controllers\Api\SubscriptionServiceController;
use App\Http\Controllers\Api\ExchangePairController;
use App\Http\Controllers\Api\ExchangeCalculateController;
use App\Http\Controllers\Api\ExchangeRequestController;
use App\Http\Controllers\Api\Guest\GuestExchangeController;
use App\Http\Controllers\Api\KycController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\SupportTicketController;
use App\Http\Controllers\Api\WalletController;
use App\Http\Controllers\Api\WalletFundingController;
use App\Http\Controllers\Api\MarketController;
use App\Http\Controllers\Api\MarketReviewController;
use App\Http\Controllers\Api\WalletWithdrawalController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware(['throttle:api'])->group(function () {

    // ── Health / status check — bypasses maintenance mode intentionally ───────
    Route::get('status', fn () => response()->json(['status' => 'ok', 'ts' => now()->toIso8601String()]));

    // Deep readiness check — DB, Redis, queue, provider circuit states
    // Returns 200 (ok) or 503 (degraded). Safe to poll from load balancers.
    Route::get('health', HealthController::class);

    // ── Provider webhooks ─────────────────────────────────────────────────────
    // Outside auth:sanctum and maintenance mode — protected by VerifyProviderWebhook.
    Route::post(
        'webhooks/providers/{provider}',
        [WebhookController::class, 'receive']
    )->middleware('webhook.provider');

    // ── Tatum blockchain webhooks ──────────────────────────────────────────────
    // Tatum pushes ADDRESS_TRANSACTION events here when a deposit is detected.
    // Protected by HMAC-SHA256 signature verified inside the controller.
    // Must be outside auth:sanctum — Tatum has no user token.
    Route::post(
        'webhooks/tatum/{network}',
        [TatumWebhookController::class, 'receive']
    )->middleware(['throttle:tatum-webhook', 'webhook.timestamp', 'webhook.ip_allowlist:tatum']);
    // Also respond to OPTIONS preflight for the Tatum webhook route
    Route::options('webhooks/tatum/{network}', fn () => response('', 204));

    Route::middleware('api.maintenance')->group(function () {
        // Public
        Route::get('auth/email/verify/{hash}', [AuthController::class, 'verifyEmail'])->name('verification.verify');

        Route::prefix('auth')->middleware('throttle:auth')->group(function () {
            Route::post('register', [AuthController::class, 'register']);
            Route::post('login', [AuthController::class, 'login']);
            Route::post('forgot-password', [AuthController::class, 'forgotPassword']);
            Route::post('reset-password', [AuthController::class, 'resetPassword']);
        });

        // ── Reference / static data — high-limit limiter (cached responses) ──
        Route::middleware('throttle:ref-data')->group(function () {
            Route::get('currencies', [CurrencyController::class, 'index']);
            Route::get('currencies/{currency}/networks', [NetworkController::class, 'forCurrency']);
            Route::get('fee-tiers', [CurrencyController::class, 'feeTiers']);
            Route::get('networks', [NetworkController::class, 'index']);
            Route::get('pairs/{sellAsset}/{buyAsset}/networks', [NetworkController::class, 'forPair']);
            Route::get('exchange-pairs', [ExchangePairController::class, 'index']);
            Route::get('exchange-pairs/popular', [ExchangePairController::class, 'popular']);
            Route::get('subscription-payment-methods', [SubscriptionPaymentMethodController::class, 'index']);
            Route::get('public-settings', [\App\Http\Controllers\Api\SettingController::class, 'publicSettings']);
            Route::get('subscription-services', [SubscriptionServiceController::class, 'index']);

            // ── Market Module — Crypto Market, Pairs & Exchangers ────────────────
            Route::get('market/overview', [MarketController::class, 'overview']);
            Route::get('market/coins', [MarketController::class, 'coins']);
            Route::get('market/pairs', [MarketController::class, 'pairs']);
            Route::get('market/ticker', [MarketController::class, 'ticker']);
            Route::get('market/exchangers', [MarketController::class, 'exchangers']);
            Route::get('market/exchangers/{identifier}', [MarketController::class, 'exchangerProfile']);
            Route::get('market/exchangers/{identifier}/reviews', [MarketReviewController::class, 'index']);
            Route::post('market/reviews/{review}/helpful', [MarketReviewController::class, 'voteHelpful']);
            Route::get('partners', [MarketController::class, 'partners']);
        });

        // ── Currency images — highest burst allowance (ETag/304 mostly) ──────
        Route::get('currencies/{currency}/image', [CurrencyController::class, 'getImage'])
            ->middleware('throttle:currency-images');

        Route::get('exchange/min-amount', \App\Http\Controllers\Api\ExchangeMinAmountController::class)
            ->middleware('throttle:ref-data');

        Route::get('exchange/estimate', \App\Http\Controllers\Api\ExchangeEstimateController::class)
            ->middleware('throttle:ref-data');

        Route::post('exchange/calculate', ExchangeCalculateController::class);

        // ── M5 Swap Quote — public estimate (no auth required) ────────────────
        // Returns best available quote from all enabled providers concurrently.
        // Does NOT persist a Quote model — use POST /swap/quote (auth) for that.
        Route::get('swap/quote', [\App\Http\Controllers\Api\SwapQuoteController::class, 'estimate'])
            ->middleware('throttle:ref-data');

        // ── Quotes — public (guests and authenticated users) ──────────────────
        // No auth middleware, so the default guard sees no user. The controller
        // resolves an optional Bearer token via $request->user('sanctum'): the
        // User for a valid token, null for guests.
        Route::post('quotes', [QuoteController::class, 'store'])
            ->middleware(['jurisdiction', 'throttle:quotes']);

        Route::prefix('guest')->middleware('throttle:guest-exchange')->group(function () {
            // DEPRECATED legacy create (ID number + document). Canonical API: guest/orders below.
            Route::post('exchange', [GuestExchangeController::class, 'store'])
                ->middleware('guest.legacy.deprecated');
            Route::get('exchange/{reference}', [GuestExchangeController::class, 'show']);
            Route::post('exchange/{reference}/proof', [GuestExchangeController::class, 'uploadProof']);
        });

        // Guest LIVE orders (no account / no KYC). Authorised by the quote UUID
        // (create) and the per-order X-Guest-Token header (read / cancel).
        Route::prefix('guest/orders')->group(function () {
            Route::post('/', [\App\Http\Controllers\Api\Guest\GuestOrderController::class, 'store'])
                ->middleware(['jurisdiction', 'throttle:guest-order-create']);
            Route::get('{order}', [\App\Http\Controllers\Api\Guest\GuestOrderController::class, 'show'])
                ->middleware('throttle:guest-order-read');
            Route::post('{order}/cancel', [\App\Http\Controllers\Api\Guest\GuestOrderController::class, 'cancel'])
                ->middleware('throttle:guest-order-read');
        });

        // SSE stream — authenticated via short-lived stream token, NOT the Sanctum PAT
        // Must be outside auth:sanctum so the stream.token middleware handles auth instead
        Route::get('orders/{order}/stream', OrderStreamController::class)->middleware(['stream.token', 'throttle:sse']);

        // ── 2FA challenge resolution (unauthenticated — challenge token is the credential) ──
        Route::post('auth/2fa/verify',   [TwoFactorController::class, 'verify'])->middleware('throttle:2fa-verify');
        Route::post('auth/2fa/recovery', [TwoFactorController::class, 'recovery'])->middleware('throttle:2fa-verify');

        // Authenticated user
        Route::middleware('auth:sanctum')->group(function () {
            Route::post('auth/logout', [AuthController::class, 'logout']);
            Route::post('auth/email/send-verification', [AuthController::class, 'sendVerificationEmail']);

            // ── 2FA management (authenticated) ───────────────────────────────────
            Route::prefix('auth/2fa')->group(function () {
                Route::post('setup',                     [TwoFactorController::class, 'setup']);
                Route::post('enable',                    [TwoFactorController::class, 'enable']);
                Route::get('status',                     [TwoFactorController::class, 'status']);
                Route::post('disable',                   [TwoFactorController::class, 'disable']);
                Route::post('recovery-codes/regenerate', [TwoFactorController::class, 'regenerateRecoveryCodes']);
                Route::post('challenge',                 [TwoFactorController::class, 'challenge']);
            });

            Route::prefix('me')->group(function () {
                Route::get('/', [ProfileController::class, 'show']);
                Route::patch('/', [ProfileController::class, 'update']);
                Route::post('password', [ProfileController::class, 'changePassword']);
                Route::get('sessions', [ProfileController::class, 'sessions']);
                Route::delete('sessions/{session}', [ProfileController::class, 'revokeSession']);
                Route::post('2fa/enable', [ProfileController::class, 'enableTwoFactor']);
                Route::post('2fa/confirm', [ProfileController::class, 'confirmTwoFactor']);
                Route::post('2fa/disable', [ProfileController::class, 'disableTwoFactor']);
                Route::get('referrals', [\App\Http\Controllers\Api\ReferralController::class, 'index']);
            });

            Route::get('wallets', [WalletController::class, 'index']);
            Route::get('wallets/{currency}', [WalletController::class, 'show']);

            Route::get('exchange-requests', [ExchangeRequestController::class, 'index']);
            Route::post('exchange-requests', [ExchangeRequestController::class, 'store']);
            Route::get('exchange-requests/{exchangeRequest}', [ExchangeRequestController::class, 'show']);

            // ── Quotes ────────────────────────────────────────────────────────────
            Route::get('quotes', [QuoteController::class, 'index']);
            Route::get('quotes/{quote}', [QuoteController::class, 'show']);
            Route::post('quotes/{quote}/accept', [QuoteController::class, 'accept'])->middleware('jurisdiction');

            // ── M5 Swap Quote — authenticated (persists Quote, can be accepted) ──
            Route::post('swap/quote', [\App\Http\Controllers\Api\SwapQuoteController::class, 'store'])
            ->middleware(['jurisdiction', 'throttle:quotes', 'idempotency']);
            Route::get('swap/quote/{quote}', [\App\Http\Controllers\Api\SwapQuoteController::class, 'show']);

            // ── Orders ────────────────────────────────────────────────────────────
            Route::get('orders', [OrderController::class, 'index']);
            Route::post('orders', [OrderController::class, 'store'])->middleware(['jurisdiction', 'idempotency']);
            Route::get('orders/{order}', [OrderController::class, 'show']);
            Route::post('orders/{order}/cancel', [OrderController::class, 'cancel']);
            // Issue a 90s one-time stream token (Sanctum-authenticated)
            Route::post('orders/{order}/stream-token', \App\Http\Controllers\Api\OrderStreamTokenController::class)->middleware('throttle:sse');

            // ── Market Reviews (authenticated user review submission) ───────────────
            Route::post('market/exchangers/{identifier}/reviews', [MarketReviewController::class, 'store']);

            Route::prefix('kyc')->group(function () {
                Route::get('documents', [KycController::class, 'index']);
                Route::post('documents', [KycController::class, 'store']);
            });

            Route::prefix('support-tickets')->group(function () {
                Route::get('/', [SupportTicketController::class, 'index']);
                Route::post('/', [SupportTicketController::class, 'store']);
                Route::get('{supportTicket}', [SupportTicketController::class, 'show']);
                Route::post('{supportTicket}/messages', [SupportTicketController::class, 'addMessage']);
            });

            Route::prefix('notifications')->group(function () {
                Route::get('/', [NotificationController::class, 'index']);
                Route::post('read-all', [NotificationController::class, 'markAllRead']);
                Route::post('{notification}/read', [NotificationController::class, 'markRead']);
            });

            Route::prefix('subscription-orders')->group(function () {
                Route::get('/', [SubscriptionOrderController::class, 'index']);
                Route::post('/', [SubscriptionOrderController::class, 'store']);
                Route::get('{subscriptionOrder}', [SubscriptionOrderController::class, 'show']);
            });

            // ── Wallet Funding (Deposit) ──────────────────────────────────────────────
            Route::prefix('funding')->group(function () {
                Route::get('currencies', [WalletFundingController::class, 'getCurrencies']);
                Route::get('currencies/{currency}/addresses', [WalletFundingController::class, 'getWalletAddresses']);
                Route::post('deposit', [WalletFundingController::class, 'submitDeposit']);
                Route::get('deposits', [WalletFundingController::class, 'getDepositHistory']);
                Route::get('deposits/{depositRequest}', [WalletFundingController::class, 'getDepositDetails']);
            });

            // ── Wallet Withdrawal ─────────────────────────────────────────────────────
            Route::prefix('withdrawal')->group(function () {
                Route::get('currencies', [WalletWithdrawalController::class, 'getCurrencies']);
                Route::post('calculate-fee', [WalletWithdrawalController::class, 'calculateFee']);
                Route::post('withdraw', [WalletWithdrawalController::class, 'submitWithdrawal']);
                Route::get('withdrawals', [WalletWithdrawalController::class, 'getWithdrawalHistory']);
                Route::get('withdrawals/{withdrawRequest}', [WalletWithdrawalController::class, 'getWithdrawalDetails']);
            });
        });

        // Admin — OPTIONS preflight for file serve (must be outside auth middleware)
        Route::options('admin/files/{disk}/{path}', fn() => response('', 204))
            ->where('path', '.+');

        // Admin
        Route::prefix('admin')->middleware(['auth:sanctum', 'admin', 'throttle:admin'])->group(function () {
            Route::get('dashboard/stats', [DashboardController::class, 'stats']);
            Route::get('dashboard/rate-history', [DashboardController::class, 'rateHistory']);
            Route::get('dashboard/search', [DashboardController::class, 'search']);

            Route::get('users', [AdminUserController::class, 'index']);
            Route::get('users/{user}', [AdminUserController::class, 'show']);
            Route::post('users/{user}/suspend', [AdminUserController::class, 'suspend']);
            Route::post('users/{user}/ban', [AdminUserController::class, 'ban']);
            Route::post('users/{user}/activate', [AdminUserController::class, 'activate']);

            Route::apiResource('currencies', AdminCurrencyController::class);

            // Networks and asset-network configuration
            Route::apiResource('networks', AdminNetworkController::class);
            Route::get('asset-networks', [AdminNetworkController::class, 'assetNetworkIndex']);
            Route::post('asset-networks', [AdminNetworkController::class, 'assetNetworkStore']);
            Route::get('asset-networks/{assetNetwork}', [AdminNetworkController::class, 'assetNetworkShow']);
            Route::patch('asset-networks/{assetNetwork}', [AdminNetworkController::class, 'assetNetworkUpdate']);

            Route::get('exchange-requests', [AdminExchangeRequestController::class, 'index']);
            Route::get('exchange-requests/{exchangeRequest}', [AdminExchangeRequestController::class, 'show']);
            Route::post('exchange-requests/{exchangeRequest}/approve', [AdminExchangeRequestController::class, 'approve']);
            Route::post('exchange-requests/{exchangeRequest}/reject', [AdminExchangeRequestController::class, 'reject']);
            Route::post('exchange-requests/{exchangeRequest}/complete', [AdminExchangeRequestController::class, 'complete']);

            // ── Admin: Quotes ─────────────────────────────────────────────────────
            Route::get('quotes', [AdminQuoteController::class, 'index']);
            Route::get('quotes/{quote}', [AdminQuoteController::class, 'show']);
            Route::post('quotes/{quote}/cancel', [AdminQuoteController::class, 'cancel']);

            // ── Admin: Liquidity Providers ────────────────────────────────────────
            Route::get('liquidity-providers', [AdminLiquidityProviderController::class, 'index']);
            Route::post('liquidity-providers', [AdminLiquidityProviderController::class, 'store']);
            Route::post('liquidity-providers/reorder', [AdminLiquidityProviderController::class, 'reorder']);
            Route::get('liquidity-providers/{liquidityProvider}', [AdminLiquidityProviderController::class, 'show']);
            Route::patch('liquidity-providers/{liquidityProvider}', [AdminLiquidityProviderController::class, 'update']);
            Route::post('liquidity-providers/{liquidityProvider}/activate', [AdminLiquidityProviderController::class, 'activate']);
            Route::post('liquidity-providers/{liquidityProvider}/deactivate', [AdminLiquidityProviderController::class, 'deactivate']);
            Route::post('liquidity-providers/{liquidityProvider}/reset-circuit', [AdminLiquidityProviderController::class, 'resetCircuit']);
            Route::post('liquidity-providers/{liquidityProvider}/accounts', [AdminLiquidityProviderController::class, 'storeAccount']);
            Route::patch('liquidity-providers/{liquidityProvider}/accounts/{account}', [AdminLiquidityProviderController::class, 'updateAccount']);

            // ── Admin: Webhook Events ─────────────────────────────────────────────
            Route::get('webhook-events', [AdminWebhookEventController::class, 'index']);
            Route::get('webhook-events/{webhookEvent}', [AdminWebhookEventController::class, 'show']);
            Route::post('webhook-events/{webhookEvent}/retry', [AdminWebhookEventController::class, 'retry']);

            // ── Admin: Webhook Explorer (FE-M06 Section B — read-only explorer) ─
            // GET /api/v1/admin/webhook-explorer
            // Paginated, filterable view of webhook_events with processing_status columns.
            Route::get('webhook-explorer', [WebhookExplorerController::class, 'index'])
                ->middleware('can:view-webhooks');

            // ── Admin: Reconciliation ─────────────────────────────────────────────
            Route::prefix('reconciliation')->group(function () {
                Route::get('runs', [AdminReconciliationController::class, 'indexRuns']);
                Route::post('runs', [AdminReconciliationController::class, 'triggerRun']);
                Route::get('runs/{reconciliationRun}', [AdminReconciliationController::class, 'showRun']);
                Route::get('items', [AdminReconciliationController::class, 'indexItems']);
                Route::get('items/{reconciliationItem}', [AdminReconciliationController::class, 'showItem']);
                Route::post('items/{reconciliationItem}/resolve', [AdminReconciliationController::class, 'resolveItem']);
                Route::get('treasury', [AdminReconciliationController::class, 'treasury']);

                // M12 — Swap reconciliation cases
                Route::get('cases/summary', [AdminReconciliationCasesController::class, 'summary']);
                Route::get('cases', [AdminReconciliationCasesController::class, 'index']);
                Route::get('cases/{reconciliationCase}', [AdminReconciliationCasesController::class, 'show']);
                Route::post('cases/{reconciliationCase}/resolve', [AdminReconciliationCasesController::class, 'resolve']);
                Route::post('cases/{reconciliationCase}/escalate', [AdminReconciliationCasesController::class, 'escalate']);
                Route::post('cases/{reconciliationCase}/investigate', [AdminReconciliationCasesController::class, 'investigate']);
            });

            // ── Admin: Reconciliation (FE-M08 engine) ────────────────────────────────
            // Routes gated by feature flag — returns 503 when disabled.
            // FE-M09a: permission enforcement via can:view-reconciliation (read) and
            // can:resolve-reconciliation-case (write).
            Route::prefix('reconciliation-engine')->middleware('can:view-reconciliation')->group(function () {
                Route::get('runs', [M08ReconciliationController::class, 'index']);
                Route::get('runs/{id}', [M08ReconciliationController::class, 'show']);
                Route::get('runs/{id}/cases', [M08ReconciliationController::class, 'cases']);
                Route::get('cases/{caseId}', [M08ReconciliationController::class, 'showCase']);
                Route::patch('cases/{caseId}/status', [M08ReconciliationController::class, 'updateCaseStatus'])
                    ->middleware('can:resolve-reconciliation-case');
                Route::get('dashboard', [M08ReconciliationController::class, 'dashboard']);
            });

            // ── Admin: shadow risk monitoring (detect-only, read-mostly) ───────────
            // can:view-monitoring (read), can:resolve-monitoring-case (status PATCH).
            Route::prefix('monitoring')->middleware('can:view-monitoring')->group(function () {
                Route::get('evaluations', [\App\Http\Controllers\Admin\MonitoringController::class, 'evaluations']);
                Route::get('cases', [\App\Http\Controllers\Admin\MonitoringController::class, 'cases']);
                Route::get('cases/{id}', [\App\Http\Controllers\Admin\MonitoringController::class, 'showCase']);
                Route::patch('cases/{id}/status', [\App\Http\Controllers\Admin\MonitoringController::class, 'updateStatus'])
                    ->middleware('can:resolve-monitoring-case');
                Route::get('dashboard', [\App\Http\Controllers\Admin\MonitoringController::class, 'dashboard']);
            });

            // ── Admin: guest manual-review operator workflow (additive; 503 while the flag is off) ─────
            // Per-action permissions; separation of duties is enforced in the service layer. Guest endpoints are unchanged.
            Route::prefix('guest-manual-review')->middleware(\App\Http\Middleware\EnsureGuestManualReviewEnabled::class)->group(function () {
                $read = \App\Http\Controllers\Admin\GuestManualReviewCaseController::class;
                $act = \App\Http\Controllers\Admin\GuestManualReviewActionController::class;
                Route::get('cases', [$read, 'index'])->middleware('can:view-guest-manual-review');
                Route::get('cases/{id}', [$read, 'show'])->middleware('can:view-guest-manual-review');
                Route::get('dashboard', [$read, 'dashboard'])->middleware('can:view-guest-manual-review');
                Route::post('cases/{id}/assign', [$act, 'assign'])->middleware('can:review-guest-manual-review');
                Route::post('cases/{id}/review', [$act, 'review'])->middleware('can:review-guest-manual-review');
                Route::post('cases/{id}/escalate', [$act, 'escalate'])->middleware('can:escalate-guest-manual-review');
                Route::post('cases/{id}/compliance-decision', [$act, 'complianceDecision'])->middleware('can:decide-guest-compliance-hold');
                Route::post('cases/{id}/recommend-refund', [$act, 'recommendRefund'])->middleware('can:recommend-guest-refund');
                Route::post('cases/{id}/approve-refund', [$act, 'approveRefund'])->middleware('can:approve-guest-refund');
                Route::post('cases/{id}/reject-refund', [$act, 'rejectRefund'])->middleware('can:approve-guest-refund');
                Route::post('cases/{id}/record-refund', [$act, 'recordRefund'])->middleware('can:record-guest-refund');
                Route::post('cases/{id}/cancel', [$act, 'cancel'])->middleware('can:cancel-guest-manual-review-order');
                Route::post('cases/{id}/resolve', [$act, 'resolve'])->middleware('can:resolve-guest-manual-review');
            });

            // ── Admin: Compliance (KYC/AML) ───────────────────────────────────────
            Route::prefix('compliance')->group(function () {
                Route::get('jurisdiction-rules', [AdminComplianceController::class, 'indexRules']);
                Route::post('jurisdiction-rules', [AdminComplianceController::class, 'storeRule']);
                Route::patch('jurisdiction-rules/{jurisdictionRule}', [AdminComplianceController::class, 'updateRule']);
                Route::get('risk-cases', [AdminComplianceController::class, 'indexCases']);
                Route::get('risk-cases/{riskCase}', [AdminComplianceController::class, 'showCase']);
                Route::patch('risk-cases/{riskCase}', [AdminComplianceController::class, 'updateCase']);
                Route::get('screening-results', [AdminComplianceController::class, 'indexScreening']);
                Route::post('screen-user/{user}', [AdminComplianceController::class, 'screenUser']);
            });

            // ── Admin: Orders ─────────────────────────────────────────────────────
            Route::get('orders', [AdminOrderController::class, 'index']);
            Route::get('orders/{order}', [AdminOrderController::class, 'show']);
            Route::get('orders/{order}/swap-timeline', [AdminOrderController::class, 'swapTimeline']);
            Route::get('orders/{order}/execution', [AdminOrderController::class, 'execution']);
            Route::post('orders/{order}/clear-risk', [AdminOrderController::class, 'clearRisk']);
            Route::post('orders/{order}/refund', [AdminOrderController::class, 'refund']);
            Route::post('orders/{order}/mark-refunded', [AdminOrderController::class, 'markRefunded']);
            Route::post('orders/{order}/fail', [AdminOrderController::class, 'fail']);
            Route::post('orders/{order}/cancel', [AdminOrderController::class, 'cancel']);
            Route::post('orders/{order}/retry-payout', [AdminOrderController::class, 'retryPayout']);
            Route::post('orders/{order}/resume-from-hold', [AdminOrderController::class, 'resumeFromHold']);
            Route::post('orders/{order}/mark-payout-verified', [AdminOrderController::class, 'markPayoutVerified']);

            Route::get('wallets', [AdminWalletController::class, 'index']);
            Route::get('wallets/{wallet}', [AdminWalletController::class, 'show']);
            // Phase 2B-3: governed.can is a no-op unless fintech.governance.enforce is true.
            Route::post('wallets/{wallet}/freeze', [AdminWalletController::class, 'freeze'])->middleware('governed.can:freeze-wallet');
            Route::post('wallets/{wallet}/unfreeze', [AdminWalletController::class, 'unfreeze'])->middleware('governed.can:freeze-wallet');
            Route::post('wallets/{wallet}/adjust', [AdminWalletController::class, 'adjust'])->middleware('governed.can:adjust-wallet-balance');
            Route::get('users/{user}/wallets', [AdminWalletController::class, 'userWallets']);

            Route::apiResource('subscription-payment-methods', AdminSubscriptionPaymentMethodController::class)
                ->parameters(['subscription-payment-methods' => 'subscriptionPaymentMethod']);

            Route::get('kyc', [AdminKycController::class, 'index']);
            Route::get('kyc/guest-documents', [AdminKycController::class, 'guestDocuments']);
            Route::post('kyc/{kycDocument}/approve', [AdminKycController::class, 'approve']);
            Route::post('kyc/{kycDocument}/reject', [AdminKycController::class, 'reject']);

            Route::get('reports/summary', [ReportController::class, 'summary']);
            Route::get('reports/exchanges', [ReportController::class, 'exportExchanges']);

            Route::get('support-tickets', [AdminSupportTicketController::class, 'index']);
            Route::get('support-tickets/{supportTicket}', [AdminSupportTicketController::class, 'show']);
            Route::post('support-tickets/{supportTicket}/reply', [AdminSupportTicketController::class, 'reply']);
            Route::post('support-tickets/{supportTicket}/close', [AdminSupportTicketController::class, 'close']);

            Route::get('broadcasts', [BroadcastController::class, 'index']);
            Route::post('broadcasts', [BroadcastController::class, 'store']);

            Route::get('settings', [SettingController::class, 'index']);
            Route::patch('settings', [SettingController::class, 'update']);

            // ── Admin: Referrals ──────────────────────────────────────────────────
            Route::prefix('referrals')->group(function () {
                Route::get('stats', [\App\Http\Controllers\Api\Admin\ReferralController::class, 'stats']);
                Route::get('rewards', [\App\Http\Controllers\Api\Admin\ReferralController::class, 'rewards']);
                Route::get('settings', [\App\Http\Controllers\Api\Admin\ReferralController::class, 'getSettings']);
                Route::patch('settings', [\App\Http\Controllers\Api\Admin\ReferralController::class, 'updateSettings']);
                Route::post('manual-reward', [\App\Http\Controllers\Api\Admin\ReferralController::class, 'manualReward']);
                Route::post('rewards/{reward}/cancel', [\App\Http\Controllers\Api\Admin\ReferralController::class, 'cancelReward']);
            });

            Route::get('roles', [RoleController::class, 'roles']);
            Route::get('admins', [RoleController::class, 'admins']);
            Route::post('admins', [RoleController::class, 'storeAdmin']);

            Route::get('activity-logs', [ActivityLogController::class, 'index']);

            // ── Admin: Financial Audit Log (FE-M03, read-only) ───────────────────
            Route::get('audit-log', [\App\Http\Controllers\Api\Admin\FinancialAuditLogController::class, 'index'])
                ->middleware('can:view-audit-log');

            // ── Admin: Permission History (FE-M09a) ──────────────────────────────
            Route::get('permission-history', [\App\Http\Controllers\Admin\PermissionHistoryController::class, 'index'])
                ->middleware('can:view-permission-history');

            // ── Admin: Step-Up Authentication (FE-M09a) ──────────────────────────
            Route::prefix('step-up')->group(function () {
                Route::post('request', [\App\Http\Controllers\Admin\StepUpController::class, 'request']);
                Route::post('verify', [\App\Http\Controllers\Admin\StepUpController::class, 'verify']);
            });

            // ── Admin: Recovery Actions (M13) ─────────────────────────────────────
            Route::get('recovery-actions', [AdminRecoveryActionsController::class, 'index']);
            Route::post('recovery-actions', [AdminRecoveryActionsController::class, 'store']);
            Route::get('recovery-actions/{recoveryAction}', [AdminRecoveryActionsController::class, 'show']);
            Route::post('recovery-actions/{recoveryAction}/cancel', [AdminRecoveryActionsController::class, 'cancel']);

            // ── Admin: Exchange Pairs ─────────────────────────────────────────────
            Route::prefix('exchange-pairs')->group(function () {
                // Static / action routes must come BEFORE the {pair} wildcard
                Route::get('suggested', [\App\Http\Controllers\Api\Admin\ExchangePairController::class, 'suggested']);
                Route::post('sync',     [\App\Http\Controllers\Api\Admin\ExchangePairController::class, 'triggerSync']);

                // Collection
                Route::get('/',    [\App\Http\Controllers\Api\Admin\ExchangePairController::class, 'index']);
                Route::post('/',   [\App\Http\Controllers\Api\Admin\ExchangePairController::class, 'store']);

                // Single-pair resource
                Route::get('{pair}',    [\App\Http\Controllers\Api\Admin\ExchangePairController::class, 'show']);
                Route::patch('{pair}',  [\App\Http\Controllers\Api\Admin\ExchangePairController::class, 'update']);
                Route::delete('{pair}', [\App\Http\Controllers\Api\Admin\ExchangePairController::class, 'destroy']);

                // Toggles
                Route::post('{pair}/toggle-featured',  [\App\Http\Controllers\Api\Admin\ExchangePairController::class, 'toggleFeatured']);
                Route::post('{pair}/toggle-available', [\App\Http\Controllers\Api\Admin\ExchangePairController::class, 'toggleAvailable']);
            });

            Route::apiResource('subscription-services', AdminSubscriptionServiceController::class)
                ->parameters(['subscription-services' => 'subscriptionService']);
            Route::prefix('subscription-services/{subscriptionService}/plans')->group(function () {
                Route::post('/', [AdminSubscriptionPlanController::class, 'store']);
                Route::patch('{plan}', [AdminSubscriptionPlanController::class, 'update']);
                Route::delete('{plan}', [AdminSubscriptionPlanController::class, 'destroy']);
            });

            Route::prefix('subscription-orders')->group(function () {
                Route::get('/', [AdminSubscriptionOrderController::class, 'index']);
                Route::get('{subscriptionOrder}', [AdminSubscriptionOrderController::class, 'show']);
                Route::patch('{subscriptionOrder}/status', [AdminSubscriptionOrderController::class, 'updateStatus']);
            });

            Route::get('files/{disk}/{path}', [FileServeController::class, 'serve'])
                ->where('path', '.+');

            // ── Admin: Wallet Addresses (deposit addresses per currency) ──────────────
            Route::prefix('wallet-addresses')->group(function () {
                Route::get('/', [AdminWalletAddressController::class, 'index']);
                Route::post('/', [AdminWalletAddressController::class, 'store']);
                Route::get('{walletAddress}', [AdminWalletAddressController::class, 'show']);
                Route::patch('{walletAddress}', [AdminWalletAddressController::class, 'update']);
                Route::post('{walletAddress}/toggle-active', [AdminWalletAddressController::class, 'toggleActive']);
                Route::delete('{walletAddress}', [AdminWalletAddressController::class, 'destroy']);
            });

            // ── Admin: Deposit Requests ───────────────────────────────────────────────
            Route::prefix('deposit-requests')->group(function () {
                Route::get('/', [AdminDepositRequestController::class, 'index']);
                Route::get('statistics', [AdminDepositRequestController::class, 'statistics']);
                Route::get('{depositRequest}', [AdminDepositRequestController::class, 'show']);
                Route::post('{depositRequest}/confirm', [AdminDepositRequestController::class, 'confirm']);
                Route::post('{depositRequest}/reject', [AdminDepositRequestController::class, 'reject']);
                Route::post('bulk-action', [AdminDepositRequestController::class, 'bulkAction']);
            });

            // ── Admin: Withdraw Requests ──────────────────────────────────────────────
            Route::prefix('withdraw-requests')->group(function () {
                Route::get('/', [AdminWithdrawRequestController::class, 'index']);
                Route::get('statistics', [AdminWithdrawRequestController::class, 'statistics']);
                Route::get('{withdrawRequest}', [AdminWithdrawRequestController::class, 'show']);
                // Phase 2B-3: governed.can is a no-op unless fintech.governance.enforce is true. Bulk checks the
                // permission inside the controller (it depends on the body action) with the same implementation.
                Route::post('{withdrawRequest}/approve', [AdminWithdrawRequestController::class, 'approve'])->middleware('governed.can:approve-withdrawal');
                Route::post('{withdrawRequest}/mark-processing', [AdminWithdrawRequestController::class, 'markProcessing'])->middleware('governed.can:approve-withdrawal');
                Route::post('{withdrawRequest}/complete', [AdminWithdrawRequestController::class, 'complete'])->middleware('governed.can:approve-withdrawal');
                Route::post('{withdrawRequest}/reject', [AdminWithdrawRequestController::class, 'reject'])->middleware('governed.can:reject-withdrawal');
                Route::post('bulk-action', [AdminWithdrawRequestController::class, 'bulkAction']);
            });

            // ── FE-M09b: Maker-Checker Approval Requests ─────────────────────────────
            Route::prefix('approval-requests')->group(function () {
                Route::get('/', [\App\Http\Controllers\Admin\ApprovalRequestController::class, 'index'])->middleware('can:view-maker-checker');
                Route::get('{id}', [\App\Http\Controllers\Admin\ApprovalRequestController::class, 'show'])->middleware('can:view-maker-checker');
                Route::post('/', [\App\Http\Controllers\Admin\ApprovalRequestController::class, 'store'])->middleware('can:approve-maker-checker');
                Route::post('{id}/approve', [\App\Http\Controllers\Admin\ApprovalRequestController::class, 'approve'])->middleware('can:approve-maker-checker');
                Route::post('{id}/reject', [\App\Http\Controllers\Admin\ApprovalRequestController::class, 'reject'])->middleware('can:approve-maker-checker');
                Route::post('{id}/escalate', [\App\Http\Controllers\Admin\ApprovalRequestController::class, 'escalate'])->middleware('can:approve-maker-checker');
                Route::post('{id}/emergency-override', [\App\Http\Controllers\Admin\ApprovalRequestController::class, 'emergencyOverride'])->middleware('can:emergency-override');
            });

            // ── Phase 2: maker-checker manual release of stranded withdrawal holds ───
            Route::prefix('wallet-holds/release-requests')->middleware('can:release-wallet-hold')->group(function () {
                Route::post('/', [\App\Http\Controllers\Admin\WalletHoldReleaseController::class, 'store']);
                Route::post('{id}/approve', [\App\Http\Controllers\Admin\WalletHoldReleaseController::class, 'approve']);
                Route::post('{id}/reject', [\App\Http\Controllers\Admin\WalletHoldReleaseController::class, 'reject']);
            });

            // ── Phase 2B-1 (O4): maker-checker repair of an approved withdrawal with an active hold ───
            Route::prefix('wallet-holds/repair-requests')->middleware('can:repair-wallet-hold')->group(function () {
                Route::post('/', [\App\Http\Controllers\Admin\WalletHoldRepairController::class, 'store']);
                Route::post('{id}/approve', [\App\Http\Controllers\Admin\WalletHoldRepairController::class, 'approve']);
                Route::post('{id}/reject', [\App\Http\Controllers\Admin\WalletHoldRepairController::class, 'reject']);
            });

            // ── FE-M09b: User Governance (role/permission revocation) ────────────────
            Route::prefix('users')->group(function () {
                Route::post('{user}/revoke-role', [\App\Http\Controllers\Admin\UserGovernanceController::class, 'revokeRole'])->middleware('can:manage-roles');
                Route::post('{user}/revoke-permission', [\App\Http\Controllers\Admin\UserGovernanceController::class, 'revokePermission'])->middleware('can:manage-permissions');
            });

            // ── FE-M10: Finance dashboard ─────────────────────────────────────────
            Route::get('finance/summary', [\App\Http\Controllers\Admin\FinanceDashboardController::class, 'summary']);

            // ── FE-M10: Ledger browser ────────────────────────────────────────────
            Route::prefix('ledger')->group(function () {
                Route::get('accounts', [\App\Http\Controllers\Admin\LedgerBrowseController::class, 'accounts']);
                Route::get('accounts/{id}', [\App\Http\Controllers\Admin\LedgerBrowseController::class, 'accountShow']);
                Route::get('journals', [\App\Http\Controllers\Admin\LedgerBrowseController::class, 'journals']);
                Route::get('journals/{id}', [\App\Http\Controllers\Admin\LedgerBrowseController::class, 'journalShow']);
                Route::get('trial-balance', [\App\Http\Controllers\Admin\LedgerBrowseController::class, 'trialBalance']);
            });

            // ── FE-M10: Wallet holds and transactions sub-routes ──────────────────
            Route::get('wallets/{wallet}/holds', [\App\Http\Controllers\Admin\WalletHoldsController::class, 'holds']);
            Route::get('wallets/{wallet}/transactions', [\App\Http\Controllers\Admin\WalletHoldsController::class, 'transactions']);

            // ── FE-M10: Governance summary ────────────────────────────────────────
            Route::get('governance/summary', [\App\Http\Controllers\Admin\GovernanceSummaryController::class, 'summary']);
        });
    });
});

use App\Http\Controllers\Api\Internal\InternalInvestigationController;

Route::prefix('internal/investigation/v1')
    ->middleware(['throttle:api', 'auth.internal'])
    ->group(function () {
        Route::get('users/{id}/profile',              [InternalInvestigationController::class, 'userProfile']);
        Route::get('users/{id}/activity',             [InternalInvestigationController::class, 'userActivity']);
        Route::get('users/{id}/risk-summary',         [InternalInvestigationController::class, 'userRiskSummary']);
        Route::get('users/{id}/orders',               [InternalInvestigationController::class, 'userOrders']);
        Route::get('users/{id}/wallets',              [InternalInvestigationController::class, 'userWallets']);
        Route::get('users/{id}/ledger',               [InternalInvestigationController::class, 'userLedger']);
        Route::get('users/{id}/compliance',           [InternalInvestigationController::class, 'userCompliance']);
        Route::get('orders/{uuid}',                   [InternalInvestigationController::class, 'orderDetail']);
        Route::get('orders/{uuid}/timeline',          [InternalInvestigationController::class, 'orderTimeline']);
        Route::get('orders/{uuid}/blockchain',        [InternalInvestigationController::class, 'orderBlockchain']);
        Route::get('orders/{uuid}/provider',          [InternalInvestigationController::class, 'orderProvider']);
        Route::get('orders/{uuid}/ledger',            [InternalInvestigationController::class, 'orderLedger']);
        Route::get('orders/{uuid}/reconciliation',    [InternalInvestigationController::class, 'orderReconciliation']);
        Route::get('ledger/journal/{uuid}',           [InternalInvestigationController::class, 'journalEntry']);
        Route::get('deposits/{id}',                   [InternalInvestigationController::class, 'depositDetail']);
        Route::get('withdrawals/{id}',                [InternalInvestigationController::class, 'withdrawalDetail']);
        Route::get('blockchain/deposits/{id}',        [InternalInvestigationController::class, 'blockchainDepositDetail']);
        Route::get('risk-cases/{uuid}',               [InternalInvestigationController::class, 'riskCaseDetail']);
        Route::get('providers/{identifier}',          [InternalInvestigationController::class, 'providerDetail']);
        Route::get('providers/{identifier}/executions', [InternalInvestigationController::class, 'providerExecutions']);
    });

// ── FE-M11.1: AGIO investigation read-only API (explicit allow-list, GET only) ───────────────
// Order: flag gate (503 while fintech.investigation.enabled=false), throttle, Sanctum auth, the
// service:investigation:read ability, then the strict service-identity check. Every request under
// this prefix is audited by the global AuditInvestigationRequest middleware.
// Guest Exchange records are excluded by each endpoint. Exposing them would REQUIRE EXPLICIT OWNER AUTHORIZATION.
Route::prefix('internal/investigation/v1')
    ->middleware([
        'investigation.enabled',
        'throttle:investigation',
        'auth:sanctum',
        'abilities:service:investigation:read',
        'investigation.identity',
    ])
    ->name('investigation.')
    ->group(function () {
        $routes = [
            ['ledger/journals',          'ledger-journals',      \App\Http\Controllers\Api\Internal\Investigation\LedgerJournalController::class],
            ['wallet-movements',         'wallet-movements',     \App\Http\Controllers\Api\Internal\Investigation\WalletMovementController::class],
            ['wallet-holds',             'wallet-holds',         \App\Http\Controllers\Api\Internal\Investigation\WalletHoldController::class],
            ['workflows',                'workflows',            \App\Http\Controllers\Api\Internal\Investigation\WorkflowController::class],
            ['webhook-evidence',         'webhook-evidence',     \App\Http\Controllers\Api\Internal\Investigation\WebhookEvidenceController::class],
            ['provider-records',         'provider-records',     \App\Http\Controllers\Api\Internal\Investigation\ProviderRecordController::class],
            ['reconciliation/runs',      'reconciliation-runs',  \App\Http\Controllers\Api\Internal\Investigation\ReconciliationRunController::class],
            ['reconciliation/cases',     'reconciliation-cases', \App\Http\Controllers\Api\Internal\Investigation\ReconciliationCaseController::class],
            ['audit-events',             'audit-events',         \App\Http\Controllers\Api\Internal\Investigation\AuditEventController::class],
            ['approval-events',          'approval-events',      \App\Http\Controllers\Api\Internal\Investigation\ApprovalEventController::class],
            ['permission-changes',       'permission-changes',   \App\Http\Controllers\Api\Internal\Investigation\PermissionChangeController::class],
            ['outbox-events',            'outbox-events',        \App\Http\Controllers\Api\Internal\Investigation\OutboxEventController::class],
        ];

        foreach ($routes as [$path, $name, $controller]) {
            Route::get($path, [$controller, 'index'])->name($name . '.index');
            Route::get($path . '/{id}', [$controller, 'show'])->name($name . '.show');
        }
    });
