'use client'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminExchangeApi } from '@/lib/api/admin'
import StatusStamp from '@/components/shared/StatusStamp'
import { TableRowSkeleton } from '@/components/shared/Skeleton'
import type { ExchangeRequest } from '@/lib/types'

export default function AdminExchangesPage() {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery({
    queryKey: ['admin-exchanges'],
    queryFn: () => AdminExchangeApi.list().then((r) => r.data),
  })

  const mutate = (fn: (id: string) => Promise<unknown>, label: string) =>
    useMutation({
      mutationFn: fn,
      onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-exchanges'] }); toast.success(`Exchange ${label}`) },
      onError: () => toast.error(`Failed to ${label}`),
    })

  // eslint-disable-next-line react-hooks/rules-of-hooks
  const approve = mutate(AdminExchangeApi.approve, 'approved')
  // eslint-disable-next-line react-hooks/rules-of-hooks
  const reject = mutate(AdminExchangeApi.reject, 'rejected')
  // eslint-disable-next-line react-hooks/rules-of-hooks
  const complete = mutate(AdminExchangeApi.complete, 'completed')

  const exchanges: ExchangeRequest[] = data?.data ?? data ?? []

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Exchange Requests</h1>
        <p className="text-sm text-muted mt-0.5">{data?.meta?.total ?? exchanges.length} total</p>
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
                <th className="font-medium px-5 py-3">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading ? Array.from({ length: 5 }).map((_, i) => <TableRowSkeleton key={i} cols={7} />) :
              exchanges.length === 0 ? <tr><td colSpan={7} className="px-5 py-10 text-center text-sm text-muted">No exchanges.</td></tr> :
              exchanges.map((ex) => (
                <tr key={ex.id} className="hover:bg-paper/50">
                  <td className="px-5 py-3 font-mono text-xs text-muted">{ex.reference}</td>
                  <td className="px-5 py-3 font-medium">{ex.from_currency} → {ex.to_currency}</td>
                  <td className="px-5 py-3 font-mono font-tab">{ex.amount}</td>
                  <td className="px-5 py-3 font-mono text-muted">{ex.fee}</td>
                  <td className="px-5 py-3"><StatusStamp status={ex.status} /></td>
                  <td className="px-5 py-3 text-muted font-mono text-xs">{new Date(ex.created_at).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}</td>
                  <td className="px-5 py-3">
                    <div className="flex gap-2">
                      {ex.status === 'Pending' && <>
                        <button onClick={() => approve.mutate(String(ex.id))} className="text-xs font-medium text-emerald hover:underline">Approve</button>
                        <button onClick={() => reject.mutate(String(ex.id))} className="text-xs font-medium text-brick hover:underline">Reject</button>
                      </>}
                      {ex.status === 'Approved' && (
                        <button onClick={() => complete.mutate(String(ex.id))} className="text-xs font-medium text-gold hover:underline">Complete</button>
                      )}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </>
  )
}
