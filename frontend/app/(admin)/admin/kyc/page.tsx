'use client'
import { useState, useEffect } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { API_BASE } from '@/lib/api/base'
import { createPortal } from 'react-dom'
import { AdminKycApi } from '@/lib/api/admin'
import StatusStamp from '@/components/shared/StatusStamp'
import { CardSkeleton } from '@/components/shared/Skeleton'

// ── Types ─────────────────────────────────────────────────────────────────────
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

type GuestDoc = {
  id: number
  reference: string
  full_name: string
  email: string
  status: string
  give_currency: string
  receive_currency: string
  amount: string
  submitted_at: string
  id_document_url: string | null
  payment_proof_url: string | null
}

type PageTab = 'users' | 'guests'

// ── Helpers ───────────────────────────────────────────────────────────────────
function fmt(date?: string) {
  if (!date) return '—'
  return new Date(date).toLocaleDateString('en-US', {
    month: 'short', day: 'numeric', year: 'numeric',
    hour: '2-digit', minute: '2-digit',
  })
}

function Row({ label, value }: { label: string; value?: string | null }) {
  return (
    <div className="flex gap-3 py-2 border-b border-paper2 last:border-0">
      <span className="text-xs text-muted w-32 shrink-0">{label}</span>
      <span className="text-xs font-mono break-all">{value ?? '—'}</span>
    </div>
  )
}

// ── Proxy fetch helper (avoids CORS — runs same-origin via Next.js API route) ─
function fetchViaProxy(backendUrl: string): Promise<string | null> {
  const proxyUrl = `/api/admin-file?url=${encodeURIComponent(backendUrl)}`
  return fetch(proxyUrl)
    .then((r) => { if (!r.ok) throw new Error(`HTTP ${r.status}`); return r.blob() })
    .then((blob) => URL.createObjectURL(blob))
    .catch(() => null)
}

// ── File preview widget ───────────────────────────────────────────────────────
function FileThumb({ url, label }: { url: string | null; label: string }) {
  const [objectUrl, setObjectUrl] = useState<string | null>(null)
  const [loading, setLoading]     = useState(false)
  const [modal, setModal]         = useState(false)

  useEffect(() => {
    if (!url) return
    setLoading(true)
    fetchViaProxy(url).then((u) => { setObjectUrl(u); setLoading(false) })
    return () => { if (objectUrl) URL.revokeObjectURL(objectUrl) }
  }, [url])

  if (!url)      return <p className="text-xs text-muted">No file uploaded</p>
  if (loading)   return <div className="h-8 w-32 bg-paper2 rounded animate-pulse" />
  if (!objectUrl) return <p className="text-xs text-brick">Failed to load</p>

  return (
    <>
      <button
        onClick={() => setModal(true)}
        className="inline-flex items-center gap-1.5 text-xs font-medium text-emerald border border-emerald/30 px-3 py-1.5 rounded-md hover:bg-emerald/5 transition-colors"
      >
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
          <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>
        </svg>
        View {label}
      </button>

      {modal && createPortal(
        <div className="fixed inset-0 bg-black/50 z-[60] flex items-center justify-center p-4" onClick={() => setModal(false)}>
          <div className="bg-white rounded-lg max-w-2xl w-full max-h-[85vh] overflow-auto shadow-xl" onClick={(e) => e.stopPropagation()}>
            <div className="flex items-center justify-between p-4 border-b border-paper2 sticky top-0 bg-white">
              <h2 className="text-sm font-semibold">{label}</h2>
              <button onClick={() => setModal(false)} className="p-1 rounded hover:bg-paper2">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M18 6L6 18M6 6l12 12"/></svg>
              </button>
            </div>
            <div className="p-4 bg-paper2 flex items-center justify-center min-h-[300px]">
              <img src={objectUrl} alt={label} className="max-w-full max-h-[60vh] object-contain rounded" />
            </div>
          </div>
        </div>,
        document.body
      )}
    </>
  )
}

