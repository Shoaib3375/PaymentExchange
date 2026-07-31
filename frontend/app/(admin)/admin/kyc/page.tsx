'use client'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminKycApi } from '@/lib/api/admin'
import StatusStamp from '@/components/shared/StatusStamp'
import { CardSkeleton } from '@/components/shared/Skeleton'

export default function AdminKycPage() {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery({ queryKey: ['admin-kyc'], queryFn: () => AdminKycApi.list().then((r) => r.data.data ?? r.data) })
  
  const approve = useMutation({
    mutationFn: (id: string) => AdminKycApi.approve(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-kyc'] }); toast.success('KYC approved') },
    onError: () => toast.error('Failed to approve')
  })
  
  const reject = useMutation({
    mutationFn: (id: string) => AdminKycApi.reject(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-kyc'] }); toast.success('KYC rejected') },
    onError: () => toast.error('Failed to reject')
  })
  
  const docs = Array.isArray(data) ? data : []

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">KYC Review</h1>
        <p className="text-sm text-muted mt-0.5">Approve or reject submitted identity documents. Updates the user's record instantly.</p>
      </div>
      
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mt-4">
        {isLoading ? Array.from({ length: 4 }).map((_, i) => <CardSkeleton key={i} />) :
        docs.length === 0 ? <p className="text-sm text-muted">No KYC submissions found.</p> :
        docs.map((d: { id: number; user: { name: string }; type: string; submitted_at: string; status: string }) => (
          <div key={d.id} className="bg-white border border-paper2 rounded-lg p-5">
            <div className="flex items-start justify-between mb-3">
              <div>
                <p className="font-medium text-sm">{d.user?.name ?? '—'}</p>
                <p className="text-xs text-muted mt-0.5">{d.type}</p>
              </div>
              <StatusStamp status={d.status} />
            </div>
            
            <p className="text-xs text-muted mb-4">
              Submitted {new Date(d.submitted_at).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })}
            </p>
            
            {d.status === 'Pending' ? (
              <div className="flex gap-2">
                <button onClick={() => approve.mutate(String(d.id))} disabled={approve.isPending}
                  className="flex-1 text-xs font-medium bg-emerald text-white py-2 rounded-md hover:bg-emerald/90 transition-colors disabled:opacity-60">
                  {approve.isPending ? '...' : 'Approve'}
                </button>
                <button onClick={() => reject.mutate(String(d.id))} disabled={reject.isPending}
                  className="flex-1 text-xs font-medium bg-brick text-white py-2 rounded-md hover:bg-brick/90 transition-colors disabled:opacity-60">
                  {reject.isPending ? '...' : 'Reject'}
                </button>
              </div>
            ) : (
              <p className="text-xs text-muted">No action needed.</p>
            )}
          </div>
        ))}
      </div>
    </>
  )
}
