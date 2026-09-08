<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ExchangePairRequest;
use App\Jobs\SyncExchangePairs;
use App\Models\Currency;
use App\Models\ExchangePair;
use App\Services\CacheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Admin — Exchange Pair Management
 *
 * Provides full CRUD for exchange pairs plus helpers:
 *   GET    /admin/exchange-pairs              — paginated list (filterable)
 *   POST   /admin/exchange-pairs              — create a manual pair
 *   GET    /admin/exchange-pairs/{pair}       — show a single pair
 *   PATCH  /admin/exchange-pairs/{pair}       — update fields (direction is immutable)
 *   DELETE /admin/exchange-pairs/{pair}       — soft-remove (sets is_available=false) or hard-delete
 *   POST   /admin/exchange-pairs/{pair}/toggle-featured   — flip is_featured
 *   POST   /admin/exchange-pairs/{pair}/toggle-available  — flip is_available (sets admin_override)
 *   POST   /admin/exchange-pairs/sync         — dispatch SyncExchangePairs job
 *   GET    /admin/exchange-pairs/suggested    — curated popular ChangeNOW pairs for quick-add
 */
class ExchangePairController extends Controller
{
    // ── List ──────────────────────────────────────────────────────────────────

    /**
     * GET /admin/exchange-pairs
     *
     * Query params:
     *   available  bool  — filter by is_available
     *   featured   bool  — filter by is_featured
     *   manual     bool  — filter by is_manual
     *   override   bool  — filter by admin_override
     *   sell       string — substring match on sell currency code
     *   buy        string — substring match on buy currency code
     *   per_page   int   — items per page (default 50, max 200)
     */
    public function index(Request $request): JsonResponse
    {
        $query = ExchangePair::with(['sellCurrency', 'buyCurrency']);

        if ($request->filled('available')) {
            $query->where('is_available', filter_var($request->available, FILTER_VALIDATE_BOOLEAN));
        }
        if ($request->filled('featured')) {
            $query->where('is_featured', filter_var($request->featured, FILTER_VALIDATE_BOOLEAN));
        }
        if ($request->filled('manual')) {
            $query->where('is_manual', filter_var($request->manual, FILTER_VALIDATE_BOOLEAN));
        }
        if ($request->filled('override')) {
            $query->where('admin_override', filter_var($request->override, FILTER_VALIDATE_BOOLEAN));
        }
        if ($request->filled('sell')) {
            $query->whereHas('sellCurrency', fn($q) =>
                $q->where('code', 'like', '%' . $request->sell . '%')
            );
        }
        if ($request->filled('buy')) {
            $query->whereHas('buyCurrency', fn($q) =>
                $q->where('code', 'like', '%' . $request->buy . '%')
            );
        }

        $perPage = min((int) $request->input('per_page', 50), 200);

        $pairs = $query
            ->orderByDesc('is_featured')
            ->orderByDesc('is_manual')
            ->orderByDesc('popularity_score')
            ->paginate($perPage);

        return response()->json($pairs);
    }

    // ── Create ────────────────────────────────────────────────────────────────

    /**
     * POST /admin/exchange-pairs
     *
     * Creates a manual pair. Manual pairs are never overwritten by the sync job
     * (is_manual=true implies admin_override=true for sync purposes).
     *
     * Body:
     *   sell_currency_id   int  required
     *   buy_currency_id    int  required
     *   is_available       bool default true
     *   is_featured        bool default false
     *   admin_override     bool default true  (recommended — keeps sync job from flipping availability)
     *   estimated_rate     numeric nullable
     *   providers_supporting  array nullable
     *   notes              string nullable
     */
    public function store(ExchangePairRequest $request): JsonResponse
    {
        $data = $request->validated();

        // Manual pairs are always admin-owned
        $data['is_manual']      = true;
        $data['is_available']   = $data['is_available']   ?? true;
        $data['is_featured']    = $data['is_featured']    ?? false;
        $data['admin_override'] = $data['admin_override'] ?? true;

        $pair = ExchangePair::create($data);

        CacheService::flushPopularPairs();
        Log::info("Admin created manual exchange pair #{$pair->id}: " .
            "{$pair->sellCurrency->code} → {$pair->buyCurrency->code}",
            ['user_id' => $request->user()?->id]
        );

        return response()->json(
            ['data' => $pair->load(['sellCurrency', 'buyCurrency'])],
            201
        );
    }