// ── User KYC tab ──────────────────────────────────────────────────────────────
function UserKycTab() {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery({
    queryKey: ['admin-kyc'],
    queryFn: () => AdminKycApi.list().then((r) => r.data.data ?? r.data),
  })

  const [selected, setSelected]       = useState<Doc | null>(null)
  const [rejectReason, setRejectReason] = useState('')
  const [showReject, setShowReject]   = useState(false)
  const [fileUrl, setFileUrl]         = useState<string | null>(null)

  useEffect(() => {
    if (!selected?.file_path) { setFileUrl(null); return }
    const url = `${API_BASE}/admin/files/local/${btoa(selected.file_path)}`
    fetchViaProxy(url).then(setFileUrl)
    return () => { setFileUrl(null) }
  }, [selected?.file_path])

  const approve = useMutation({
    mutationFn: (id: string) => AdminKycApi.approve(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-kyc'] }); toast.success('KYC approved'); setSelected(null) },
    onError: () => toast.error('Failed to approve'),
  })
  const reject = useMutation({
    mutationFn: (id: string) => AdminKycApi.reject(id, rejectReason),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-kyc'] })
      toast.success('KYC rejected')
      setSelected(null); setShowReject(false); setRejectReason('')
    },
    onError: () => toast.error('Failed to reject'),
  })

  const docs: Doc[] = Array.isArray(data) ? data : []

  return (
    <>
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mt-4">
        {isLoading
          ? Array.from({ length: 4 }).map((_, i) => <CardSkeleton key={i} />)
          : docs.length === 0
            ? <p className="text-sm text-muted col-span-3">No KYC submissions found.</p>
            : docs.map((d) => (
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
                  {d.status === 'pending' && <>
                    <button onClick={() => approve.mutate(String(d.id))} disabled={approve.isPending}
                      className="flex-1 text-xs font-medium bg-emerald text-white py-2 rounded-md hover:bg-emerald/90 disabled:opacity-60">
                      Approve
                    </button>
                    <button onClick={() => { setSelected(d); setShowReject(true) }} disabled={reject.isPending}
                      className="flex-1 text-xs font-medium bg-brick text-white py-2 rounded-md hover:bg-brick/90 disabled:opacity-60">
                      Reject
                    </button>
                  </>}
                </div>
              </div>
            ))
        }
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
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-2">Document</p>
                <div className="bg-paper rounded-md px-3">
                  <Row label="Type" value={selected.type} />
                  <Row label="Status" value={selected.status} />
                  <Row label="Submitted" value={fmt(selected.submitted_at)} />
                  <Row label="Reviewed at" value={fmt(selected.reviewed_at)} />
                  {selected.rejection_reason && <Row label="Reject reason" value={selected.rejection_reason} />}
                </div>
              </div>
              {selected.file_path && (
                <div>
                  <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-2">File</p>
                  {fileUrl ? (
                    /\.(jpg|jpeg|png|webp)$/i.test(selected.file_path) ? (
                      <img src={fileUrl} alt="KYC document" className="w-full rounded-md border border-paper2 object-contain max-h-64" />
                    ) : (
                      <a href={fileUrl} download target="_blank" rel="noreferrer"
                        className="inline-flex items-center gap-2 text-xs font-medium border border-ink/20 px-3 py-2 rounded-md hover:bg-paper">
                        View document
                      </a>
                    )
                  ) : <p className="text-xs text-muted">Loading…</p>}
                </div>
              )}
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-2">User</p>
                <div className="bg-paper rounded-md px-3">
                  <Row label="Name" value={selected.user?.name} />
                  <Row label="Username" value={selected.user?.username} />
                  <Row label="Email" value={selected.user?.email} />
                  <Row label="Country" value={selected.user?.country} />
                  <Row label="KYC status" value={selected.user?.kyc_status} />
                  <Row label="Registered" value={fmt(selected.user?.created_at)} />
                </div>
              </div>
              {selected.status === 'pending' && (
                <div className="space-y-3 pt-2 border-t border-paper2">
                  {!showReject ? (
                    <div className="flex gap-2">
                      <button onClick={() => approve.mutate(String(selected.id))} disabled={approve.isPending}
                        className="flex-1 text-sm font-medium bg-emerald text-white py-2.5 rounded-md hover:bg-emerald/90 disabled:opacity-60">
                        {approve.isPending ? 'Approving…' : 'Approve'}
                      </button>
                      <button onClick={() => setShowReject(true)}
                        className="flex-1 text-sm font-medium bg-brick text-white py-2.5 rounded-md hover:bg-brick/90">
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
                          className="flex-1 text-sm font-medium border border-ink/20 py-2.5 rounded-md hover:bg-paper">
                          Cancel
                        </button>
                        <button onClick={() => reject.mutate(String(selected.id))}
                          disabled={reject.isPending || !rejectReason.trim()}
                          className="flex-1 text-sm font-medium bg-brick text-white py-2.5 rounded-md disabled:opacity-60">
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

// ── Guest Documents tab ───────────────────────────────────────────────────────
function GuestDocumentsTab() {
  const { data, isLoading } = useQuery({
    queryKey: ['admin-kyc-guest'],
    queryFn: () => AdminKycApi.guestDocuments().then((r) => r.data.data ?? r.data),
  })

  const [selected, setSelected] = useState<GuestDoc | null>(null)

  const guests: GuestDoc[] = Array.isArray(data) ? data : []

  const statusColor = (s: string) => {
    if (s === 'completed') return 'bg-emerald/10 text-emerald'
    if (s === 'rejected')  return 'bg-brick/10 text-brick'
    if (s === 'approved')  return 'bg-sky-100 text-sky-700'
    return 'bg-gold/10 text-goldDark'
  }

  return (
    <>
      {/* Info banner */}
      <div className="mt-4 mb-3 flex items-start gap-2 bg-gold/10 border border-gold/20 rounded-lg px-4 py-3">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#C9A227" strokeWidth="2" className="mt-0.5 shrink-0">
          <circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/>
        </svg>
        <p className="text-xs text-muted">
          These are ID documents uploaded by <strong>guest exchange</strong> customers — not registered user KYC.
          View the exchange details in <a href="/admin/exchanges" className="text-emerald underline">Exchanges</a> to approve or reject the exchange itself.
        </p>
      </div>

      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
        {isLoading
          ? Array.from({ length: 4 }).map((_, i) => <CardSkeleton key={i} />)
          : guests.length === 0
            ? <p className="text-sm text-muted col-span-3">No guest document submissions found.</p>
            : guests.map((g) => (
              <div key={g.id} className="bg-white border border-paper2 rounded-lg p-5">
                <div className="flex items-start justify-between mb-2">
                  <div>
                    <p className="font-medium text-sm">{g.full_name}</p>
                    <p className="text-xs text-muted mt-0.5">{g.email}</p>
                  </div>
                  <span className={`text-[10px] font-semibold uppercase px-2 py-0.5 rounded-full ${statusColor(g.status)}`}>
                    {g.status.replace(/_/g, ' ')}
                  </span>
                </div>
                <p className="text-xs font-mono text-muted mb-1">{g.reference}</p>
                <p className="text-xs text-muted mb-1">
                  {g.amount} {g.give_currency} → {g.receive_currency}
                </p>
                <p className="text-xs text-muted mb-4">Submitted {fmt(g.submitted_at)}</p>
                <button
                  onClick={() => setSelected(g)}
                  className="w-full text-xs font-medium border border-ink/20 py-2 rounded-md hover:bg-paper transition-colors"
                >
                  View Documents
                </button>
              </div>
            ))
        }
      </div>

      {/* Guest document detail modal */}
      {selected && createPortal(
        <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
          <div className="bg-white rounded-lg w-full max-w-lg max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between px-5 py-4 border-b border-paper2">
              <div>
                <h3 className="font-display font-semibold">Guest Documents</h3>
                <p className="text-xs font-mono text-muted mt-0.5">{selected.reference}</p>
              </div>
              <button onClick={() => setSelected(null)}
                className="w-8 h-8 rounded-md hover:bg-paper flex items-center justify-center">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M18 6L6 18M6 6l12 12"/></svg>
              </button>
            </div>

            <div className="p-5 space-y-5">
              {/* Guest info */}
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-2">Guest Info</p>
                <div className="bg-paper rounded-md px-3">
                  <Row label="Full name"   value={selected.full_name} />
                  <Row label="Email"       value={selected.email} />
                  <Row label="Status"      value={selected.status.replace(/_/g, ' ')} />
                  <Row label="Exchange"    value={`${selected.amount} ${selected.give_currency} → ${selected.receive_currency}`} />
                  <Row label="Submitted"   value={fmt(selected.submitted_at)} />
                </div>
              </div>

              {/* ID Document */}
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-2">ID Document</p>
                <FileThumb url={selected.id_document_url} label="ID Document" />
              </div>

              {/* Payment Proof */}
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-2">Payment Proof</p>
                <FileThumb url={selected.payment_proof_url} label="Payment Proof" />
              </div>

              <div className="pt-2 border-t border-paper2">
                <a
                  href="/admin/exchanges"
                  className="block w-full text-center text-sm font-medium bg-ink text-white py-2.5 rounded-md hover:bg-ink/90 transition-colors"
                >
                  Go to Exchange Request →
                </a>
              </div>
            </div>
          </div>
        </div>,
        document.body
      )}
    </>
  )
}

// ── Page ──────────────────────────────────────────────────────────────────────
export default function AdminKycPage() {
  const [pageTab, setPageTab] = useState<PageTab>('users')

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">KYC Review</h1>
        <p className="text-sm text-muted mt-0.5">Approve or reject submitted identity documents.</p>
      </div>

      {/* Tab bar */}
      <div role="tablist" className="inline-flex bg-white border border-paper2 rounded-md p-1 mt-4">
        <button
          role="tab"
          aria-selected={pageTab === 'users'}
          onClick={() => setPageTab('users')}
          className="tab-btn px-4 py-2 rounded-[5px] text-sm font-medium transition-colors aria-[selected=true]:bg-ink aria-[selected=true]:text-white text-muted hover:text-ink"
        >
          User KYC
        </button>
        <button
          role="tab"
          aria-selected={pageTab === 'guests'}
          onClick={() => setPageTab('guests')}
          className="tab-btn px-4 py-2 rounded-[5px] text-sm font-medium transition-colors aria-[selected=true]:bg-ink aria-[selected=true]:text-white text-muted hover:text-ink"
        >
          Guest Documents
        </button>
      </div>

      {pageTab === 'users'  && <UserKycTab />}
      {pageTab === 'guests' && <GuestDocumentsTab />}
    </>
  )
}
