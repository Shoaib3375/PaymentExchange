'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminSubscriptionApi } from '@/lib/api/admin'
import { TableRowSkeleton } from '@/components/shared/Skeleton'
import StatusStamp from '@/components/shared/StatusStamp'

const TABS = ['all', 'pending', 'processing', 'completed', 'rejected'] as const
type Tab = typeof TABS[number]

const STATUS_COLORS: Record<string, string> = {
  pending:    'bg-gold/15 text-goldDark',
  processing: 'bg-ink/10 text-ink',
  completed:  'bg-emerald/15 text-emerald',
  rejected:   'bg-brick/15 text-brick',
}

function Row({ label, value }: { label: string; value: React.ReactNode }) {
  return (
    <div className="flex flex-col gap-0.5">
      <span className="text-[10px] uppercase tracking-wide text-muted font-medium">{label}</span>
      <span className="text-sm text-ink break-all">{value ?? <span className="text-muted">—</span>}</span>
    </div>
  )
}

function OrderDrawer({ id, onClose }: { id: string; onClose: () => void }) {
  const qc = useQueryClient()
  const [notes, setNotes] = useState('')
  const [notesInit, setNotesInit] = useState(false)

  const { data, isLoading } = useQuery({
    queryKey: ['admin-sub-detail', id],
    queryFn: () => AdminSubscriptionApi.show(id).then((r) => {
      const o = r.data.order ?? r.data
      if (!notesInit) { setNotes(o.admin_notes ?? ''); setNotesInit(true) }
      return o
    }),
  })

  const update = useMutation({
    mutationFn: (status: string) => AdminSubscriptionApi.updateStatus(id, { status, admin_notes: notes }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-subscriptions'] })
      qc.invalidateQueries({ queryKey: ['admin-sub-detail', id] })
      toast.success('Order updated')
      onClose()
    },
    onError: () => toast.error('Update failed'),
  })

  const order = data as any

  return (
    <>
      <div className="fixed inset-0 bg-ink/40 z-40" onClick={onClose} />
      <div className="fixed inset-y-0 right-0 z-50 w-full max-w-lg bg-white shadow-2xl flex flex-col">
        {/* header */}
        <div className="flex items-center justify-between px-6 py-4 border-b border-paper2 shrink-0">
          <div>
            <p className="font-display font-semibold">Subscription Order</p>
            {order && <p className="text-xs font-mono text-gold mt-0.5">{order.reference}</p>}
          </div>
          <button onClick={onClose} className="p-1.5 rounded-md hover:bg-paper2 transition-colors">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M18 6L6 18M6 6l12 12"/></svg>
          </button>
        </div>

        {/* body */}
        <div className="flex-1 overflow-y-auto px-6 py-5 space-y-6">
          {isLoading && Array.from({ length: 6 }).map((_, i) => (
            <div key={i} className="h-10 bg-paper2 rounded animate-pulse" />
          ))}

          {order && (
            <>
              {/* Status */}
              <span className={`inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium capitalize ${STATUS_COLORS[order.status] ?? ''}`}>
                {order.status}
              </span>

              {/* Service info */}
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-3">Service</p>
                <div className="bg-paper rounded-lg p-4 grid grid-cols-2 gap-4">
                  <Row label="Service" value={<span className="font-medium">{order.service_name}</span>} />
                  <Row label="Provider" value={order.service_provider} />
                  <Row label="Category" value={<span className="capitalize">{order.service_category}</span>} />
                  <Row label="Plan" value={order.plan_label} />
                  <Row label="Amount (USD)" value={<span className="font-mono font-semibold">${Number(order.amount_usd).toFixed(2)}</span>} />
                  <Row label="Amount (BDT)" value={<span className="font-mono font-semibold">৳{Number(order.amount_bdt).toLocaleString()}</span>} />
                </div>
              </div>

              {/* User info */}
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-3">User</p>
                <div className="grid grid-cols-2 gap-3">
                  <Row label="Name" value={order.user?.name} />
                  <Row label="Email" value={order.user?.email} />
                  <Row label="Phone" value={order.user?.phone} />
                  <Row label="Account to top up" value={<span className="font-mono">{order.account_email}</span>} />
                </div>
              </div>

              {/* Payment */}
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-3">Payment</p>
                <div className="grid grid-cols-2 gap-3">
                  <Row label="Method" value={<span className="capitalize">{order.payment_method}</span>} />
                  <Row label="Submitted" value={new Date(order.created_at).toLocaleString()} />
                  {order.reviewed_at && <Row label="Reviewed" value={new Date(order.reviewed_at).toLocaleString()} />}
                </div>
              </div>

              {/* Proof */}
              {order.proof_url && (
                <div>
                  <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-2">Payment Proof</p>
                  <a href={order.proof_url} target="_blank" rel="noreferrer"
                    className="inline-flex items-center gap-1.5 text-xs font-medium text-emerald border border-emerald/30 px-3 py-1.5 rounded-md hover:bg-emerald/5 transition-colors">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><path d="M14 2v6h6"/></svg>
                    View proof file
                  </a>
                </div>
              )}

              {/* Admin notes */}
              <div>
                <label className="text-xs font-semibold uppercase tracking-wide text-muted block mb-2">Admin Notes</label>
                <textarea value={notes} onChange={(e) => setNotes(e.target.value)} rows={3}
                  placeholder="Internal notes (visible to admins only)…"
                  className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold resize-none" />
              </div>
            </>
          )}
        </div>

        {/* footer actions */}
        {order && (
          <div className="px-6 py-4 border-t border-paper2 shrink-0 space-y-2">
            {(order.status === 'pending' || order.status === 'processing') && (
              <div className="flex gap-2">
                {order.status === 'pending' && (
                  <button onClick={() => update.mutate('processing')} disabled={update.isPending}
                    className="flex-1 bg-ink text-white text-sm font-semibold py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-50">
                    Mark Processing
                  </button>
                )}
                <button onClick={() => update.mutate('completed')} disabled={update.isPending}
                  className="flex-1 bg-emerald text-white text-sm font-semibold py-2.5 rounded-md hover:bg-emerald/90 transition-colors disabled:opacity-50">
                  Complete
                </button>
                <button onClick={() => update.mutate('rejected')} disabled={update.isPending}
                  className="flex-1 border border-brick/40 text-brick text-sm font-semibold py-2.5 rounded-md hover:bg-brick/5 transition-colors disabled:opacity-50">
                  Reject
                </button>
              </div>
            )}
            {(order.status === 'completed' || order.status === 'rejected') && (
              <button onClick={() => update.mutate(order.status)} disabled={update.isPending}
                className="w-full border border-paper2 text-sm font-medium py-2.5 rounded-md hover:bg-paper transition-colors disabled:opacity-50">
                Save Notes
              </button>
            )}
          </div>
        )}
      </div>
    </>
  )
}

