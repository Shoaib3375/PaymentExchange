'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { createPortal } from 'react-dom'
import { AdminWithdrawApi } from '@/lib/api/admin'

type Withdrawal = {
  id: number; reference: string; amount: string; fee_amount: string; net_amount: string
  withdrawal_address: string; withdrawal_details?: Record<string, string>
  status: string; transaction_hash?: string; note?: string; admin_notes?: string
  approved_at?: string; processed_at?: string; created_at: string
  currency?: { id: number; code: string; name: string; symbol: string }
  user?: { id: number; name: string; email: string }
  approved_by?: { id: number; name: string }
  processed_by?: { id: number; name: string }
}
type Stats = {
  total_pending: number; total_approved: number; total_processing: number
  total_completed: number; total_rejected: number; today_withdrawals: number
  pending_amount: number; completed_amount: number
}

function fmt(d?: string) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}

function StatusBadge({ status }: { status: string }) {
  const map: Record<string, string> = {
    pending: 'bg-gold/20 text-amber-700',
    approved: 'bg-blue-100 text-blue-700',
    processing: 'bg-purple-100 text-purple-700',
    completed: 'bg-emerald/20 text-emerald',
    rejected: 'bg-brick/20 text-brick',
  }
  return (
    <span className={`text-[11px] font-semibold px-2 py-0.5 rounded-full ${map[status] ?? 'bg-paper2 text-muted'}`}>
      {status.charAt(0).toUpperCase() + status.slice(1)}
    </span>
  )
}

function Row({ label, value }: { label: string; value?: string | null }) {
  return (
    <div className="flex gap-3 py-2 border-b border-paper2 last:border-0">
      <span className="text-xs text-muted w-32 shrink-0">{label}</span>
      <span className="text-xs font-mono break-all">{value ?? '—'}</span>
    </div>
  )
}

