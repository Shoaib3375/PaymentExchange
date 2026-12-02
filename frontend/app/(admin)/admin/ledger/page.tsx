'use client'
import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { AdminLedgerApi } from '@/lib/api/admin'
import { TableRowSkeleton } from '@/components/shared/Skeleton'

// All money values rendered as raw strings from API — no Number/parseFloat/toFixed.

type LedgerAccount = {
  id: number
  code: string
  name: string
  account_type: string
  account_subtype: string | null
  status: string
  balance: string
  held_amount: string | null
  available_balance: string | null
  currency_code: string | null
  created_at: string
}

type JournalEntry = {
  id: number
  uuid: string
  reference: string | null
  description: string | null
  asset_code: string | null
  debit_total: string
  credit_total: string
  correlation_id: string | null
  source_type: string | null
  source_id: number | null
  entries_count: number
  created_at: string
}

type JournalDetail = {
  id: number
  uuid: string
  reference: string | null
  description: string | null
  asset_code: string | null
  correlation_id: string | null
  source_type: string | null
  source_id: number | null
  created_at: string
  entries: {
    id: number
    account_code: string
    account_name: string
    debit: string
    credit: string
    description: string | null
  }[]
}

type TrialBalanceRow = {
  asset_code: string
  total_debits: string
  total_credits: string
  net: string
}

type TrialBalance = {
  as_of_date: string
  rows: TrialBalanceRow[]
}

type Paginated<T> = {
  data: T[]
  current_page: number
  last_page: number
  total: number
  per_page: number
}

