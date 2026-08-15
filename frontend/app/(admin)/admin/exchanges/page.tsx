'use client'
import { useState, useEffect } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminExchangeApi } from '@/lib/api/admin'
import { TableRowSkeleton } from '@/components/shared/Skeleton'

const TABS = ['pending', 'approved', 'completed', 'rejected'] as const
type Tab = typeof TABS[number]

function currCode(val: unknown): string {
  if (!val) return '—'
  if (typeof val === 'string') return val
  if (typeof val === 'object' && val !== null && 'code' in val) return (val as any).code
  return '—'
}

function Row({ label, value }: { label: string; value: React.ReactNode }) {
  return (
    <div className="flex flex-col gap-0.5">
      <span className="text-[10px] uppercase tracking-wide text-muted font-medium">{label}</span>
      <span className="text-sm text-ink break-all">{value ?? <span className="text-muted">—</span>}</span>
    </div>
  )
}

function FilePreview({ url, label }: { url: string | null; label: string }) {
  const [objectUrl, setObjectUrl] = useState<string | null>(null)
  const [loading, setLoading] = useState(false)

  useEffect(() => {
    if (!url) return
    let localUrl: string | null = null
    setLoading(true)
    fetch(url)
      .then((r) => r.blob())
      .then((blob) => { localUrl = URL.createObjectURL(blob); setObjectUrl(localUrl) })
      .catch(() => setObjectUrl(null))
      .finally(() => setLoading(false))
    return () => { if (localUrl) URL.revokeObjectURL(localUrl) }
  }, [url])

  if (!url) return <div className="text-sm text-muted">No file uploaded</div>
  if (loading) return <div className="h-10 bg-paper2 rounded animate-pulse w-32" />
  if (!objectUrl) return <div className="text-sm text-brick">Failed to load file</div>

  return (
    <div className="mt-1 space-y-2">
      <img
        src={objectUrl}
        alt={label}
        className="max-h-52 rounded-md border border-paper2 object-contain bg-paper"
        onError={(e) => { (e.currentTarget as HTMLImageElement).style.display = 'none'; (e.currentTarget.nextSibling as HTMLElement).style.display = 'inline-flex' }}
      />
      <a href={objectUrl} download={label} target="_blank" rel="noreferrer"
        style={{ display: 'none' }}
        className="inline-flex items-center gap-1.5 text-xs font-medium text-emerald border border-emerald/30 px-3 py-1.5 rounded-md hover:bg-emerald/5 transition-colors">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><path d="M14 2v6h6M16 13H8M16 17H8M10 9H8"/></svg>
        Download {label}
      </a>
    </div>
  )
}