export default function AdminWithdrawRequestsPage() {
  const qc = useQueryClient()

  const [search, setSearch] = useState('')
  const [statusFilter, setStatusFilter] = useState('')
  const [selected, setSelected] = useState<Withdrawal | null>(null)
  const [actionNote, setActionNote] = useState('')
  const [txHash, setTxHash] = useState('')
  const [showAction, setShowAction] = useState<'reject' | 'complete' | null>(null)
  const [selectedIds, setSelectedIds] = useState<number[]>([])

  const { data: statsData } = useQuery({
    queryKey: ['admin-withdraw-stats'],
    queryFn: () => AdminWithdrawApi.statistics().then((r) => r.data.statistics ?? r.data),
  })
  const stats: Stats = statsData ?? {}

  const { data, isLoading } = useQuery({
    queryKey: ['admin-withdrawals', search, statusFilter],
    queryFn: () => AdminWithdrawApi.list({
      search: search || undefined,
      status: statusFilter || undefined,
    }).then((r) => r.data),
  })
  const withdrawals: Withdrawal[] = data?.withdrawals?.data ?? data?.data ?? []

  const approve = useMutation({
    mutationFn: ({ id, note }: { id: number; note?: string }) => AdminWithdrawApi.approve(id, { admin_notes: note }),
    onSuccess: () => { invalidate(); toast.success('Withdrawal approved — user wallet debited'); setSelected(null) },
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Failed to approve'),
  })

  const markProcessing = useMutation({
    mutationFn: ({ id, hash }: { id: number; hash?: string }) => AdminWithdrawApi.markProcessing(id, { transaction_hash: hash }),
    onSuccess: () => { invalidate(); toast.success('Marked as processing'); setSelected(null) },
    onError: () => toast.error('Failed'),
  })

  const complete = useMutation({
    mutationFn: ({ id, hash, note }: { id: number; hash: string; note?: string }) =>
      AdminWithdrawApi.complete(id, { transaction_hash: hash, admin_notes: note }),
    onSuccess: () => { invalidate(); toast.success('Withdrawal completed'); setSelected(null); setShowAction(null) },
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Failed'),
  })

  const rejectMut = useMutation({
    mutationFn: ({ id, note }: { id: number; note: string }) => AdminWithdrawApi.reject(id, { admin_notes: note }),
    onSuccess: () => { invalidate(); toast.success('Withdrawal rejected'); setSelected(null); setShowAction(null) },
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Failed'),
  })

  const bulk = useMutation({
    mutationFn: (action: 'approve' | 'reject') => AdminWithdrawApi.bulkAction({ action, withdrawal_ids: selectedIds }),
    onSuccess: (_, action) => { invalidate(); toast.success(`Bulk ${action} done`); setSelectedIds([]) },
    onError: () => toast.error('Bulk action failed'),
  })

  function invalidate() {
    qc.invalidateQueries({ queryKey: ['admin-withdrawals'] })
    qc.invalidateQueries({ queryKey: ['admin-withdraw-stats'] })
  }

  function openDetail(d: Withdrawal) {
    setSelected(d); setShowAction(null); setActionNote(''); setTxHash('')
  }

  function toggleId(id: number) {
    setSelectedIds(prev => prev.includes(id) ? prev.filter(x => x !== id) : [...prev, id])
  }

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Withdraw Requests</h1>
        <p className="text-sm text-muted mt-0.5">Approve, process, and complete user withdrawal requests</p>
      </div>

      {/* Stats */}
      <div className="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-8 gap-3">
        {[
          { label: 'Pending', value: stats.total_pending, color: 'text-amber-600' },
          { label: 'Approved', value: stats.total_approved, color: 'text-blue-600' },
          { label: 'Processing', value: stats.total_processing, color: 'text-purple-600' },
          { label: 'Completed', value: stats.total_completed, color: 'text-emerald' },
          { label: 'Rejected', value: stats.total_rejected, color: 'text-brick' },
          { label: 'Today', value: stats.today_withdrawals, color: 'text-ink' },
          { label: 'Pending Amt', value: stats.pending_amount ? Number(stats.pending_amount).toFixed(2) : '—', color: 'text-amber-600' },
          { label: 'Completed Amt', value: stats.completed_amount ? Number(stats.completed_amount).toFixed(2) : '—', color: 'text-emerald' },
        ].map((s) => (
          <div key={s.label} className="bg-white border border-paper2 rounded-lg p-4 text-center">
            <p className="text-xs text-muted mb-1">{s.label}</p>
            <p className={`font-display font-semibold text-lg ${s.color}`}>{s.value ?? 0}</p>
          </div>
        ))}
      </div>

      {/* Filters */}
      <div className="flex flex-wrap items-center gap-3">
        <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search reference or user…"
          className="border border-paper2 rounded-md px-3 py-2 text-sm outline-none focus:border-gold w-64" />
        <select value={statusFilter} onChange={(e) => setStatusFilter(e.target.value)}
          className="border border-paper2 rounded-md px-3 py-2 text-sm outline-none focus:border-gold bg-white">
          <option value="">All statuses</option>
          <option value="pending">Pending</option>
          <option value="approved">Approved</option>
          <option value="processing">Processing</option>
          <option value="completed">Completed</option>
          <option value="rejected">Rejected</option>
        </select>
        {selectedIds.length > 0 && (
          <div className="flex items-center gap-2 ml-auto">
            <span className="text-xs text-muted">{selectedIds.length} selected</span>
            <button onClick={() => bulk.mutate('approve')} disabled={bulk.isPending}
              className="text-xs bg-emerald text-white px-3 py-1.5 rounded-md hover:bg-emerald/90 disabled:opacity-60">
              Approve all
            </button>
            <button onClick={() => bulk.mutate('reject')} disabled={bulk.isPending}
              className="text-xs bg-brick text-white px-3 py-1.5 rounded-md hover:bg-brick/90 disabled:opacity-60">
              Reject all
            </button>
          </div>
        )}
      </div>

      {/* Table */}
      <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide bg-paper border-b border-paper2">
                <th className="px-5 py-2.5 w-8">
                  <input type="checkbox" onChange={() => {
                    const ids = withdrawals.filter(w => w.status === 'pending').map(w => w.id)
                    setSelectedIds(prev => prev.length === ids.length ? [] : ids)
                  }} checked={selectedIds.length > 0 && selectedIds.length === withdrawals.filter(w => w.status === 'pending').length} className="rounded" />
                </th>
                <th className="font-medium px-5 py-2.5">Reference</th>
                <th className="font-medium px-5 py-2.5">User</th>
                <th className="font-medium px-5 py-2.5">Currency</th>
                <th className="font-medium px-5 py-2.5">Amount</th>
                <th className="font-medium px-5 py-2.5">Fee</th>
                <th className="font-medium px-5 py-2.5">Net</th>
                <th className="font-medium px-5 py-2.5">Status</th>
                <th className="font-medium px-5 py-2.5">Date</th>
                <th className="font-medium px-5 py-2.5">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading ? (
                <tr><td colSpan={10} className="px-5 py-8 text-center text-sm text-muted">Loading…</td></tr>
              ) : !withdrawals.length ? (
                <tr><td colSpan={10} className="px-5 py-8 text-center text-sm text-muted">No withdrawal requests found.</td></tr>
              ) : withdrawals.map((w) => (
                <tr key={w.id} className="hover:bg-paper/50 transition-colors">
                  <td className="px-5 py-3">
                    {w.status === 'pending' && (
                      <input type="checkbox" checked={selectedIds.includes(w.id)} onChange={() => toggleId(w.id)} className="rounded" />
                    )}
                  </td>
                  <td className="px-5 py-3 font-mono text-xs">{w.reference}</td>
                  <td className="px-5 py-3">
                    <p className="text-sm font-medium">{w.user?.name ?? '—'}</p>
                    <p className="text-xs text-muted">{w.user?.email}</p>
                  </td>
                  <td className="px-5 py-3 font-mono font-semibold text-xs">{w.currency?.code ?? '—'}</td>
                  <td className="px-5 py-3 font-mono text-brick">-{parseFloat(w.amount).toLocaleString()}</td>
                  <td className="px-5 py-3 font-mono text-xs text-muted">{parseFloat(w.fee_amount).toLocaleString()}</td>
                  <td className="px-5 py-3 font-mono text-emerald font-medium">{parseFloat(w.net_amount).toLocaleString()}</td>
                  <td className="px-5 py-3"><StatusBadge status={w.status} /></td>
                  <td className="px-5 py-3 text-muted text-xs">{fmt(w.created_at)}</td>
                  <td className="px-5 py-3">
                    <button onClick={() => openDetail(w)} className="text-xs border border-ink/20 px-2.5 py-1 rounded-md hover:bg-paper transition-colors">
                      Manage
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>

      {/* Detail / action modal */}
      {selected && createPortal(
        <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
          <div className="bg-white rounded-lg w-full max-w-lg max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between px-5 py-4 border-b border-paper2 sticky top-0 bg-white z-10">
              <h3 className="font-display font-semibold">Withdrawal {selected.reference}</h3>
              <button onClick={() => setSelected(null)} className="w-8 h-8 rounded-md hover:bg-paper flex items-center justify-center">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M18 6L6 18M6 6l12 12"/></svg>
              </button>
            </div>
            <div className="p-5 space-y-5">
              {/* User */}
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-2">User</p>
                <div className="bg-paper rounded-md px-3">
                  <Row label="Name" value={selected.user?.name} />
                  <Row label="Email" value={selected.user?.email} />
                </div>
              </div>
              {/* Withdrawal info */}
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-2">Withdrawal</p>
                <div className="bg-paper rounded-md px-3">
                  <Row label="Reference" value={selected.reference} />
                  <Row label="Currency" value={selected.currency?.code} />
                  <Row label="Amount" value={`${selected.amount} ${selected.currency?.code ?? ''}`} />
                  <Row label="Fee" value={`${selected.fee_amount} ${selected.currency?.code ?? ''}`} />
                  <Row label="Net amount" value={`${selected.net_amount} ${selected.currency?.code ?? ''}`} />
                  <Row label="Status" value={selected.status} />
                  <Row label="To address" value={selected.withdrawal_address} />
                  {selected.withdrawal_details && Object.entries(selected.withdrawal_details).map(([k, v]) => (
                    <Row key={k} label={k.replace(/_/g, ' ')} value={v} />
                  ))}
                  <Row label="TX Hash" value={selected.transaction_hash} />
                  <Row label="User note" value={selected.note} />
                  <Row label="Admin note" value={selected.admin_notes} />
                  <Row label="Submitted" value={fmt(selected.created_at)} />
                  <Row label="Approved" value={fmt(selected.approved_at)} />
                  <Row label="Approved by" value={selected.approved_by?.name} />
                  <Row label="Processed" value={fmt(selected.processed_at)} />
                  <Row label="Processed by" value={selected.processed_by?.name} />
                </div>
              </div>

              {/* Actions */}
              {showAction === null && (
                <div className="space-y-2 pt-2 border-t border-paper2">
                  <div>
                    <label className="text-xs font-medium text-muted uppercase tracking-wide">Admin note</label>
                    <input type="text" value={actionNote} onChange={(e) => setActionNote(e.target.value)}
                      placeholder="Optional internal note"
                      className="w-full mt-1 border border-paper2 rounded-md px-3 py-2 text-sm outline-none focus:border-gold" />
                  </div>
                  <div className="flex flex-wrap gap-2">
                    {selected.status === 'pending' && (
                      <>
                        <button onClick={() => approve.mutate({ id: selected.id, note: actionNote || undefined })} disabled={approve.isPending}
                          className="flex-1 text-sm font-medium bg-emerald text-white py-2.5 rounded-md hover:bg-emerald/90 disabled:opacity-60">
                          {approve.isPending ? 'Approving…' : 'Approve'}
                        </button>
                        <button onClick={() => setShowAction('reject')}
                          className="flex-1 text-sm font-medium bg-brick text-white py-2.5 rounded-md hover:bg-brick/90">
                          Reject
                        </button>
                      </>
                    )}
                    {selected.status === 'approved' && (
                      <>
                        <button onClick={() => markProcessing.mutate({ id: selected.id })} disabled={markProcessing.isPending}
                          className="flex-1 text-sm font-medium bg-purple-600 text-white py-2.5 rounded-md hover:bg-purple-700 disabled:opacity-60">
                          Mark Processing
                        </button>
                        <button onClick={() => setShowAction('complete')}
                          className="flex-1 text-sm font-medium bg-emerald text-white py-2.5 rounded-md hover:bg-emerald/90">
                          Complete
                        </button>
                        <button onClick={() => setShowAction('reject')}
                          className="flex-1 text-sm font-medium bg-brick text-white py-2.5 rounded-md hover:bg-brick/90">
                          Reject
                        </button>
                      </>
                    )}
                    {selected.status === 'processing' && (
                      <>
                        <button onClick={() => setShowAction('complete')}
                          className="flex-1 text-sm font-medium bg-emerald text-white py-2.5 rounded-md hover:bg-emerald/90">
                          Complete
                        </button>
                        <button onClick={() => setShowAction('reject')}
                          className="flex-1 text-sm font-medium bg-brick text-white py-2.5 rounded-md hover:bg-brick/90">
                          Reject & Refund
                        </button>
                      </>
                    )}
                  </div>
                </div>
              )}

              {showAction === 'complete' && (
                <div className="space-y-3 pt-2 border-t border-paper2">
                  <p className="text-xs font-semibold text-muted uppercase tracking-wide">Complete Withdrawal</p>
                  <div>
                    <label className="text-xs font-medium text-muted uppercase tracking-wide">Transaction Hash <span className="text-brick">*</span></label>
                    <input type="text" value={txHash} onChange={(e) => setTxHash(e.target.value)} placeholder="On-chain tx hash / transfer reference"
                      className="w-full mt-1 border border-paper2 rounded-md px-3 py-2 text-sm outline-none focus:border-gold font-mono" />
                  </div>
                  <div className="flex gap-2">
                    <button onClick={() => setShowAction(null)} className="flex-1 text-sm border border-ink/20 py-2.5 rounded-md hover:bg-paper">Cancel</button>
                    <button onClick={() => complete.mutate({ id: selected.id, hash: txHash, note: actionNote || undefined })}
                      disabled={complete.isPending || !txHash.trim()}
                      className="flex-1 text-sm font-medium bg-emerald text-white py-2.5 rounded-md hover:bg-emerald/90 disabled:opacity-60">
                      {complete.isPending ? 'Completing…' : 'Confirm Complete'}
                    </button>
                  </div>
                </div>
              )}

              {showAction === 'reject' && (
                <div className="space-y-3 pt-2 border-t border-paper2">
                  <p className="text-xs font-semibold text-muted uppercase tracking-wide">
                    {['approved', 'processing'].includes(selected.status) ? 'Reject & Refund' : 'Reject'}
                  </p>
                  {['approved', 'processing'].includes(selected.status) && (
                    <div className="bg-amber-50 border border-amber-200 rounded-md p-3">
                      <p className="text-xs text-amber-800">The debited amount will be refunded to the user's wallet.</p>
                    </div>
                  )}
                  <textarea rows={3} value={actionNote} onChange={(e) => setActionNote(e.target.value)}
                    placeholder="Reason for rejection (required)"
                    className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-brick resize-none" />
                  <div className="flex gap-2">
                    <button onClick={() => setShowAction(null)} className="flex-1 text-sm border border-ink/20 py-2.5 rounded-md hover:bg-paper">Cancel</button>
                    <button onClick={() => rejectMut.mutate({ id: selected.id, note: actionNote })}
                      disabled={rejectMut.isPending || !actionNote.trim()}
                      className="flex-1 text-sm font-medium bg-brick text-white py-2.5 rounded-md hover:bg-brick/90 disabled:opacity-60">
                      {rejectMut.isPending ? 'Rejecting…' : 'Confirm Reject'}
                    </button>
                  </div>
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