export default function LedgerExplorerPage() {
  const [mainTab, setMainTab] = useState<'accounts' | 'journals' | 'trialBalance'>('accounts')
  const [selectedAccount, setSelectedAccount] = useState<LedgerAccount | null>(null)
  const [selectedJournal, setSelectedJournal] = useState<JournalDetail | null>(null)
  const [showJournalModal, setShowJournalModal] = useState(false)

  // Account filters
  const [accountFilters, setAccountFilters] = useState({ type: '', subtype: '', status: '' })
  const [accountPage, setAccountPage] = useState(1)

  // Journal filters
  const [journalFilters, setJournalFilters] = useState({
    date_from: '',
    date_to: '',
    asset_code: '',
    account_id: '',
    correlation_id: '',
  })
  const [journalPage, setJournalPage] = useState(1)

  // Trial balance
  const [asOfDate, setAsOfDate] = useState('')

  const accountsQ = useQuery<Paginated<LedgerAccount>>({
    queryKey: ['ledger-accounts', accountFilters, accountPage],
    queryFn: () =>
      AdminLedgerApi.accounts({
        ...accountFilters,
        page: accountPage,
      }).then((r) => r.data),
  })

  const journalsQ = useQuery<Paginated<JournalEntry>>({
    queryKey: ['ledger-journals', journalFilters, journalPage, selectedAccount?.id],
    queryFn: () =>
      AdminLedgerApi.journals({
        ...journalFilters,
        ...(selectedAccount ? { account_id: selectedAccount.id } : {}),
        page: journalPage,
      }).then((r) => r.data),
    enabled: mainTab === 'journals' || selectedAccount !== null,
  })

  const trialBalanceQ = useQuery<TrialBalance>({
    queryKey: ['ledger-trial-balance', asOfDate],
    queryFn: () =>
      AdminLedgerApi.trialBalance(asOfDate ? { as_of_date: asOfDate } : {}).then((r) => r.data.data ?? r.data),
    enabled: mainTab === 'trialBalance',
  })

  const accounts: LedgerAccount[] = accountsQ.data?.data ?? []
  const journals: JournalEntry[] = journalsQ.data?.data ?? []
  const trialBalance: TrialBalance | null = trialBalanceQ.data ?? null

  const fetchJournalDetail = (journal: JournalEntry) => {
    AdminLedgerApi.journal(journal.id)
      .then((r) => {
        setSelectedJournal(r.data.data ?? r.data)
        setShowJournalModal(true)
      })
      .catch(() => {
        setSelectedJournal(null)
      })
  }

  return (
    <div className="space-y-5">
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Ledger Explorer</h1>
        <p className="text-sm text-muted mt-0.5">Browse ledger accounts, journal entries, and trial balance.</p>
      </div>

      {/* Main tab bar */}
      <div className="flex gap-1 border-b border-paper2">
        {(['accounts', 'journals', 'trialBalance'] as const).map((t) => (
          <button
            key={t}
            onClick={() => { setMainTab(t); setSelectedAccount(null) }}
            className={`px-4 py-2 text-sm font-medium border-b-2 -mb-px transition-colors ${
              mainTab === t ? 'border-gold text-ink' : 'border-transparent text-muted hover:text-ink'
            }`}
          >
            {t === 'trialBalance' ? 'Trial Balance' : t.charAt(0).toUpperCase() + t.slice(1)}
          </button>
        ))}
      </div>

      {/* Accounts tab */}
      {mainTab === 'accounts' && (
        <div className="space-y-4">
          {/* Filters */}
          <div className="flex flex-wrap gap-2">
            <select
              value={accountFilters.type}
              onChange={(e) => { setAccountFilters((f) => ({ ...f, type: e.target.value })); setAccountPage(1) }}
              className="border border-paper2 rounded-lg px-3 py-2 text-sm bg-white"
            >
              <option value="">All types</option>
              {['asset', 'liability', 'equity', 'revenue', 'expense', 'platform_treasury', 'fee_revenue'].map((t) => (
                <option key={t} value={t}>{t}</option>
              ))}
            </select>
            <select
              value={accountFilters.status}
              onChange={(e) => { setAccountFilters((f) => ({ ...f, status: e.target.value })); setAccountPage(1) }}
              className="border border-paper2 rounded-lg px-3 py-2 text-sm bg-white"
            >
              <option value="">All statuses</option>
              {['active', 'inactive', 'closed'].map((s) => (
                <option key={s} value={s}>{s}</option>
              ))}
            </select>
          </div>

          <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
            <div className="overflow-x-auto">
              <table className="w-full text-sm min-w-[600px]">
                <thead>
                  <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2 bg-paper">
                    {['Code', 'Name', 'Type', 'Currency', 'Balance', 'Available', 'Status', ''].map((h) => (
                      <th key={h} className="font-medium px-4 py-3">{h}</th>
                    ))}
                  </tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {accountsQ.isLoading
                    ? Array.from({ length: 5 }).map((_, i) => <TableRowSkeleton key={i} cols={8} />)
                    : accounts.length === 0
                      ? (
                        <tr>
                          <td colSpan={8} className="px-4 py-8 text-center text-sm text-muted">No accounts found</td>
                        </tr>
                      )
                      : accounts.map((acct) => (
                        <tr
                          key={acct.id}
                          className={`hover:bg-paper/50 cursor-pointer ${selectedAccount?.id === acct.id ? 'bg-paper' : ''}`}
                          onClick={() => setSelectedAccount(selectedAccount?.id === acct.id ? null : acct)}
                        >
                          <td className="px-4 py-3 font-mono text-xs text-muted">{acct.code}</td>
                          <td className="px-4 py-3 font-medium text-sm">{acct.name}</td>
                          <td className="px-4 py-3 text-xs text-muted">{acct.account_type}</td>
                          <td className="px-4 py-3 font-mono font-semibold text-xs">{acct.currency_code ?? '—'}</td>
                          <td className="px-4 py-3 font-mono text-xs">{acct.balance}</td>
                          <td className="px-4 py-3 font-mono text-xs text-emerald-700">{acct.available_balance ?? '—'}</td>
                          <td className="px-4 py-3">
                            <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${
                              acct.status === 'active' ? 'bg-emerald-100 text-emerald-700' : 'bg-gray-100 text-gray-500'
                            }`}>
                              {acct.status}
                            </span>
                          </td>
                          <td className="px-4 py-3">
                            <button
                              onClick={(e) => {
                                e.stopPropagation()
                                setSelectedAccount(acct)
                                setMainTab('journals')
                              }}
                              className="text-xs px-2 py-1 border border-paper2 rounded hover:bg-paper whitespace-nowrap"
                            >
                              Journals →
                            </button>
                          </td>
                        </tr>
                      ))
                  }
                </tbody>
              </table>
            </div>

            {/* Pagination */}
            {accountsQ.data && accountsQ.data.last_page > 1 && (
              <div className="px-4 py-3 border-t border-paper2 flex items-center justify-between text-xs text-muted">
                <span>Page {accountsQ.data.current_page} of {accountsQ.data.last_page} ({accountsQ.data.total} total)</span>
                <div className="flex gap-2">
                  <button disabled={accountPage <= 1} onClick={() => setAccountPage((p) => p - 1)}
                    className="px-2 py-1 border border-paper2 rounded hover:bg-paper disabled:opacity-40">← Prev</button>
                  <button disabled={accountPage >= accountsQ.data.last_page} onClick={() => setAccountPage((p) => p + 1)}
                    className="px-2 py-1 border border-paper2 rounded hover:bg-paper disabled:opacity-40">Next →</button>
                </div>
              </div>
            )}
          </div>

          {/* Inline account detail panel */}
          {selectedAccount && (
            <div className="bg-paper border border-paper2 rounded-lg p-4 space-y-3">
              <div className="flex items-center justify-between">
                <p className="font-semibold text-ink">{selectedAccount.name}</p>
                <button onClick={() => setSelectedAccount(null)} className="text-muted hover:text-ink text-xs">✕ Close</button>
              </div>
              <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
                <div><p className="text-muted uppercase tracking-wider mb-0.5">Code</p><p className="font-mono">{selectedAccount.code}</p></div>
                <div><p className="text-muted uppercase tracking-wider mb-0.5">Type</p><p>{selectedAccount.account_type}</p></div>
                <div><p className="text-muted uppercase tracking-wider mb-0.5">Balance</p><p className="font-mono">{selectedAccount.balance}</p></div>
                <div><p className="text-muted uppercase tracking-wider mb-0.5">Held</p><p className="font-mono text-gold">{selectedAccount.held_amount ?? '0'}</p></div>
                <div><p className="text-muted uppercase tracking-wider mb-0.5">Available</p><p className="font-mono text-emerald-700">{selectedAccount.available_balance ?? '—'}</p></div>
                <div><p className="text-muted uppercase tracking-wider mb-0.5">Currency</p><p className="font-mono font-semibold">{selectedAccount.currency_code ?? '—'}</p></div>
                <div><p className="text-muted uppercase tracking-wider mb-0.5">Status</p><p>{selectedAccount.status}</p></div>
              </div>
              <button
                onClick={() => setMainTab('journals')}
                className="text-xs px-3 py-1.5 border border-paper2 rounded hover:bg-white transition-colors"
              >
                View journals for this account →
              </button>
            </div>
          )}
        </div>
      )}

      {/* Journals tab */}
      {mainTab === 'journals' && (
        <div className="space-y-4">
          {selectedAccount && (
            <div className="bg-paper border border-paper2 rounded-lg px-4 py-2 flex items-center justify-between text-sm">
              <span>Filtered to account: <strong>{selectedAccount.name}</strong> ({selectedAccount.code})</span>
              <button onClick={() => setSelectedAccount(null)} className="text-xs text-muted hover:text-ink">Clear filter</button>
            </div>
          )}

          {/* Filters */}
          <div className="flex flex-wrap gap-2">
            <input
              type="date"
              value={journalFilters.date_from}
              onChange={(e) => { setJournalFilters((f) => ({ ...f, date_from: e.target.value })); setJournalPage(1) }}
              className="border border-paper2 rounded-lg px-3 py-2 text-sm"
              placeholder="From"
            />
            <input
              type="date"
              value={journalFilters.date_to}
              onChange={(e) => { setJournalFilters((f) => ({ ...f, date_to: e.target.value })); setJournalPage(1) }}
              className="border border-paper2 rounded-lg px-3 py-2 text-sm"
              placeholder="To"
            />
            <input
              type="text"
              value={journalFilters.asset_code}
              onChange={(e) => { setJournalFilters((f) => ({ ...f, asset_code: e.target.value.toUpperCase() })); setJournalPage(1) }}
              placeholder="Asset (e.g. BTC)"
              className="border border-paper2 rounded-lg px-3 py-2 text-sm font-mono w-32"
            />
            <input
              type="text"
              value={journalFilters.correlation_id}
              onChange={(e) => { setJournalFilters((f) => ({ ...f, correlation_id: e.target.value })); setJournalPage(1) }}
              placeholder="Correlation ID"
              className="border border-paper2 rounded-lg px-3 py-2 text-sm font-mono w-56"
            />
          </div>

          <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
            <div className="overflow-x-auto">
              <table className="w-full text-sm min-w-[700px]">
                <thead>
                  <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2 bg-paper">
                    {['Date', 'Reference', 'Asset', 'Debit Total', 'Credit Total', 'Source', 'Correlation ID', ''].map((h) => (
                      <th key={h} className="font-medium px-4 py-3">{h}</th>
                    ))}
                  </tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {journalsQ.isLoading
                    ? Array.from({ length: 5 }).map((_, i) => <TableRowSkeleton key={i} cols={8} />)
                    : journals.length === 0
                      ? (
                        <tr>
                          <td colSpan={8} className="px-4 py-8 text-center text-sm text-muted">No journal entries found</td>
                        </tr>
                      )
                      : journals.map((j) => (
                        <tr key={j.id} className="hover:bg-paper/50">
                          <td className="px-4 py-3 font-mono text-xs text-muted whitespace-nowrap">
                            {new Date(j.created_at).toLocaleDateString()}
                          </td>
                          <td className="px-4 py-3 font-mono text-xs">{j.reference ?? '—'}</td>
                          <td className="px-4 py-3 font-mono font-semibold text-xs">{j.asset_code ?? '—'}</td>
                          <td className="px-4 py-3 font-mono text-xs text-brick">{j.debit_total}</td>
                          <td className="px-4 py-3 font-mono text-xs text-emerald-700">{j.credit_total}</td>
                          <td className="px-4 py-3 text-xs text-muted">{j.source_type ?? '—'}</td>
                          <td className="px-4 py-3 font-mono text-xs text-muted max-w-[160px] truncate">
                            {j.correlation_id ?? '—'}
                          </td>
                          <td className="px-4 py-3">
                            <button
                              onClick={() => fetchJournalDetail(j)}
                              className="text-xs px-2 py-1 border border-paper2 rounded hover:bg-paper whitespace-nowrap"
                            >
                              Detail
                            </button>
                          </td>
                        </tr>
                      ))
                  }
                </tbody>
              </table>
            </div>

            {/* Pagination */}
            {journalsQ.data && journalsQ.data.last_page > 1 && (
              <div className="px-4 py-3 border-t border-paper2 flex items-center justify-between text-xs text-muted">
                <span>Page {journalsQ.data.current_page} of {journalsQ.data.last_page} ({journalsQ.data.total} total)</span>
                <div className="flex gap-2">
                  <button disabled={journalPage <= 1} onClick={() => setJournalPage((p) => p - 1)}
                    className="px-2 py-1 border border-paper2 rounded hover:bg-paper disabled:opacity-40">← Prev</button>
                  <button disabled={journalPage >= journalsQ.data.last_page} onClick={() => setJournalPage((p) => p + 1)}
                    className="px-2 py-1 border border-paper2 rounded hover:bg-paper disabled:opacity-40">Next →</button>
                </div>
              </div>
            )}
          </div>
        </div>
      )}

      {/* Trial Balance tab */}
      {mainTab === 'trialBalance' && (
        <div className="space-y-4">
          <div className="flex items-center gap-3">
            <label className="text-sm text-muted">As of date:</label>
            <input
              type="date"
              value={asOfDate}
              onChange={(e) => setAsOfDate(e.target.value)}
              className="border border-paper2 rounded-lg px-3 py-2 text-sm"
            />
            {asOfDate && (
              <button onClick={() => setAsOfDate('')} className="text-xs text-muted hover:text-ink">Clear (use latest)</button>
            )}
          </div>

          {trialBalanceQ.isLoading ? (
            <div className="animate-pulse h-48 bg-paper2 rounded-lg" />
          ) : trialBalanceQ.isError ? (
            <div className="bg-red-50 border border-red-200 rounded-lg p-4 text-sm text-red-700">
              Failed to load trial balance.
              <button onClick={() => trialBalanceQ.refetch()} className="ml-2 underline">Retry</button>
            </div>
          ) : trialBalance ? (
            <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
              <div className="px-5 py-3 border-b border-paper2 bg-paper flex items-center justify-between">
                <p className="text-sm font-medium text-ink">Trial Balance</p>
                <p className="text-xs text-muted">As of: {trialBalance.as_of_date}</p>
              </div>
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
                      <th className="font-medium px-5 py-3">Asset</th>
                      <th className="font-medium px-5 py-3 text-right">Total Debits</th>
                      <th className="font-medium px-5 py-3 text-right">Total Credits</th>
                      <th className="font-medium px-5 py-3 text-right">Net</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-paper2">
                    {(trialBalance.rows ?? []).length === 0 ? (
                      <tr>
                        <td colSpan={4} className="px-5 py-8 text-center text-sm text-muted">No data</td>
                      </tr>
                    ) : (
                      (trialBalance.rows ?? []).map((row) => (
                        <tr key={row.asset_code} className="hover:bg-paper/50">
                          <td className="px-5 py-3 font-mono font-semibold text-sm">{row.asset_code}</td>
                          <td className="px-5 py-3 font-mono text-xs text-brick text-right">{row.total_debits}</td>
                          <td className="px-5 py-3 font-mono text-xs text-emerald-700 text-right">{row.total_credits}</td>
                          <td className="px-5 py-3 font-mono text-xs text-right">{row.net}</td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
              </div>
            </div>
          ) : null}
        </div>
      )}

      {/* Journal detail modal */}
      {showJournalModal && selectedJournal && (
        <div
          className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4"
          onClick={() => setShowJournalModal(false)}
        >
          <div
            className="bg-white rounded-xl shadow-2xl p-6 max-w-2xl w-full space-y-4 max-h-[90vh] overflow-y-auto"
            onClick={(e) => e.stopPropagation()}
          >
            <div className="flex items-center justify-between">
              <h2 className="font-bold text-ink">Journal #{selectedJournal.id}</h2>
              <button onClick={() => setShowJournalModal(false)} className="text-muted hover:text-ink">✕</button>
            </div>

            <div className="grid grid-cols-2 gap-3 text-xs bg-paper rounded-lg p-3">
              {selectedJournal.reference && (
                <div><span className="text-muted">Reference: </span><span className="font-mono">{selectedJournal.reference}</span></div>
              )}
              {selectedJournal.asset_code && (
                <div><span className="text-muted">Asset: </span><span className="font-mono font-semibold">{selectedJournal.asset_code}</span></div>
              )}
              {selectedJournal.correlation_id && (
                <div className="col-span-2"><span className="text-muted">Correlation ID: </span><span className="font-mono break-all">{selectedJournal.correlation_id}</span></div>
              )}
              {selectedJournal.source_type && (
                <div>
                  <span className="text-muted">Source: </span>
                  <span className="font-mono">{selectedJournal.source_type}{selectedJournal.source_id ? ` #${selectedJournal.source_id}` : ''}</span>
                </div>
              )}
              <div><span className="text-muted">Date: </span><span className="font-mono">{new Date(selectedJournal.created_at).toLocaleString()}</span></div>
            </div>

            {selectedJournal.description && (
              <p className="text-sm text-muted">{selectedJournal.description}</p>
            )}

            <div>
              <p className="text-xs font-semibold text-muted uppercase tracking-wider mb-2">Entries</p>
              <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
                <table className="w-full text-xs">
                  <thead>
                    <tr className="text-left text-muted text-[11px] uppercase tracking-wide border-b border-paper2 bg-paper">
                      <th className="font-medium px-4 py-2">Account</th>
                      <th className="font-medium px-4 py-2 text-right">Debit</th>
                      <th className="font-medium px-4 py-2 text-right">Credit</th>
                      <th className="font-medium px-4 py-2">Note</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-paper2">
                    {(selectedJournal.entries ?? []).map((entry) => (
                      <tr key={entry.id}>
                        <td className="px-4 py-2">
                          <div className="font-mono text-muted text-[10px]">{entry.account_code}</div>
                          <div className="font-medium text-ink">{entry.account_name}</div>
                        </td>
                        <td className="px-4 py-2 font-mono text-brick text-right">
                          {entry.debit !== '0' && entry.debit !== '0.00000000' ? entry.debit : '—'}
                        </td>
                        <td className="px-4 py-2 font-mono text-emerald-700 text-right">
                          {entry.credit !== '0' && entry.credit !== '0.00000000' ? entry.credit : '—'}
                        </td>
                        <td className="px-4 py-2 text-muted max-w-[200px] truncate">{entry.description ?? '—'}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>
      )}
    </div>
  )
}
