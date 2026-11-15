<?php

namespace App\Http\Controllers\Api\Internal;

use App\Http\Controllers\Controller;
use App\Http\Resources\Internal\InternalOrderResource;
use App\Http\Resources\Internal\InternalUserProfileResource;
use App\Models\BlockchainDeposit;
use App\Models\BlockchainPayout;
use App\Models\DepositRequest;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\LiquidityProvider;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\ProviderExecution;
use App\Models\ReconciliationCase;
use App\Models\RecoveryAction;
use App\Models\RiskCase;
use App\Models\ScreeningResult;
use App\Models\User;
use App\Models\UserSession;
use App\Models\Wallet;
use App\Models\WithdrawRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Activitylog\Models\Activity;

class InternalInvestigationController extends Controller
{
    // ── UUID validation helper ────────────────────────────────────────────────

    /**
     * Return a 404 response when $uuid is not a valid UUID string.
     * PostgreSQL throws a 22P02 (invalid_text_representation) error when a
     * malformed string is cast to the uuid type, which Laravel surfaces as a
     * 500. Guard all uuid WHERE-clauses with this check instead.
     */
    private function invalidUuid(string $uuid): bool
    {
        return ! preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
            $uuid
        );
    }

    // ── Account intelligence ──────────────────────────────────────────────────

    public function userProfile(int $id): JsonResponse
    {
        $user = User::findOrFail($id);
        return response()->json(new InternalUserProfileResource($user));
    }

    public function userActivity(int $id): JsonResponse
    {
        User::findOrFail($id);

        $userSessions = UserSession::where('user_id', $id)
            ->orderByDesc('created_at')
            ->limit(50)
            ->get(['ip_address', 'device', 'created_at', 'revoked_at']);

        $activityLog = Activity::where('causer_type', 'App\\Models\\User')
            ->where('causer_id', $id)
            ->orderByDesc('created_at')
            ->limit(100)
            ->get(['log_name', 'description', 'subject_type', 'subject_id', 'properties', 'created_at']);

        $loginAttempts = \App\Models\LoginAttempt::where('email', function ($q) use ($id) {
            $q->select('email')->from('users')->where('id', $id);
        })->orderByDesc('attempted_at')->limit(100)->get(['ip_address', 'user_agent', 'failure_reason', 'attempted_at']);

        return response()->json([
            'user_sessions'  => $userSessions,
            'activity_log'   => $activityLog,
            'login_attempts' => $loginAttempts,
        ]);
    }

    public function userRiskSummary(int $id): JsonResponse
    {
        User::findOrFail($id);

        $riskCases = RiskCase::where('user_id', $id)
            ->orderByDesc('created_at')
            ->get();

        $screeningResults = ScreeningResult::where('subject_type', 'user')
            ->where('subject_id', $id)
            ->orderByDesc('screened_at')
            ->get();

        $flaggedOrders = Order::where('user_id', $id)
            ->where('risk_status', '!=', 'pending')
            ->orderByDesc('created_at')
            ->get(['id', 'uuid', 'status', 'risk_status', 'sell_amount', 'buy_amount', 'created_at']);

        return response()->json([
            'risk_cases'        => $riskCases,
            'screening_results' => $screeningResults,
            'flagged_orders'    => $flaggedOrders,
        ]);
    }

    // ── Transaction evidence ──────────────────────────────────────────────────

    public function orderDetail(string $uuid): JsonResponse
    {
        if ($this->invalidUuid($uuid)) {
            return response()->json(['code' => 'NOT_FOUND', 'message' => 'Order not found.'], 404);
        }

        $order = Order::where('uuid', $uuid)
            ->with(['sellCurrency', 'buyCurrency', 'sellNetwork', 'buyNetwork', 'quote'])
            ->firstOrFail();

        return response()->json(new InternalOrderResource($order));
    }

    public function orderTimeline(string $uuid): JsonResponse
    {
        if ($this->invalidUuid($uuid)) {
            return response()->json(['code' => 'NOT_FOUND', 'message' => 'Order not found.'], 404);
        }

        $order = Order::where('uuid', $uuid)->firstOrFail();

        $events = OrderEvent::where('order_id', $order->id)
            ->orderBy('created_at')
            ->get(['id', 'from_status', 'to_status', 'actor_type', 'actor_id', 'reason', 'metadata', 'created_at']);

        return response()->json(['order_events' => $events]);
    }

    public function orderBlockchain(string $uuid): JsonResponse
    {
        if ($this->invalidUuid($uuid)) {
            return response()->json(['code' => 'NOT_FOUND', 'message' => 'Order not found.'], 404);
        }

        $order = Order::where('uuid', $uuid)->firstOrFail();

        $deposits = BlockchainDeposit::where('order_id', $order->id)
            ->orderByDesc('detected_at')
            ->get();

        $payouts = BlockchainPayout::where('order_id', $order->id)
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'blockchain_deposits' => $deposits,
            'blockchain_payouts'  => $payouts,
        ]);
    }

    public function orderProvider(string $uuid): JsonResponse
    {
        if ($this->invalidUuid($uuid)) {
            return response()->json(['code' => 'NOT_FOUND', 'message' => 'Order not found.'], 404);
        }

        $order = Order::where('uuid', $uuid)->firstOrFail();

        $executions = ProviderExecution::where('order_id', $order->id)
            ->orderByDesc('created_at')
            ->get();

        $providerQuotes = \App\Models\ProviderQuote::where('quote_id', $order->quote_id ?? 0)
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'provider_executions' => $executions,
            'provider_quotes'     => $providerQuotes,
        ]);
    }

    public function orderLedger(string $uuid): JsonResponse
    {
        if ($this->invalidUuid($uuid)) {
            return response()->json(['code' => 'NOT_FOUND', 'message' => 'Order not found.'], 404);
        }

        $order = Order::where('uuid', $uuid)->firstOrFail();

        $entries = JournalEntry::where('reference_type', 'order')
            ->where('reference_id', $order->id)
            ->with('postings')
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['journal_entries' => $entries]);
    }

    public function userOrders(int $id, Request $request): JsonResponse
    {
        User::findOrFail($id);

        $query = Order::where('user_id', $id)
            ->with(['sellCurrency', 'buyCurrency']);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($dateFrom = $request->query('date_from')) {
            $query->whereDate('created_at', '>=', $dateFrom);
        }

        if ($dateTo = $request->query('date_to')) {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        if ($currency = $request->query('currency')) {
            $query->whereHas('sellCurrency', fn ($q) => $q->where('code', strtoupper($currency)));
        }

        $orders = $query->orderByDesc('created_at')->paginate(20);

        return response()->json(InternalOrderResource::collection($orders)->response()->getData(true));
    }

    // ── Financial verification ────────────────────────────────────────────────

    public function userWallets(int $id): JsonResponse
    {
        User::findOrFail($id);

        $wallets = Wallet::where('user_id', $id)
            ->with('currency')
            ->get();

        return response()->json(['wallets' => $wallets]);
    }

    public function userLedger(int $id): JsonResponse
    {
        User::findOrFail($id);

        $accounts = LedgerAccount::where('owner_type', 'App\\Models\\User')
            ->where('owner_id', $id)
            ->get();

        return response()->json(['ledger_accounts' => $accounts]);
    }

    public function journalEntry(string $uuid): JsonResponse
    {
        if ($this->invalidUuid($uuid)) {
            return response()->json(['code' => 'NOT_FOUND', 'message' => 'Journal entry not found.'], 404);
        }

        $entry = JournalEntry::where('uuid', $uuid)
            ->with('postings')
            ->firstOrFail();

        return response()->json(['journal_entry' => $entry]);
    }

    // ── Deposits & withdrawals ────────────────────────────────────────────────

    public function depositDetail(int $id): JsonResponse
    {
        $deposit = DepositRequest::findOrFail($id)
            ->load(['user:id,email', 'currency:id,code']);

        return response()->json(['deposit' => $deposit]);
    }

    public function withdrawalDetail(int $id): JsonResponse
    {
        $withdrawal = WithdrawRequest::findOrFail($id)
            ->load(['user:id,email', 'currency:id,code']);

        return response()->json(['withdrawal' => $withdrawal]);
    }

    public function blockchainDepositDetail(int $id): JsonResponse
    {
        $deposit = BlockchainDeposit::findOrFail($id)
            ->load('order');

        return response()->json(['blockchain_deposit' => $deposit]);
    }

    // ── Compliance & risk ─────────────────────────────────────────────────────

    public function riskCaseDetail(string $uuid): JsonResponse
    {
        if ($this->invalidUuid($uuid)) {
            return response()->json(['code' => 'NOT_FOUND', 'message' => 'Risk case not found.'], 404);
        }

        $case = RiskCase::where('uuid', $uuid)
            ->with(['screeningResults'])
            ->firstOrFail();

        return response()->json(['risk_case' => $case]);
    }

    public function userCompliance(int $id): JsonResponse
    {
        User::findOrFail($id);

        $riskCases = RiskCase::where('user_id', $id)
            ->orderByDesc('created_at')
            ->get();

        $screeningResults = ScreeningResult::where('subject_type', 'user')
            ->where('subject_id', $id)
            ->orderByDesc('screened_at')
            ->get();

        return response()->json([
            'risk_cases'        => $riskCases,
            'screening_results' => $screeningResults,
        ]);
    }

    public function orderReconciliation(string $uuid): JsonResponse
    {
        if ($this->invalidUuid($uuid)) {
            return response()->json(['code' => 'NOT_FOUND', 'message' => 'Order not found.'], 404);
        }

        $order = Order::where('uuid', $uuid)->firstOrFail();

        $cases = ReconciliationCase::where('order_id', $order->id)
            ->orderByDesc('created_at')
            ->get();

        $caseIds = $cases->pluck('id');
        $recoveryActions = \App\Models\RecoveryAction::whereIn('reconciliation_case_id', $caseIds)
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'reconciliation_cases' => $cases,
            'recovery_actions'     => $recoveryActions,
        ]);
    }

    // ── Provider intelligence ─────────────────────────────────────────────────

    public function providerDetail(string $identifier): JsonResponse
    {
        $provider = LiquidityProvider::where('identifier', $identifier)
            ->firstOrFail();

        return response()->json([
            'provider' => [
                'identifier'   => $provider->identifier,
                'name'         => $provider->name,
                'status'       => $provider->status,
                'circuit_open' => $provider->circuit_open,
                'degraded'     => $provider->degraded,
                'risk_rating'  => $provider->risk_rating,
                'on_time_rate' => (string) $provider->on_time_rate,
            ],
        ]);
    }

    public function providerExecutions(string $identifier, Request $request): JsonResponse
    {
        $provider = LiquidityProvider::where('identifier', $identifier)->firstOrFail();

        $query = ProviderExecution::where('provider_id', $provider->id);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($dateFrom = $request->query('date_from')) {
            $query->whereDate('created_at', '>=', $dateFrom);
        }

        if ($dateTo = $request->query('date_to')) {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        $executions = $query->orderByDesc('created_at')->paginate(20);

        return response()->json([
            'provider'   => $provider->identifier,
            'executions' => $executions,
        ]);
    }
}