function ExchangeDrawer({ id, onClose, onApprove, onReject, onComplete }: {
  id: string
  onClose: () => void
  onApprove: (id: string) => void
  onReject: (id: string) => void
  onComplete: (id: string) => void
}) {
  const { data, isLoading } = useQuery({
    queryKey: ['admin-exchange-detail', id],
    queryFn: () => AdminExchangeApi.show(id).then((r) => r.data.data ?? r.data),
  })

  const ex = data as any

  return (
    <>
      {/* backdrop */}
      <div className="fixed inset-0 bg-ink/40 z-40" onClick={onClose} />

      {/* drawer */}
      <div className="fixed inset-y-0 right-0 z-50 w-full max-w-lg bg-white shadow-2xl flex flex-col">
        {/* header */}
        <div className="flex items-center justify-between px-6 py-4 border-b border-paper2 shrink-0">
          <div>
            <p className="font-display font-semibold text-base">Exchange Details</p>
            {ex && <p className="text-xs font-mono text-muted mt-0.5">{ex.reference}</p>}
          </div>
          <button onClick={onClose} className="p-1.5 rounded-md hover:bg-paper2 transition-colors">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M18 6L6 18M6 6l12 12"/></svg>
          </button>
        </div>

        {/* body */}
        <div className="flex-1 overflow-y-auto px-6 py-5 space-y-6">
          {isLoading && (
            <div className="space-y-3">
              {Array.from({ length: 8 }).map((_, i) => (
                <div key={i} className="h-10 bg-paper2 rounded animate-pulse" />
              ))}
            </div>
          )}

          {ex && (
            <>
              {/* Status badge */}
              <div className="flex items-center gap-2">
                <span className={`inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium capitalize
                  ${ex.status === 'pending' ? 'bg-gold/15 text-goldDark' :
                    ex.status === 'approved' ? 'bg-emerald/15 text-emerald' :
                    ex.status === 'completed' ? 'bg-ink/10 text-ink' :
                    'bg-brick/15 text-brick'}`}>
                  {ex.status}
                </span>
                <span className="text-xs text-muted font-mono capitalize">{ex.type}</span>
              </div>

              {/* Exchange summary */}
              <div className="bg-paper rounded-lg p-4 grid grid-cols-2 gap-4">
                <Row label="You send" value={<span className="font-mono font-semibold">{ex.amount} {currCode(ex.from_currency)}</span>} />
                <Row label="They receive" value={<span className="font-mono font-semibold text-emerald">{ex.receive_amount} {currCode(ex.to_currency)}</span>} />
                <Row label="Rate" value={<span className="font-mono">{ex.rate ? `1 ${currCode(ex.from_currency)} = ${Number(ex.rate).toFixed(6)} ${currCode(ex.to_currency)}` : '—'}</span>} />
                <Row label="Fee" value={<span className="font-mono">{ex.fee} {currCode(ex.from_currency)}</span>} />
              </div>

              {/* User / Guest info */}
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-3">
                  {ex.guest_exchange ? 'Guest Info' : 'User Info'}
                </p>
                <div className="grid grid-cols-2 gap-3">
                  {ex.guest_exchange ? (
                    <>
                      <Row label="Full name" value={ex.guest_exchange.full_name} />
                      <Row label="Email" value={ex.guest_exchange.email} />
                      <Row label="Receiving address" value={ex.guest_exchange.receiving_address} />
                      <Row label="Account holder" value={ex.guest_exchange.receiving_account_name} />
                      <Row label="Wants account" value={ex.guest_exchange.wants_account ? 'Yes' : 'No'} />
                      <Row label="Guest status" value={<span className="capitalize">{ex.guest_exchange.status}</span>} />
                    </>
                  ) : ex.user ? (
                    <>
                      <Row label="Name" value={ex.user.name} />
                      <Row label="Email" value={ex.user.email} />
                      <Row label="Username" value={ex.user.username} />
                      <Row label="KYC status" value={<span className="capitalize">{ex.user.kyc_status}</span>} />
                    </>
                  ) : (
                    <p className="col-span-2 text-sm text-muted">No user info available.</p>
                  )}
                </div>
              </div>

              {/* Payment method */}
              {ex.payment_method && typeof ex.payment_method === 'object' && (
                <div>
                  <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-3">Payment Method</p>
                  <div className="grid grid-cols-2 gap-3">
                    <Row label="Name" value={ex.payment_method.name} />
                    <Row label="Currency" value={ex.payment_method.currency} />
                    <Row label="Account" value={ex.payment_method.account} />
                  </div>
                </div>
              )}

              {/* Payment details */}
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-3">Payment Details</p>
                <div className="grid grid-cols-2 gap-3">
                  <Row label="Transaction Reference" value={ex.transaction_ref || ex.transaction_reference || '—'} />
                  <Row label="Remarks" value={ex.remarks || '—'} />
                </div>
              </div>

              {/* Documents */}
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-3">Documents</p>
                <div className="space-y-4">
                  <div>
                    <p className="text-xs text-muted mb-1">Payment Proof</p>
                    <FilePreview
                      url={ex.guest_exchange?.payment_proof_url ?? ex.proof_url ?? null}
                      label="Payment Proof"
                    />
                  </div>
                  {ex.guest_exchange?.id_document_url && (
                    <div>
                      <p className="text-xs text-muted mb-1">ID Document</p>
                      <FilePreview url={ex.guest_exchange.id_document_url} label="ID Document" />
                    </div>
                  )}
                </div>
              </div>

              {/* Timestamps */}
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-3">Timeline</p>
                <div className="grid grid-cols-2 gap-3">
                  <Row label="Submitted" value={new Date(ex.created_at).toLocaleString()} />
                  {ex.reviewed_at && <Row label="Reviewed" value={new Date(ex.reviewed_at).toLocaleString()} />}
                  {ex.completed_at && <Row label="Completed" value={new Date(ex.completed_at).toLocaleString()} />}
                </div>
              </div>

              {/* Admin notes */}
              {ex.admin_notes && (
                <div>
                  <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-1">Admin Notes</p>
                  <p className="text-sm text-ink bg-paper rounded-md p-3">{ex.admin_notes}</p>
                </div>
              )}
            </>
          )}
        </div>

        {/* footer actions */}
        {ex && (
          <div className="px-6 py-4 border-t border-paper2 flex gap-2 shrink-0">
            {ex.status === 'pending' && <>
              <button onClick={() => { onApprove(id); onClose() }}
                className="flex-1 bg-emerald text-white text-sm font-semibold py-2.5 rounded-md hover:bg-emerald/90 transition-colors">
                Approve
              </button>
              <button onClick={() => { onReject(id); onClose() }}
                className="flex-1 border border-brick/40 text-brick text-sm font-semibold py-2.5 rounded-md hover:bg-brick/5 transition-colors">
                Reject
              </button>
            </>}
            {ex.status === 'approved' && <>
              <button onClick={() => { onComplete(id); onClose() }}
                className="flex-1 bg-emerald text-white text-sm font-semibold py-2.5 rounded-md hover:bg-emerald/90 transition-colors">
                Complete
              </button>
              <button onClick={() => { onReject(id); onClose() }}
                className="flex-1 border border-brick/40 text-brick text-sm font-semibold py-2.5 rounded-md hover:bg-brick/5 transition-colors">
                Reject
              </button>
            </>}
            {(ex.status === 'completed' || ex.status === 'rejected') && (
              <button onClick={onClose}
                className="flex-1 border border-paper2 text-muted text-sm font-medium py-2.5 rounded-md hover:bg-paper transition-colors">
                Close
              </button>
            )}
          </div>
        )}
      </div>
    </>
  )
}

