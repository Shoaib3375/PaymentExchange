'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminExchangeApi } from '@/lib/api/admin'
import { TableRowSkeleton } from '@/components/shared/Skeleton'
import type { ExchangeRequest } from '@/lib/types'

const TABS = ['Pending', 'Approved', 'Completed', 'Rejected'] as const

export default function AdminExchangesPage() {
  const qc = useQueryClient()
  const [tab, setTab] = useState<string>('Pending')

  const { data, isLoading } = useQuery({
    queryKey: ['admin-exchanges', tab],
    queryFn: () => AdminExchangeApi.list({ status: tab }).then((r) => r.data.data ?? r.data),
  })

  const approve = useMutation({
    mutationFn: (id: string) => AdminExchangeApi.approve(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-exchanges'] }); toast.success('Exchange approved') },
    onError: () => toast.error('Failed to approve'),
  })
  const reject = useMutation({
    mutationFn: (id: string) => AdminExchangeApi.reject(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-exchanges'] }); toast.success('Exchange rejected') },
    onError: () => toast.error('Failed to reject'),
  })
  const complete = useMutation({
    mutationFn: (id: string) => AdminExchangeApi.complete(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-exchanges'] }); toast.success('Exchange completed') },
    onError: () => toast.error('Failed to complete'),
  })

  const exchanges: ExchangeRequest[] = Array.isArray(data) ? data : []

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Exchange Requests</h1>
        <p className="text-sm text-muted mt-0.5">Approve, reject, or complete — updates instantly.</p>
      </div>

      <div role="tablist" className="inline-flex bg-white border border-paper2 rounded-md p-1 mt-4">
        {TABS.map((t) => (
          <button key={t} onClick={() => setTab(t)}
            aria-selected={tab === t}
            className="tab-btn px-4 py-2 rounded-[5px] text-sm font-medium transition-colors aria-[selected=true]:bg-ink aria-[selected=true]:text-white text-muted hover:text-ink">
            {t}
          </button>
        ))}
      </div>

      <div className="bg-white border border-paper2 rounded-lg overflow-hidden mt-4">
        <div className="overflow-x-auto">
          <table className="w-full text-sm min-w-[920px]">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
                <th className="font-medium px-5 py-3">Transaction ID</th>
                <th className="font-medium px-5 py-3">User</th>
                <th className="font-medium px-5 py-3">From</th>
                <th className="font-medium px-5 py-3">To</th>
                <th className="font-medium px-5 py-3">Amount</th>
                <th className="font-medium px-5 py-3">Fee</th>
                <th className="font-medium px-5 py-3">Method</th>
                <th className="font-medium px-5 py-3">Date</th>
                <th className="font-medium px-5 py-3 text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading ? Array.from({ length: 5 }).map((_, i) => <TableRowSkeleton key={i} cols={9} />) :
              exchanges.length === 0
                ? <tr><td colSpan={9} className="px-5 py-10 text-center text-sm text-muted">No requests in this status.</td></tr>
                : exchanges.map((ex) => (
                  <tr key={ex.id} className="hover:bg-paper/50">
                    <td className="px-5 py-3 font-mono text-xs text-muted">{ex.reference || ex.id}</td>
                    <td className="px-5 py-3">{ex.user?.name ?? '—'}</td>
                    <td className="px-5 py-3 font-mono">{ex.from_currency}</td>
                    <td className="px-5 py-3 font-mono">{ex.to_currency}</td>
                    <td className="px-5 py-3 font-mono font-tab">{ex.amount}</td>
                    <td className="px-5 py-3 font-mono text-muted">{ex.fee}</td>
                    <td className="px-5 py-3 text-muted">{ex.payment_method}</td>
                    <td className="px-5 py-3 text-muted font-mono text-xs">
                      {new Date(ex.created_at).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}
                    </td>
                    <td className="px-5 py-3 text-right whitespace-nowrap">
                      {ex.status === 'Pending' && <>
                        <button onClick={() => approve.mutate(String(ex.id))} className="text-xs font-medium text-emerald hover:underline mr-2">Approve</button>
                        <button onClick={() => reject.mutate(String(ex.id))} className="text-xs font-medium text-brick hover:underline">Reject</button>
                      </>}
                      {ex.status === 'Approved' && <>
                        <button onClick={() => complete.mutate(String(ex.id))} className="text-xs font-medium text-emerald hover:underline mr-2">Complete</button>
                        <button onClick={() => reject.mutate(String(ex.id))} className="text-xs font-medium text-brick hover:underline">Reject</button>
                      </>}
                      {(ex.status === 'Completed' || ex.status === 'Rejected') && <span className="text-xs text-muted">—</span>}
                    </td>
                  </tr>
                ))
              }
            </tbody>
          </table>
        </div>
      </div>
    </>
  )
}
