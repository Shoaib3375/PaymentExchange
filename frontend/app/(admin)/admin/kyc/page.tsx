'use client'
import { useState, useEffect } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { createPortal } from 'react-dom'
import { AdminKycApi } from '@/lib/api/admin'
import StatusStamp from '@/components/shared/StatusStamp'
import { CardSkeleton } from '@/components/shared/Skeleton'

type Doc = {
  id: number
  type: string
  file_path: string
  status: string
  rejection_reason?: string
  submitted_at: string
  reviewed_at?: string
  reviewed_by?: string
  user?: {
    id: number; name: string; username: string; email: string
    phone: string; country: string; kyc_status: string; created_at: string
  }
}

function fmt(date?: string) {
  if (!date) return '—'
  return new Date(date).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}

function Row({ label, value }: { label: string; value?: string | null }) {
  return (
    <div className="flex gap-3 py-2 border-b border-paper2 last:border-0">
      <span className="text-xs text-muted w-32 shrink-0">{label}</span>
      <span className="text-xs font-mono break-all">{value ?? '—'}</span>
    </div>
  )
}

export default function AdminKycPage() {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery({
    queryKey: ['admin-kyc'],
    queryFn: () => AdminKycApi.list().then((r) => r.data.data ?? r.data),
  })

  const [selected, setSelected] = useState<Doc | null>(null)
  const [rejectReason, setRejectReason] = useState('')
  const [showReject, setShowReject] = useState(false)
  const [fileUrl, setFileUrl] = useState<string | null>(null)

  useEffect(() => {
    if (!selected?.file_path) { setFileUrl(null); return }
    const url = `${process.env.NEXT_PUBLIC_API_BASE_URL}/admin/files/local/${btoa(selected.file_path)}`
    const token = localStorage.getItem('auth_token')
    fetch(url, { headers: { Authorization: `Bearer ${token}` } })
      .then((r) => r.blob())
      .then((blob) => setFileUrl(URL.createObjectURL(blob)))
      .catch(() => setFileUrl(null))
    return () => { setFileUrl(null) }
  }, [selected?.file_path])

  const approve = useMutation({
    mutationFn: (id: string) => AdminKycApi.approve(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-kyc'] }); toast.success('KYC approved'); setSelected(null) },
    onError: () => toast.error('Failed to approve'),
  })

  const reject = useMutation({
    mutationFn: (id: string) => AdminKycApi.reject(id, rejectReason),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-kyc'] }); toast.success('KYC rejected'); setSelected(null); setShowReject(false); setRejectReason('') },
    onError: () => toast.error('Failed to reject'),
  })

  const docs: Doc[] = Array.isArray(data) ? data : []

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">KYC Review</h1>
        <p className="text-sm text-muted mt-0.5">Approve or reject submitted identity documents.</p>
      </div>

      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mt-4">
        {isLoading ? Array.from({ length: 4 }).map((_, i) => <CardSkeleton key={i} />) :
        docs.length === 0 ? <p className="text-sm text-muted">No KYC submissions found.</p> :
        docs.map((d) => (
          <div key={d.id} className="bg-white border border-paper2 rounded-lg p-5">
            <div className="flex items-start justify-between mb-3">
              <div>
                <p className="font-medium text-sm">{d.user?.name ?? '—'}</p>
                <p className="text-xs text-muted mt-0.5">{d.type}</p>
              </div>
              <StatusStamp status={d.status} />
            </div>
            <p className="text-xs text-muted mb-4">Submitted {fmt(d.submitted_at)}</p>
            <div className="flex gap-2">
              <button onClick={() => setSelected(d)}
                className="flex-1 text-xs font-medium border border-ink/20 py-2 rounded-md hover:bg-paper transition-colors">
                Details
              </button>
              {d.status === 'pending' && (
                <>
                  <button onClick={() => approve.mutate(String(d.id))} disabled={approve.isPending}
                    className="flex-1 text-xs font-medium bg-emerald text-white py-2 rounded-md hover:bg-emerald/90 transition-colors disabled:opacity-60">
                    Approve
                  </button>
                  <button onClick={() => { setSelected(d); setShowReject(true) }} disabled={reject.isPending}
                    className="flex-1 text-xs font-medium bg-brick text-white py-2 rounded-md hover:bg-brick/90 transition-colors disabled:opacity-60">
                    Reject
                  </button>
                </>
              )}
            </div>
          </div>
        ))}
      </div>

      {/* Details modal */}
      {selected && createPortal(
        <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
          <div className="bg-white rounded-lg w-full max-w-lg max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between px-5 py-4 border-b border-paper2">
              <h3 className="font-display font-semibold">KYC Document #{selected.id}</h3>
              <button onClick={() => { setSelected(null); setShowReject(false); setRejectReason('') }}
                className="w-8 h-8 rounded-md hover:bg-paper flex items-center justify-center">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M18 6L6 18M6 6l12 12"/></svg>
              </button>
            </div>

            <div className="p-5 space-y-5">
              {/* Document info */}
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-2">Document</p>
                <div className="bg-paper rounded-md px-3">
                  <Row label="Type" value={selected.type} />
                  <Row label="Status" value={selected.status} />
                  <Row label="Submitted" value={fmt(selected.submitted_at)} />
                  <Row label="Reviewed at" value={fmt(selected.reviewed_at)} />
                  <Row label="Reviewed by" value={selected.reviewed_by} />
                  {selected.rejection_reason && <Row label="Reject reason" value={selected.rejection_reason} />}
                </div>
              </div>

              {selected.file_path && (
                <div>
                  <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-2">File</p>
                  {fileUrl ? (
                    /\.(jpg|jpeg|png|webp)$/i.test(selected.file_path) ? (
                      <img src={fileUrl} alt="KYC document"
                        className="w-full rounded-md border border-paper2 object-contain max-h-64" />
                    ) : (
                      <a href={fileUrl} download target="_blank" rel="noreferrer"
                        className="inline-flex items-center gap-2 text-xs font-medium border border-ink/20 px-3 py-2 rounded-md hover:bg-paper transition-colors">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><path d="M14 2v6h6"/></svg>
                        View document
                      </a>
                    )
                  ) : (
                    <p className="text-xs text-muted">Loading…</p>
                  )}
                </div>
              )}

              {/* User info */}
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-2">User</p>
                <div className="bg-paper rounded-md px-3">
                  <Row label="Name" value={selected.user?.name} />
                  <Row label="Username" value={selected.user?.username} />
                  <Row label="Email" value={selected.user?.email} />
                  <Row label="Phone" value={selected.user?.phone} />
                  <Row label="Country" value={selected.user?.country} />
                  <Row label="KYC status" value={selected.user?.kyc_status} />
                  <Row label="Registered" value={fmt(selected.user?.created_at)} />
                </div>
              </div>

              {/* Reject form */}
              {selected.status === 'pending' && (
                <div className="space-y-3 pt-2 border-t border-paper2">
                  {!showReject ? (
                    <div className="flex gap-2">
                      <button onClick={() => approve.mutate(String(selected.id))} disabled={approve.isPending}
                        className="flex-1 text-sm font-medium bg-emerald text-white py-2.5 rounded-md hover:bg-emerald/90 transition-colors disabled:opacity-60">
                        {approve.isPending ? 'Approving…' : 'Approve'}
                      </button>
                      <button onClick={() => setShowReject(true)}
                        className="flex-1 text-sm font-medium bg-brick text-white py-2.5 rounded-md hover:bg-brick/90 transition-colors">
                        Reject
                      </button>
                    </div>
                  ) : (
                    <div className="space-y-2">
                      <textarea rows={3} value={rejectReason} onChange={(e) => setRejectReason(e.target.value)}
                        placeholder="Reason for rejection (required)"
                        className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-brick resize-none" />
                      <div className="flex gap-2">
                        <button onClick={() => setShowReject(false)}
                          className="flex-1 text-sm font-medium border border-ink/20 py-2.5 rounded-md hover:bg-paper transition-colors">
                          Cancel
                        </button>
                        <button onClick={() => reject.mutate(String(selected.id))}
                          disabled={reject.isPending || !rejectReason.trim()}
                          className="flex-1 text-sm font-medium bg-brick text-white py-2.5 rounded-md hover:bg-brick/90 transition-colors disabled:opacity-60">
                          {reject.isPending ? 'Rejecting…' : 'Confirm Reject'}
                        </button>
                      </div>
                    </div>
                  )}
                </div>
              )}
            </div>
          </div>
        </div>,
        document.body
      )}
    </>
  )
}