    // ── Show ──────────────────────────────────────────────────────────────────

    /**
     * GET /admin/exchange-pairs/{pair}
     */
    public function show(ExchangePair $pair): JsonResponse
    {
        return response()->json([
            'data' => $pair->load(['sellCurrency', 'buyCurrency']),
        ]);
    }

    // ── Update ────────────────────────────────────────────────────────────────

    /**
     * PATCH /admin/exchange-pairs/{pair}
     *
     * Updates any field except sell_currency_id / buy_currency_id (direction is immutable).
     * If is_available is changed, admin_override is automatically set to true so the
     * sync job won't flip it back.
     */
    public function update(ExchangePairRequest $request, ExchangePair $pair): JsonResponse
    {
        $data = $request->validated();

        // Auto-enable admin_override whenever availability is manually set
        if (array_key_exists('is_available', $data)) {
            $data['admin_override'] = true;
        }

        $pair->update($data);

        CacheService::flushPopularPairs();
        Log::info("Admin updated exchange pair #{$pair->id}", [
            'user_id' => $request->user()?->id,
            'changes' => $data,
        ]);

        return response()->json([
            'data' => $pair->fresh(['sellCurrency', 'buyCurrency']),
        ]);
    }

    // ── Delete ────────────────────────────────────────────────────────────────

    /**
     * DELETE /admin/exchange-pairs/{pair}
     *
     * Query param:
     *   hard=1  — permanently delete the row (default: soft-disable, is_available=false)
     *
     * Soft disable is the safe default: it preserves order history references.
     * Hard delete removes the row entirely — use only when no orders reference this pair.
     */
    public function destroy(Request $request, ExchangePair $pair): JsonResponse
    {
        // Eager-load currencies upfront — route model binding does not load relations.
        // Without this, $pair->sellCurrency and $pair->buyCurrency each fire a lazy query.
        $pair->loadMissing(['sellCurrency', 'buyCurrency']);

        $sellCode = $pair->sellCurrency->code ?? '?';
        $buyCode  = $pair->buyCurrency->code  ?? '?';

        if ($request->boolean('hard')) {
            $pair->delete();
            CacheService::flushPopularPairs();
            Log::info("Admin hard-deleted exchange pair: {$sellCode} → {$buyCode}", [
                'user_id' => $request->user()?->id,
            ]);
            return response()->json(['message' => "Pair {$sellCode} → {$buyCode} permanently deleted."]);
        }

        // Soft disable — keep the row, mark unavailable
        $pair->update([
            'is_available'   => false,
            'admin_override' => true,
            'is_featured'    => false,
        ]);

        CacheService::flushPopularPairs();
        Log::info("Admin disabled exchange pair #{$pair->id}: {$sellCode} → {$buyCode}", [
            'user_id' => $request->user()?->id,
        ]);

        return response()->json([
            'message' => "Pair {$sellCode} → {$buyCode} disabled. Use ?hard=1 to permanently delete.",
            'data'    => $pair->fresh(['sellCurrency', 'buyCurrency']),
        ]);
    }

    // ── Toggles ───────────────────────────────────────────────────────────────

    /**
     * POST /admin/exchange-pairs/{pair}/toggle-featured
     *
     * Flips is_featured. No override flag needed — featured is always admin-controlled.
     */
    public function toggleFeatured(ExchangePair $pair): JsonResponse
    {
        $pair->update(['is_featured' => ! $pair->is_featured]);
        CacheService::flushPopularPairs();

        return response()->json([
            'data' => ['id' => $pair->id, 'is_featured' => $pair->is_featured],
        ]);
    }

    /**
     * POST /admin/exchange-pairs/{pair}/toggle-available
     *
     * Flips is_available AND locks admin_override=true so the sync job won't
     * revert the change on its next run.
     *
     * To re-hand control back to the sync job, set admin_override=false via PATCH.
     */
    public function toggleAvailable(ExchangePair $pair): JsonResponse
    {
        $pair->update([
            'is_available'   => ! $pair->is_available,
            'admin_override' => true,
            'last_available_at' => (! $pair->is_available) ? now() : $pair->last_available_at,
        ]);

        CacheService::flushPopularPairs();

        return response()->json([
            'data' => [
                'id'             => $pair->id,
                'is_available'   => $pair->is_available,
                'admin_override' => $pair->admin_override,
            ],
        ]);
    }

