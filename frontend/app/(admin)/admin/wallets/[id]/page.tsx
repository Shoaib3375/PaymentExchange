'use client'
import { use, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import Link from 'next/link'
import { AdminWalletApi, AdminWalletHoldsApi } from '@/lib/api/admin'
import { TableRowSkeleton } from '@/components/shared/Skeleton'
import StatusStamp from '@/components/shared/StatusStamp'
import type { AdminWallet } from '@/lib/types'

// All money values rendered as raw strings from API — no Number/parseFloat/toFixed.

type WalletDetail = AdminWallet & {
  balance: string
  reserved: string | null
  available: string | null
}

type Hold = {
  id: number
  state: string
  amount: string
  purpose: string | null
  expires_at: string | null
  created_at: string
}

type WalletTx = {
  id: number
  type: 'credit' | 'debit'
  amount: string
  description: string
  created_at: string
}

type Paginated<T> = {
  data: T[]
  current_page: number
  last_page: number
  total: number
  per_page: number
}

export default function WalletDetailPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params)
  const [activeTab, setActiveTab] = useState<'holds' | 'transactions'>('holds')
  const [holdsPage, setHoldsPage] = useState(1)
  const [txPage, setTxPage] = useState(1)
  const [holdsStateFilter, setHoldsStateFilter] = useState('')

  const walletQ = useQuery<WalletDetail>({
    queryKey: ['admin-wallet', id],
    queryFn: () => AdminWalletApi.show(id).then((r) => r.data.data ?? r.data),
  })

  const holdsQ = useQuery<Paginated<Hold>>({
    queryKey: ['admin-wallet-holds', id, holdsStateFilter, holdsPage],
    queryFn: () =>
      AdminWalletHoldsApi.holds(id, {
        ...(holdsStateFilter ? { state: holdsStateFilter } : {}),
        page: holdsPage,
      }).then((r) => r.data),
    enabled: activeTab === 'holds',
  })

  const txQ = useQuery<Paginated<WalletTx>>({
    queryKey: ['admin-wallet-transactions', id, txPage],
    queryFn: () => AdminWalletHoldsApi.transactions(id, { page: txPage }).then((r) => r.data),
    enabled: activeTab === 'transactions',
  })

  const wallet = walletQ.data
  const holds: Hold[] = holdsQ.data?.data ?? []
  const transactions: WalletTx[] = txQ.data?.data ?? []

  if (walletQ.isLoading) {
    return (
      <div className="space-y-4">
        <div className="animate-pulse h-6 w-48 bg-paper2 rounded" />
        <div className="animate-pulse h-32 bg-paper2 rounded-lg" />
      </div>
    )
  }

  if (walletQ.isError || !wallet) {
    return (
      <div className="space-y-4">
        <Link href="/admin/wallets" className="text-sm text-muted hover:text-ink">← Back to wallets</Link>
        <div className="bg-red-50 border border-red-200 rounded-lg p-4 text-sm text-red-700">
          Failed to load wallet.
          <button onClick={() => walletQ.refetch()} className="ml-2 underline">Retry</button>
        </div>
      </div>
    )
  }

  return (
    <div className="space-y-5">
      <div className="flex items-center gap-3">
        <Link href="/admin/wallets" className="text-sm text-muted hover:text-ink">← Wallets</Link>
        <span className="text-muted">/</span>
        <span className="text-sm font-medium">{wallet.user?.name}</span>
      </div>

      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Wallet Detail</h1>
        <p className="text-sm text-muted mt-0.5">{wallet.user?.email}</p>
      </div>

      {/* Balance overview */}
      <div className="grid grid-cols-2 sm:grid-cols-4 gap-4">
        <div className="bg-white border border-paper2 rounded-lg p-4">
          <p className="text-xs text-muted uppercase tracking-wider mb-1">Currency</p>
          <p className="font-mono font-bold text-xl text-ink">{wallet.currency}</p>
        </div>
        <div className="bg-white border border-paper2 rounded-lg p-4">
          <p className="text-xs text-muted uppercase tracking-wider mb-1">Total Balance</p>
          <p className="font-mono font-semibold text-lg text-ink">{wallet.balance}</p>
        </div>
        <div className="bg-white border border-paper2 rounded-lg p-4">
          <p className="text-xs text-muted uppercase tracking-wider mb-1">Reserved</p>
          <p className="font-mono font-semibold text-lg text-gold">{wallet.reserved ?? '—'}</p>
        </div>
        <div className="bg-white border border-paper2 rounded-lg p-4">
          <p className="text-xs text-muted uppercase tracking-wider mb-1">Available</p>
          <p className="font-mono font-semibold text-lg text-emerald-700">{wallet.available ?? '—'}</p>
        </div>
        <div className="bg-white border border-paper2 rounded-lg p-4 sm:col-span-2">
          <p className="text-xs text-muted uppercase tracking-wider mb-1">Status</p>
          <StatusStamp status={wallet.frozen ? 'Frozen' : 'Active'} />
        </div>
      </div>

      {/* Tabs */}
      <div className="flex gap-1 border-b border-paper2">
        {(['holds', 'transactions'] as const).map((t) => (
          <button
            key={t}
            onClick={() => setActiveTab(t)}
            className={`px-4 py-2 text-sm font-medium border-b-2 -mb-px transition-colors capitalize ${
              activeTab === t ? 'border-gold text-ink' : 'border-transparent text-muted hover:text-ink'
            }`}
          >
            {t}
          </button>
        ))}
      </div>

      {/* Holds tab */}
      {activeTab === 'holds' && (
        <div className="space-y-3">
          <div className="flex gap-2">
            <select
              value={holdsStateFilter}
              onChange={(e) => { setHoldsStateFilter(e.target.value); setHoldsPage(1) }}
              className="border border-paper2 rounded-lg px-3 py-2 text-sm bg-white"
            >
              <option value="">All states</option>
              {['pending', 'reserved', 'partially_settled', 'consumed', 'released'].map((s) => (
                <option key={s} value={s}>{s}</option>
              ))}
            </select>
          </div>

          <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2 bg-paper">
                    {['ID', 'State', 'Amount', 'Purpose', 'Expires', 'Created'].map((h) => (
                      <th key={h} className="font-medium px-4 py-3">{h}</th>
                    ))}
                  </tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {holdsQ.isLoading
                    ? Array.from({ length: 4 }).map((_, i) => <TableRowSkeleton key={i} cols={6} />)
                    : holds.length === 0
                      ? (
                        <tr>
                          <td colSpan={6} className="px-4 py-8 text-center text-sm text-muted">No holds found</td>
                        </tr>
                      )
                      : holds.map((hold) => (
                        <tr key={hold.id} className="hover:bg-paper/50">
                          <td className="px-4 py-3 font-mono text-xs text-muted">{hold.id}</td>
                          <td className="px-4 py-3">
                            <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${
                              hold.state === 'pending' || hold.state === 'reserved'
                                ? 'bg-yellow-100 text-yellow-700'
                                : hold.state === 'consumed'
                                  ? 'bg-emerald-100 text-emerald-700'
                                  : 'bg-gray-100 text-gray-500'
                            }`}>
                              {hold.state}
                            </span>
                          </td>
                          <td className="px-4 py-3 font-mono text-xs text-gold">{hold.amount}</td>
                          <td className="px-4 py-3 text-xs text-muted">{hold.purpose ?? '—'}</td>
                          <td className="px-4 py-3 text-xs text-muted whitespace-nowrap">
                            {hold.expires_at ? new Date(hold.expires_at).toLocaleDateString() : '—'}
                          </td>
                          <td className="px-4 py-3 text-xs text-muted whitespace-nowrap">
                            {new Date(hold.created_at).toLocaleDateString()}
                          </td>
                        </tr>
                      ))
                  }
                </tbody>
              </table>
            </div>
            {holdsQ.data && holdsQ.data.last_page > 1 && (
              <div className="px-4 py-3 border-t border-paper2 flex items-center justify-between text-xs text-muted">
                <span>Page {holdsQ.data.current_page} of {holdsQ.data.last_page}</span>
                <div className="flex gap-2">
                  <button disabled={holdsPage <= 1} onClick={() => setHoldsPage((p) => p - 1)}
                    className="px-2 py-1 border border-paper2 rounded hover:bg-paper disabled:opacity-40">← Prev</button>
                  <button disabled={holdsPage >= holdsQ.data.last_page} onClick={() => setHoldsPage((p) => p + 1)}
                    className="px-2 py-1 border border-paper2 rounded hover:bg-paper disabled:opacity-40">Next →</button>
                </div>
              </div>
            )}
          </div>
        </div>
      )}

      {/* Transactions tab */}
      {activeTab === 'transactions' && (
        <div className="space-y-3">
          <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2 bg-paper">
                    {['ID', 'Type', 'Amount', 'Description', 'Date'].map((h) => (
                      <th key={h} className="font-medium px-4 py-3">{h}</th>
                    ))}
                  </tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {txQ.isLoading
                    ? Array.from({ length: 5 }).map((_, i) => <TableRowSkeleton key={i} cols={5} />)
                    : transactions.length === 0
                      ? (
                        <tr>
                          <td colSpan={5} className="px-4 py-8 text-center text-sm text-muted">No transactions found</td>
                        </tr>
                      )
                      : transactions.map((tx) => (
                        <tr key={tx.id} className="hover:bg-paper/50">
                          <td className="px-4 py-3 font-mono text-xs text-muted">{tx.id}</td>
                          <td className="px-4 py-3">
                            <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${
                              tx.type === 'credit' ? 'bg-emerald-100 text-emerald-700' : 'bg-red-100 text-red-700'
                            }`}>
                              {tx.type}
                            </span>
                          </td>
                          <td className={`px-4 py-3 font-mono text-xs ${tx.type === 'credit' ? 'text-emerald-700' : 'text-brick'}`}>
                            {tx.type === 'debit' ? '-' : '+'}{tx.amount}
                          </td>
                          <td className="px-4 py-3 text-xs text-muted max-w-xs truncate">{tx.description}</td>
                          <td className="px-4 py-3 text-xs text-muted whitespace-nowrap">
                            {new Date(tx.created_at).toLocaleString()}
                          </td>
                        </tr>
                      ))
                  }
                </tbody>
              </table>
            </div>
            {txQ.data && txQ.data.last_page > 1 && (
              <div className="px-4 py-3 border-t border-paper2 flex items-center justify-between text-xs text-muted">
                <span>Page {txQ.data.current_page} of {txQ.data.last_page}</span>
                <div className="flex gap-2">
                  <button disabled={txPage <= 1} onClick={() => setTxPage((p) => p - 1)}
                    className="px-2 py-1 border border-paper2 rounded hover:bg-paper disabled:opacity-40">← Prev</button>
                  <button disabled={txPage >= txQ.data.last_page} onClick={() => setTxPage((p) => p + 1)}
                    className="px-2 py-1 border border-paper2 rounded hover:bg-paper disabled:opacity-40">Next →</button>
                </div>
              </div>
            )}
          </div>
        </div>
      )}
    </div>
  )
}
