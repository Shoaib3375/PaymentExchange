<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Internal\Investigation;

use App\Domain\Investigation\GuestExclusion;
use App\Http\Resources\Investigation\JournalResource;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** FE-M11.1: GET ledger/journals and ledger/journals/{uuid} (with entries). Read-only. */
class LedgerJournalController extends InvestigationController
{
    protected function resourceClass(): string
    {
        return JournalResource::class;
    }

    protected function query(): Builder
    {
        $q = DB::table('journal_entries as j')
            ->leftJoin('journal_entries as rv', 'rv.id', '=', 'j.reversal_of')
            ->leftJoin('journal_entries as rb', 'rb.id', '=', 'j.reversed_by_id')
            ->select([
                'j.id', 'j.uuid', 'j.reference_type', 'j.reference_id', 'j.status', 'j.engine', 'j.entry_kind',
                'j.posting_reference', 'j.content_hash', 'j.correlation_id', 'j.workflow_id', 'j.source_event_id',
                'j.actor_type', 'j.actor_id', 'j.approver_type', 'j.approver_id',
                'j.booked_at', 'j.value_date', 'j.posted_at', 'j.reversed_at', 'j.created_at',
                'rv.uuid as reversal_of_uuid', 'rb.uuid as reversed_by_uuid',
            ])
            ->selectRaw('(select count(*) from ledger_postings p where p.journal_entry_id = j.id) as entry_count')
            ->selectRaw('(select coalesce(sum(p.debit), 0) from ledger_postings p where p.journal_entry_id = j.id) as total_debit')
            ->selectRaw('(select coalesce(sum(p.credit), 0) from ledger_postings p where p.journal_entry_id = j.id) as total_credit');

        $this->joinReferenceOrder($q, 'j.reference_type', 'j.reference_id');

        return GuestExclusion::byReference($q, 'j.reference_type', 'j.reference_id');
    }

    protected function order(Builder $query): Builder
    {
        return $query->orderBy('j.id');
    }

    protected function dateColumn(): string
    {
        return 'j.created_at';
    }

    protected function filters(): array
    {
        return [
            'correlation_id' => $this->correlation('j.correlation_id'),
            'workflow_id'    => $this->eq('j.workflow_id', 'string|max:64'),
            'status'         => $this->eq('j.status', 'string|max:32'),
            'entry_kind'     => $this->eq('j.entry_kind', 'string|max:32'),
            'reference_type' => $this->eq('j.reference_type', 'string|max:64'),
            'order_id'       => ['rules' => 'uuid', 'apply' => fn (Builder $q, string $v) => $q->where('ro.uuid', $v)],
            'user_id'        => [
                'rules' => $this->opaque('x', 'user')['rules'],
                'apply' => function (Builder $q, string $v): void {
                    $id = \App\Domain\Investigation\OpaqueId::decode('user', $v);
                    $q->whereExists(fn ($s) => $s->select(DB::raw('1'))->from('ledger_postings as up')
                        ->whereColumn('up.journal_entry_id', 'j.id')->where('up.dim_user_id', $id));
                },
            ],
        ];
    }

    protected function find(string $id): ?object
    {
        if (! \Illuminate\Support\Str::isUuid($id)) {
            return null;
        }

        $journal = $this->query()->where('j.uuid', $id)->first();

        if ($journal === null) {
            return null;
        }

        $journal->entries = DB::table('ledger_postings as p')
            ->join('ledger_accounts as a', 'a.id', '=', 'p.ledger_account_id')
            ->leftJoin('currencies as c', 'c.id', '=', 'p.currency_id')
            ->where('p.journal_entry_id', $journal->id)
            ->orderBy('p.line_no')->orderBy('p.id')
            ->select([
                'p.id', 'p.line_no', 'p.debit', 'p.credit', 'p.dim_user_id', 'p.dim_wallet_id', 'p.dim_provider_id',
                'c.code as currency_code',
                'a.id as account_id', 'a.account_type_code', 'a.account_class', 'a.purpose', 'a.owner_type', 'a.owner_id',
            ])
            ->get()->all();

        return $journal;
    }
}