    // ── Sync ──────────────────────────────────────────────────────────────────

    /**
     * POST /admin/exchange-pairs/sync
     *
     * Dispatches the SyncExchangePairs background job.
     * Manual / admin-override pairs will NOT have their is_available touched.
     */
    public function triggerSync(): JsonResponse
    {
        dispatch(new SyncExchangePairs());

        return response()->json(['message' => 'Pair sync job dispatched.']);
    }

    // ── Suggested pairs ───────────────────────────────────────────────────────

    /**
     * GET /admin/exchange-pairs/suggested
     *
     * Returns a curated list of popular ChangeNOW pairs (BTC as sell-side) for
     * quick-add in the admin panel. Each entry includes the ChangeNOW ticker
     * codes and whether a matching Currency record already exists in this platform.
     *
     * The list is the canonical set confirmed to work with the ChangeNOW API,
     * as validated in production (BTC → USDT multi-chain, ETH, TRX, Lightning, etc.).
     *
     * Response shape per item:
     * {
     *   "label":            "BTC → USDT (TRC-20)",
     *   "sell_code":        "BTC",
     *   "buy_code":         "USDT-TRC20",
     *   "changenow_ticker": "usdttrc20",
     *   "sell_currency":    { id, code, name } | null,
     *   "buy_currency":     { id, code, name } | null,
     *   "pair_exists":      true | false,
     *   "pair_id":          int | null
     * }
     */
    public function suggested(): JsonResponse
    {
        $suggestions = $this->suggestedPairs();

        // Resolve sell currencies (mostly BTC — cache the lookup)
        $allCodes = collect($suggestions)
            ->flatMap(fn($s) => [$s['sell_code'], $s['buy_code']])
            ->unique()
            ->values();

        $currencies = Currency::whereIn('code', $allCodes)
            ->get(['id', 'code', 'name'])
            ->keyBy('code');

        // Existing pair rows — keyed by "sellId_buyId"
        $sellIds = $currencies->filter(fn($c, $code) =>
            collect($suggestions)->contains('sell_code', $code)
        )->pluck('id');

        $buyIds = $currencies->filter(fn($c, $code) =>
            collect($suggestions)->contains('buy_code', $code)
        )->pluck('id');

        $existingPairs = ExchangePair::whereIn('sell_currency_id', $sellIds)
            ->whereIn('buy_currency_id', $buyIds)
            ->get(['id', 'sell_currency_id', 'buy_currency_id', 'is_available', 'is_manual', 'admin_override'])
            ->keyBy(fn($p) => "{$p->sell_currency_id}_{$p->buy_currency_id}");

        $result = collect($suggestions)->map(function (array $s) use ($currencies, $existingPairs) {
            $sell = $currencies->get($s['sell_code']);
            $buy  = $currencies->get($s['buy_code']);

            $pairKey   = $sell && $buy ? "{$sell->id}_{$buy->id}" : null;
            $pairModel = $pairKey ? $existingPairs->get($pairKey) : null;

            return [
                'label'            => $s['label'],
                'sell_code'        => $s['sell_code'],
                'buy_code'         => $s['buy_code'],
                'changenow_ticker' => $s['changenow_ticker'],
                'sell_currency'    => $sell ? $sell->only(['id', 'code', 'name']) : null,
                'buy_currency'     => $buy  ? $buy->only(['id', 'code', 'name'])  : null,
                'pair_exists'      => $pairModel !== null,
                'pair_id'          => $pairModel?->id,
                'pair_available'   => $pairModel?->is_available,
            ];
        });

        return response()->json(['data' => $result]);
    }

    // ── Private: curated pairs list ───────────────────────────────────────────

