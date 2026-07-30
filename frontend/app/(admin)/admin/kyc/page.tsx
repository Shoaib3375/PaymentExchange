'use client'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminKycApi } from '@/lib/api/admin'
import StatusStamp from '@/components/shared/StatusStamp'
import { TableRowSkeleton } from '@/components/shared/Skeleton'

export default function AdminKycPage() {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery({ queryKey: ['admin-kyc'], queryFn: () => AdminKycApi.list().then((r) => r.data) })
  const approve = useMutation({ mutationFn: (id: string) => AdminKycApi.approve(id), onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-kyc'] }); toast.success('KYC approved') }, onError: () => toast.error('Failed') })
  const reject = useMutation({ mutationFn: (id: string) => AdminKycApi.reject(id), onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-kyc'] }); toast.success('KYC rejected') }, onError: () => toast.error('Failed') })
  const docs = data?.data ?? data ?? []

  return (
    <>
      <div><h1 className="font-display text-2xl font-semibold tracking-tight">KYC Review</h1></div>
      <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead><tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
              <th className="font-medium px-5 py-3">User</th><th className="font-medium px-5 py-3">Document</th><th className="font-medium px-5 py-3">Submitted</th><th className="font-medium px-5 py-3">Status</th><th className="font-medium px-5 py-3">Actions</th>
            </tr></thead>
            <tbody className="divide-y divide-paper2">
              {isLoading ? Array.from({ length: 4 }).map((_, i) => <TableRowSkeleton key={i} cols={5} />) :
              docs.length === 0 ? <tr><td colSpan={5} className="px-5 py-10 text-center text-sm text-muted">No KYC submissions.</td></tr> :
              docs.map((d: { id: number; user: { name: string }; type: string; submitted_at: string; status: string }) => (
                <tr key={d.id} className="hover:bg-paper/50">
                  <td className="px-5 py-3 font-medium">{d.user?.name ?? '—'}</td>
                  <td className="px-5 py-3 text-muted">{d.type}</td>
                  <td className="px-5 py-3 text-muted font-mono text-xs">{new Date(d.submitted_at).toLocaleDateString()}</td>
                  <td className="px-5 py-3"><StatusStamp status={d.status} /></td>
                  <td className="px-5 py-3">
                    {d.status === 'Pending' && <div className="flex gap-2">
                      <button onClick={() => approve.mutate(String(d.id))} className="text-xs font-medium text-emerald hover:underline">Approve</button>
                      <button onClick={() => reject.mutate(String(d.id))} className="text-xs font-medium text-brick hover:underline">Reject</button>
                    </div>}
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
