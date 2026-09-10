'use client'
import { Suspense } from 'react'
import { useSearchParams, useRouter, usePathname } from 'next/navigation'
import { useExchangeRequests } from '@/lib/hooks'
import StatusStamp from '@/components/shared/StatusStamp'
import { TableRowSkeleton } from '@/components/shared/Skeleton'
import type { ExchangeRequest } from '@/lib/types'
import { currencyCode } from '@/lib/types'

const STATUSES = ['', 'Pending', 'Approved', 'Completed', 'Rejected']

function TransactionsContent() {
  const searchParams = useSearchParams()
  const router = useRouter()
  const pathname = usePathname()
  const status = searchParams.get('status') ?? ''
  const page = Number(searchParams.get('page') ?? 1)

  const { data, isLoading } = useExchangeRequests({ status: status || undefined, page })

  const setParam = (key: string, val: string) => {
    const p = new URLSearchParams(searchParams.toString())
    if (val) p.set(key, val); else p.delete(key)
    if (key !== 'page') p.delete('page')
    router.push(`${pathname}?${p.toString()}`)
  }

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Transactions</h1>
        <p className="text-sm text-muted mt-0.5">All your exchange requests</p>
      </div>

      {/* Filters */}
      <div className="flex flex-wrap gap-2">
        {STATUSES.map((s) => (
          <button key={s} onClick={() => setParam('status', s)}
            className={`text-xs font-mono px-3 py-1.5 rounded-full border transition-colors ${status === s ? 'bg-ink text-white border-ink' : 'border-paper2 text-muted hover:border-ink'}`}>
            {s || 'All'}
          </button>
        ))}
      </div>

      <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
                <th className="font-medium px-5 py-3">Reference</th>
                <th className="font-medium px-5 py-3">Pair</th>
                <th className="font-medium px-5 py-3">Amount</th>
                <th className="font-medium px-5 py-3">Fee</th>
                <th className="font-medium px-5 py-3">Status</th>
                <th className="font-medium px-5 py-3">Date</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading ? (
                Array.from({ length: 5 }).map((_, i) => <TableRowSkeleton key={i} cols={6} />)
              ) : data?.data?.length === 0 ? (
                <tr><td colSpan={6} className="px-5 py-10 text-center text-sm text-muted">No transactions match.</td></tr>
              ) : data?.data?.map((ex: ExchangeRequest) => (
                <tr key={ex.id} className="hover:bg-paper/50">
                  <td className="px-5 py-3 font-mono text-xs text-muted">{ex.reference}</td>
                  <td className="px-5 py-3 font-medium">{currencyCode(ex.from_currency)} → {currencyCode(ex.to_currency)}</td>
                  <td className="px-5 py-3 font-mono font-tab">{ex.amount}</td>
                  <td className="px-5 py-3 font-mono text-muted">{ex.fee}</td>
                  <td className="px-5 py-3"><StatusStamp status={ex.status} /></td>
                  <td className="px-5 py-3 text-muted font-mono text-xs">{new Date(ex.created_at).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>

        {/* Pagination */}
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

export default function TransactionsPage() {
  return (
    <Suspense fallback={<p className="text-sm text-muted">Loading transactions…</p>}>
      <TransactionsContent />
    </Suspense>
  )
}
