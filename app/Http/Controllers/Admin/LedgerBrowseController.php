<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\JournalEntry;
use App\Models\LedgerAccount;
use App\Models\LedgerPosting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * FE-M10: Admin ledger browse endpoints.
 *
 *   GET /api/v1/admin/ledger/accounts
 *   GET /api/v1/admin/ledger/accounts/{id}
 *   GET /api/v1/admin/ledger/journals
 *   GET /api/v1/admin/ledger/journals/{id}
 *   GET /api/v1/admin/ledger/trial-balance
 *
 * All endpoints are read-only. All amounts are decimal strings — never floats.
 */
class LedgerBrowseController extends Controller
{
    // ── Ledger Accounts ───────────────────────────────────────────────────────

    /**
     * GET /api/v1/admin/ledger/accounts
     * Paginated; filterable by type, subtype (account_type_code), status (active|inactive).
     */
    public function accounts(Request $request): JsonResponse
    {
        $query = LedgerAccount::with('currency')
            ->orderBy('code');

        if ($type = $request->query('type')) {
            $query->where('account_type', $type);
        }

        if ($subtype = $request->query('subtype')) {
            $query->where('account_type_code', $subtype);
        }

        if ($status = $request->query('status')) {
            $active = match ($status) {
                'active'   => true,
                'inactive' => false,
                default    => null,
            };
            if ($active !== null) {
                $query->where('active', $active);
            }
        }

        $paginated = $query->paginate($request->integer('per_page', 20));

        $data = $paginated->through(fn($account) => $this->serializeAccount($account, withBalance: false));

        return response()->json($data);
    }

    /**
     * GET /api/v1/admin/ledger/accounts/{id}
     * Account detail with running balance.
     */
    public function accountShow(int $id): JsonResponse
    {
        $account = LedgerAccount::with('currency')->findOrFail($id);

        return response()->json([
            'data' => $this->serializeAccount($account, withBalance: true),
        ]);
    }

    // ── Journal Entries ───────────────────────────────────────────────────────

    /**
     * GET /api/v1/admin/ledger/journals
     * Paginated; filterable by date_from, date_to, asset_code, account_id, correlation_id.
     */
    public function journals(Request $request): JsonResponse
    {
        $query = JournalEntry::with(['postings.currency'])
            ->orderByDesc('created_at');

        if ($from = $request->query('date_from')) {
            $query->whereDate('created_at', '>=', $from);
        }

        if ($to = $request->query('date_to')) {
            $query->whereDate('created_at', '<=', $to);
        }

        if ($correlationId = $request->query('correlation_id')) {
            $query->where('correlation_id', $correlationId);
        }

        if ($accountId = $request->query('account_id')) {
            $query->whereHas('postings', fn($q) => $q->where('ledger_account_id', (int) $accountId));
        }

        if ($assetCode = $request->query('asset_code')) {
            $query->whereHas('postings.currency', fn($q) => $q->where('code', strtoupper($assetCode)));
        }

        $paginated = $query->paginate($request->integer('per_page', 20));

        $data = $paginated->through(fn($entry) => $this->serializeJournal($entry, withEntries: false));

        return response()->json($data);
    }

    /**
     * GET /api/v1/admin/ledger/journals/{id}
     * Journal detail with all posting lines.
     */
    public function journalShow(int $id): JsonResponse
    {
        $entry = JournalEntry::with(['postings.ledgerAccount', 'postings.currency'])
            ->findOrFail($id);

        return response()->json([
            'data' => $this->serializeJournal($entry, withEntries: true),
        ]);
    }

    // ── Trial Balance ─────────────────────────────────────────────────────────

    /**
     * GET /api/v1/admin/ledger/trial-balance
     * Per-asset totals. Optional as_of_date query param (YYYY-MM-DD).
     */
    public function trialBalance(Request $request): JsonResponse
    {
        $asOfDate = $request->query('as_of_date');

        $query = DB::table('ledger_postings')
            ->join('ledger_accounts', 'ledger_postings.ledger_account_id', '=', 'ledger_accounts.id')
            ->join('currencies', 'ledger_postings.currency_id', '=', 'currencies.id');

        if ($asOfDate) {
            $query->whereDate('ledger_postings.created_at', '<=', $asOfDate);
        }

        $rows = $query
            ->select(
                'currencies.code as asset_code',
                DB::raw('SUM(ledger_postings.debit) as total_debit'),
                DB::raw('SUM(ledger_postings.credit) as total_credit')
            )
            ->groupBy('currencies.code')
            ->orderBy('currencies.code')
            ->get();

        $items = $rows->map(function ($r) {
            // Sums stay as full-precision strings; net is computed before any rounding.
            $debit  = (string) ($r->total_debit ?? '0');
            $credit = (string) ($r->total_credit ?? '0');
            $net    = bcsub($credit, $debit, 18);

            return [
                'asset_code'   => $r->asset_code,
                'total_debit'  => bcadd($debit, '0', 8),
                'total_credit' => bcadd($credit, '0', 8),
                'net'          => bcadd($net, '0', 8),
            ];
        });

        return response()->json([
            'as_of_date' => $asOfDate ?? now()->toDateString(),
            'items'      => $items->values(),
        ]);
    }

    // ── Serializers ───────────────────────────────────────────────────────────

    private function serializeAccount(LedgerAccount $account, bool $withBalance): array
    {
        $data = [
            'id'           => $account->id,
            'code'         => $account->code,
            'name'         => $account->name,
            'owner_type'   => $account->owner_type,
            'owner_id'     => $account->owner_id,
            'account_type' => $account->account_type,
            'active'       => (bool) $account->active,
            'asset_code'   => $account->currency?->code,
            'created_at'   => $account->created_at,
            'updated_at'   => $account->updated_at,
        ];

        if ($withBalance) {
            $data['balance']           = $account->computeBalance();
            $data['held_amount']       = $account->computeHeldAmount();
            $data['available_balance'] = $account->computeAvailableBalance();
        }

        return $data;
    }

    private function serializeJournal(JournalEntry $entry, bool $withEntries): array
    {
        $data = [
            'id'             => $entry->id,
            'uuid'           => $entry->uuid,
            'reference_type' => $entry->reference_type,
            'reference_id'   => $entry->reference_id,
            'description'    => $entry->description,
            'status'         => $entry->status,
            'reversal_of'    => $entry->reversal_of,
            'actor_type'     => $entry->actor_type,
            'actor_id'       => $entry->actor_id,
            'created_at'     => $entry->created_at,
            'updated_at'     => $entry->updated_at,
        ];

        if ($withEntries) {
            $data['entries'] = $entry->postings->map(fn($p) => [
                'id'               => $p->id,
                'ledger_account_id' => $p->ledger_account_id,
                'account_code'     => $p->ledgerAccount?->code,
                'debit'            => (string) $p->debit,
                'credit'           => (string) $p->credit,
                'currency_code'    => $p->currency?->code,
                'description'      => $p->description,
                'created_at'       => $p->created_at,
            ])->values();
        }

        return $data;
    }
}
