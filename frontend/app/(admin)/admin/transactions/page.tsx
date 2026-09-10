'use client'
import { Suspense } from 'react'
import { useSearchParams, useRouter, usePathname } from 'next/navigation'
import { useQuery } from '@tanstack/react-query'
import { AdminExchangeApi } from '@/lib/api/admin'
import StatusStamp from '@/components/shared/StatusStamp'
import { TableRowSkeleton } from '@/components/shared/Skeleton'
import type { ExchangeRequest } from '@/lib/types'

function AdminTransactionsContent() {
  const searchParams = useSearchParams()
  const router = useRouter()
  const pathname = usePathname()
  const status = searchParams.get('status') ?? ''
  const page = Number(searchParams.get('page') ?? 1)

  const { data, isLoading } = useQuery({
    queryKey: ['admin-transactions', status, page],
    queryFn: () => AdminExchangeApi.list({ status: status || undefined, page }).then((r) => r.data),
  })

  const setParam = (key: string, val: string) => {
    const p = new URLSearchParams(searchParams.toString())
    if (val) p.set(key, val); else p.delete(key)
    if (key !== 'page') p.delete('page')
    router.push(`${pathname}?${p.toString()}`)
  }

  const exchanges: ExchangeRequest[] = data?.data ?? data ?? []

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Transactions</h1>
        <p className="text-sm text-muted mt-0.5">Full ledger across every status — read-only view for auditing. Filter below.</p>
      </div>

      <div className="bg-white border border-paper2 rounded-lg p-4 flex flex-col sm:flex-row gap-3 mt-4">
        <select value={status} onChange={(e) => setParam('status', e.target.value)}
          className="border border-paper2 rounded-md px-3 h-10 text-sm outline-none focus:border-gold bg-white">
          <option value="">All statuses</option>
          <option value="pending">Pending</option>
          <option value="approved">Approved</option>
          <option value="completed">Completed</option>
          <option value="rejected">Rejected</option>
        </select>
      </div>

      <div className="bg-white border border-paper2 rounded-lg overflow-hidden mt-4">
        <div className="overflow-x-auto">
          <table className="w-full text-sm min-w-[820px]">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
                <th className="font-medium px-5 py-3">Transaction ID</th>
                <th className="font-medium px-5 py-3">User</th>
                <th className="font-medium px-5 py-3">Route</th>
                <th className="font-medium px-5 py-3">Amount</th>
                <th className="font-medium px-5 py-3">Status</th>
                <th className="font-medium px-5 py-3">Date</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading
                ? Array.from({ length: 6 }).map((_, i) => <TableRowSkeleton key={i} cols={6} />)
                : exchanges.length === 0
                  ? <tr><td colSpan={6} className="px-5 py-10 text-center text-sm text-muted">No transactions match.</td></tr>
                  : exchanges.map((ex) => (
                    <tr key={ex.id} className="hover:bg-paper/50">
                      <td className="px-5 py-3 font-mono text-xs text-muted">{ex.reference || ex.id}</td>
                      <td className="px-5 py-3">{ex.user?.name ?? '—'}</td>
                      <td className="px-5 py-3 font-mono">{(ex.from_currency as any)?.code ?? ex.from_currency} → {(ex.to_currency as any)?.code ?? ex.to_currency}</td>
                      <td className="px-5 py-3 font-mono font-tab">{ex.amount}</td>
                      <td className="px-5 py-3"><StatusStamp status={ex.status} /></td>
                      <td className="px-5 py-3 text-muted font-mono text-xs">
                        {new Date(ex.created_at).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}
                      </td>
                    </tr>
                  ))
              }
            </tbody>
          </table>
        </div>

        {data?.meta && data.meta.last_page > 1 && (
          <div className="flex items-center justify-between px-5 py-3 border-t border-paper2 text-sm">
            <p className="text-muted text-xs">Page {data.meta.current_page} of {data.meta.last_page} · {data.meta.total} total</p>
            <div className="flex gap-2">
              <button disabled={page <= 1} onClick={() => setParam('page', String(page - 1))}
                className="px-3 py-1.5 border border-paper2 rounded-md text-xs disabled:opacity-40 hover:bg-paper transition-colors">Prev</button>
              <button disabled={page >= data.meta.last_page} onClick={() => setParam('page', String(page + 1))}
                className="px-3 py-1.5 border border-paper2 rounded-md text-xs disabled:opacity-40 hover:bg-paper transition-colors">Next</button>
            </div>
          </div>
        )}
      </div>
    </>
  )
}

export default function AdminTransactionsPage() {
  return (
    <Suspense fallback={<p className="text-sm text-muted">Loading transactions…</p>}>
      <AdminTransactionsContent />
    </Suspense>
  )
}