export default function AdminExchangesPage() {
  const qc = useQueryClient()
  const [tab, setTab] = useState<Tab>('pending')
  const [detailId, setDetailId] = useState<string | null>(null)

  const { data, isLoading } = useQuery({
    queryKey: ['admin-exchanges', tab],
    queryFn: () => AdminExchangeApi.list({ status: tab }).then((r) => r.data.data ?? r.data),
  })

  const approve = useMutation({
    mutationFn: (id: string) => AdminExchangeApi.approve(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-exchanges'] }); qc.invalidateQueries({ queryKey: ['admin-exchange-detail'] }); qc.invalidateQueries({ queryKey: ['admin-stats'] }); toast.success('Exchange approved') },
    onError: () => toast.error('Failed to approve'),
  })
  const reject = useMutation({
    mutationFn: (id: string) => AdminExchangeApi.reject(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-exchanges'] }); qc.invalidateQueries({ queryKey: ['admin-exchange-detail'] }); qc.invalidateQueries({ queryKey: ['admin-stats'] }); toast.success('Exchange rejected') },
    onError: () => toast.error('Failed to reject'),
  })
  const complete = useMutation({
    mutationFn: (id: string) => AdminExchangeApi.complete(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-exchanges'] }); qc.invalidateQueries({ queryKey: ['admin-exchange-detail'] }); qc.invalidateQueries({ queryKey: ['admin-stats'] }); toast.success('Exchange completed') },
    onError: () => toast.error('Failed to complete'),
  })

  const exchanges: any[] = Array.isArray(data) ? data : []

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
            className="tab-btn px-4 py-2 rounded-[5px] text-sm font-medium capitalize transition-colors aria-[selected=true]:bg-ink aria-[selected=true]:text-white text-muted hover:text-ink">
            {t}
          </button>
        ))}
      </div>

      <div className="bg-white border border-paper2 rounded-lg overflow-hidden mt-4">
        <div className="overflow-x-auto">
          <table className="w-full text-sm min-w-[960px]">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
                <th className="font-medium px-5 py-3">Reference</th>
                <th className="font-medium px-5 py-3">User</th>
                <th className="font-medium px-5 py-3">From</th>
                <th className="font-medium px-5 py-3">To</th>
                <th className="font-medium px-5 py-3">Amount</th>
                <th className="font-medium px-5 py-3">Fee</th>
                <th className="font-medium px-5 py-3">Date</th>
                <th className="font-medium px-5 py-3 text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading
                ? Array.from({ length: 5 }).map((_, i) => <TableRowSkeleton key={i} cols={8} />)
                : exchanges.length === 0
                  ? <tr><td colSpan={8} className="px-5 py-10 text-center text-sm text-muted">No requests in this status.</td></tr>
                  : exchanges.map((ex) => (
                    <tr key={ex.id} className="hover:bg-paper/50">
                      <td className="px-5 py-3 font-mono text-xs text-muted">{ex.reference ?? ex.id}</td>
                      <td className="px-5 py-3">{ex.user?.name ?? <span className="text-xs text-muted italic">Guest</span>}</td>
                      <td className="px-5 py-3 font-mono">{currCode(ex.from_currency)}</td>
                      <td className="px-5 py-3 font-mono">{currCode(ex.to_currency)}</td>
                      <td className="px-5 py-3 font-mono font-tab">{ex.amount}</td>
                      <td className="px-5 py-3 font-mono text-muted">{ex.fee}</td>
                      <td className="px-5 py-3 text-muted font-mono text-xs">
                        {new Date(ex.created_at).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}
                      </td>
                      <td className="px-5 py-3 text-right whitespace-nowrap space-x-2">
                        <button onClick={() => setDetailId(String(ex.id))}
                          className="text-xs font-medium border border-paper2 text-ink px-2.5 py-1 rounded hover:bg-paper2 transition-colors">
                          Details
                        </button>
                        {ex.status === 'pending' && <>
                          <button onClick={() => approve.mutate(String(ex.id))} className="text-xs font-medium text-emerald hover:underline">Approve</button>
                          <button onClick={() => reject.mutate(String(ex.id))} className="text-xs font-medium text-brick hover:underline">Reject</button>
                        </>}
                        {ex.status === 'approved' && <>
                          <button onClick={() => complete.mutate(String(ex.id))} className="text-xs font-medium text-emerald hover:underline">Complete</button>
                          <button onClick={() => reject.mutate(String(ex.id))} className="text-xs font-medium text-brick hover:underline">Reject</button>
                        </>}
                        {(ex.status === 'completed' || ex.status === 'rejected') && <span className="text-xs text-muted">—</span>}
                      </td>
                    </tr>
                  ))
              }
            </tbody>
          </table>
        </div>
      </div>

      {detailId && (
        <ExchangeDrawer
          id={detailId}
          onClose={() => setDetailId(null)}
          onApprove={(id) => approve.mutate(id)}
          onReject={(id) => reject.mutate(id)}
          onComplete={(id) => complete.mutate(id)}
        />
      )}
    </>
  )
}