export default function AdminSubscriptionsPage() {
  const qc = useQueryClient()
  const [tab, setTab] = useState<Tab>('pending')
  const [search, setSearch] = useState('')
  const [detailId, setDetailId] = useState<string | null>(null)

  const params: Record<string, unknown> = { search: search || undefined }
  if (tab !== 'all') params.status = tab

  const { data, isLoading } = useQuery({
    queryKey: ['admin-subscriptions', tab, search],
    queryFn: () => AdminSubscriptionApi.list(params).then((r) => r.data),
  })

  const quickUpdate = useMutation({
    mutationFn: ({ id, status }: { id: string; status: string }) =>
      AdminSubscriptionApi.updateStatus(id, { status }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-subscriptions'] })
      toast.success('Order updated')
    },
    onError: () => toast.error('Update failed'),
  })

  const orders: any[] = Array.isArray(data) ? data : (data?.data ?? [])

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Subscription Orders</h1>
        <p className="text-sm text-muted mt-0.5">Review, process, and complete subscription payment requests.</p>
      </div>

      {/* Tabs + search */}
      <div className="flex flex-col sm:flex-row sm:items-center gap-3 mt-4">
        <div role="tablist" className="inline-flex bg-white border border-paper2 rounded-md p-1 self-start">
          {TABS.map((t) => (
            <button key={t} onClick={() => setTab(t)} aria-selected={tab === t}
              className="px-3.5 py-1.5 rounded-[5px] text-sm font-medium capitalize transition-colors aria-[selected=true]:bg-ink aria-[selected=true]:text-white text-muted hover:text-ink">
              {t}
            </button>
          ))}
        </div>
        <div className="flex items-center gap-2 bg-white border border-paper2 rounded-md px-3 h-9 focus-within:border-gold sm:ml-auto">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="1.8"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
          <input value={search} onChange={(e) => setSearch(e.target.value)}
            placeholder="Search reference, service, email…"
            className="bg-transparent outline-none text-sm w-52 placeholder:text-muted" />
        </div>
      </div>

      <div className="bg-white border border-paper2 rounded-lg overflow-hidden mt-4">
        <div className="overflow-x-auto">
          <table className="w-full text-sm min-w-[900px]">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2 bg-paper">
                {['Reference', 'User', 'Service', 'Plan', 'Amount', 'Method', 'Status', 'Date', ''].map((h) => (
                  <th key={h} className="font-medium px-5 py-3">{h}</th>
                ))}
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading
                ? Array.from({ length: 6 }).map((_, i) => <TableRowSkeleton key={i} cols={9} />)
                : orders.length === 0
                  ? <tr><td colSpan={9} className="px-5 py-10 text-center text-sm text-muted">No orders found.</td></tr>
                  : orders.map((o) => (
                    <tr key={o.id} className="hover:bg-paper/50">
                      <td className="px-5 py-3 font-mono text-xs text-gold">{o.reference}</td>
                      <td className="px-5 py-3">
                        <p className="font-medium">{o.user?.name ?? '—'}</p>
                        <p className="text-xs text-muted">{o.user?.email}</p>
                      </td>
                      <td className="px-5 py-3">
                        <p className="font-medium">{o.service_name}</p>
                        <p className="text-xs text-muted">{o.service_provider}</p>
                      </td>
                      <td className="px-5 py-3 text-muted">{o.plan_label}</td>
                      <td className="px-5 py-3 font-mono">
                        <p>${Number(o.amount_usd).toFixed(2)}</p>
                        <p className="text-xs text-muted">৳{Number(o.amount_bdt).toLocaleString()}</p>
                      </td>
                      <td className="px-5 py-3 capitalize">{o.payment_method}</td>
                      <td className="px-5 py-3">
                        <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium capitalize ${STATUS_COLORS[o.status] ?? ''}`}>
                          {o.status}
                        </span>
                      </td>
                      <td className="px-5 py-3 text-muted text-xs font-mono">
                        {new Date(o.created_at).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}
                      </td>
                      <td className="px-5 py-3 text-right whitespace-nowrap space-x-2">
                        <button onClick={() => setDetailId(String(o.id))}
                          className="text-xs font-medium border border-paper2 px-2.5 py-1 rounded hover:bg-paper2 transition-colors">
                          Details
                        </button>
                        {o.status === 'pending' && (
                          <button onClick={() => quickUpdate.mutate({ id: String(o.id), status: 'processing' })}
                            className="text-xs font-medium text-ink hover:underline">
                            Process
                          </button>
                        )}
                        {(o.status === 'pending' || o.status === 'processing') && (
                          <>
                            <button onClick={() => quickUpdate.mutate({ id: String(o.id), status: 'completed' })}
                              className="text-xs font-medium text-emerald hover:underline">
                              Complete
                            </button>
                            <button onClick={() => quickUpdate.mutate({ id: String(o.id), status: 'rejected' })}
                              className="text-xs font-medium text-brick hover:underline">
                              Reject
                            </button>
                          </>
                        )}
                      </td>
                    </tr>
                  ))
              }
            </tbody>
          </table>
        </div>
      </div>

      {detailId && <OrderDrawer id={detailId} onClose={() => setDetailId(null)} />}
    </>
  )
}