    /**
     * Canonical list of ChangeNOW-validated popular BTC→X pairs.
     *
     * sell_code / buy_code must match the currency `code` column exactly as
     * stored by the SyncChangeNowCurrencies job (which strips the ticker suffix
     * into the code field, e.g. "USDT-TRC20").
     *
     * changenow_ticker is the raw ticker the ChangeNOW API expects
     * (e.g. "usdttrc20", "usdterc20").
     */
    private function suggestedPairs(): array
    {
        return [
            // ── BTC → BTC Lightning ───────────────────────────────────────────
            [
                'label'            => 'BTC → BTC Lightning',
                'sell_code'        => 'BTC',
                'buy_code'         => 'BTC-LNA',
                'changenow_ticker' => 'btc (network: lna)',
            ],

            // ── BTC → ETH ─────────────────────────────────────────────────────
            [
                'label'            => 'BTC → ETH',
                'sell_code'        => 'BTC',
                'buy_code'         => 'ETH',
                'changenow_ticker' => 'eth',
            ],
            [
                'label'            => 'BTC → ETH (Arbitrum)',
                'sell_code'        => 'BTC',
                'buy_code'         => 'ETH-ARB',
                'changenow_ticker' => 'eth (network: arbitrum)',
            ],

            // ── BTC → TRX ─────────────────────────────────────────────────────
            [
                'label'            => 'BTC → TRX (TRON)',
                'sell_code'        => 'BTC',
                'buy_code'         => 'TRX',
                'changenow_ticker' => 'trx',
            ],
            [
                'label'            => 'BTC → TRX (BEP-20)',
                'sell_code'        => 'BTC',
                'buy_code'         => 'TRX-BEP20',
                'changenow_ticker' => 'trx (network: bsc)',
            ],
            [
                'label'            => 'BTC → TRX (TRC-20)',
                'sell_code'        => 'BTC',
                'buy_code'         => 'TRX-TRC20',
                'changenow_ticker' => 'trx (network: trx)',
            ],

            // ── BTC → USDT (multi-chain) ──────────────────────────────────────
            [
                'label'            => 'BTC → USDT (ERC-20)',
                'sell_code'        => 'BTC',
                'buy_code'         => 'USDT-ERC20',
                'changenow_ticker' => 'usdterc20',
            ],
            [
                'label'            => 'BTC → USDT (Aptos)',
                'sell_code'        => 'BTC',
                'buy_code'         => 'USDT-APT',
                'changenow_ticker' => 'usdt (network: apt)',
            ],
            [
                'label'            => 'BTC → USDT (Arbitrum One)',
                'sell_code'        => 'BTC',
                'buy_code'         => 'USDT-ARB',
                'changenow_ticker' => 'usdt (network: arbitrum)',
            ],
            [
                'label'            => 'BTC → USDT (Avalanche C-Chain)',
                'sell_code'        => 'BTC',
                'buy_code'         => 'USDT-AVAX',
                'changenow_ticker' => 'usdt (network: avaxc)',
            ],
            [
                'label'            => 'BTC → USDT (CELO)',
                'sell_code'        => 'BTC',
                'buy_code'         => 'USDT-CELO',
                'changenow_ticker' => 'usdt (network: celo)',
            ],
            [
                'label'            => 'BTC → USDT (Polygon)',
                'sell_code'        => 'BTC',
                'buy_code'         => 'USDT-MATIC',
                'changenow_ticker' => 'usdt (network: matic)',
            ],
            [
                'label'            => 'BTC → USDT (Optimism)',
                'sell_code'        => 'BTC',
                'buy_code'         => 'USDT-OP',
                'changenow_ticker' => 'usdt (network: op)',
            ],
            [
                'label'            => 'BTC → USDT (opBNB)',
                'sell_code'        => 'BTC',
                'buy_code'         => 'USDT-OPBNB',
                'changenow_ticker' => 'usdt (network: opbnb)',
            ],
            [
                'label'            => 'BTC → USDT (Solana)',
                'sell_code'        => 'BTC',
                'buy_code'         => 'USDT-SOL',
                'changenow_ticker' => 'usdt (network: sol)',
            ],
            [
                'label'            => 'BTC → USDT (TON)',
                'sell_code'        => 'BTC',
                'buy_code'         => 'USDT-TON',
                'changenow_ticker' => 'usdt (network: ton)',
            ],
            [
                'label'            => 'BTC → USDT (TRC-20)',
                'sell_code'        => 'BTC',
                'buy_code'         => 'USDT-TRC20',
                'changenow_ticker' => 'usdttrc20',
            ],
        ];
    }
}
