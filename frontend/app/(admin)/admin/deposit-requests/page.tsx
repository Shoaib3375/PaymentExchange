'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { API_BASE } from '@/lib/api/base'
import { createPortal } from 'react-dom'
import { AdminDepositApi } from '@/lib/api/admin'

type Deposit = {
  id: number; reference: string; amount: string; status: string
  transaction_hash?: string; proof_document?: string; note?: string; admin_notes?: string
  confirmed_at?: string; created_at: string
  currency?: { id: number; code: string; name: string; symbol: string }
  wallet_address?: { id: number; address: string; label?: string; extra_fields?: Record<string, string> }
  user?: { id: number; name: string; email: string }
  confirmed_by?: { id: number; name: string }
}
type Stats = {
  total_pending: number; total_confirmed: number; total_rejected: number
  today_deposits: number; pending_amount: number; confirmed_amount: number
}

function fmt(d?: string) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}

function StatusBadge({ status }: { status: string }) {
  const map: Record<string, string> = {
    pending: 'bg-gold/20 text-amber-700',
    confirmed: 'bg-emerald/20 text-emerald',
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

export default function AdminDepositRequestsPage() {
  const qc = useQueryClient()

  const [search, setSearch] = useState('')
  const [statusFilter, setStatusFilter] = useState('')
  const [selected, setSelected] = useState<Deposit | null>(null)
  const [rejectNote, setRejectNote] = useState('')
  const [showReject, setShowReject] = useState(false)
  const [adminNote, setAdminNote] = useState('')
  const [selectedIds, setSelectedIds] = useState<number[]>([])
  const [proofUrl, setProofUrl] = useState<string | null>(null)

  const { data: statsData } = useQuery({
    queryKey: ['admin-deposit-stats'],
    queryFn: () => AdminDepositApi.statistics().then((r) => r.data.statistics ?? r.data),
  })
  const stats: Stats = statsData ?? {}

  const { data, isLoading } = useQuery({
    queryKey: ['admin-deposits', search, statusFilter],
    queryFn: () => AdminDepositApi.list({
      search: search || undefined,
      status: statusFilter || undefined,
    }).then((r) => r.data),
  })
  const deposits: Deposit[] = data?.deposits?.data ?? data?.data ?? []

  const confirm = useMutation({
    mutationFn: ({ id, note }: { id: number; note?: string }) => AdminDepositApi.confirm(id, { admin_notes: note }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-deposits'] }); qc.invalidateQueries({ queryKey: ['admin-deposit-stats'] }); toast.success('Deposit confirmed — wallet credited'); setSelected(null) },
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Failed to confirm'),
  })

  const reject = useMutation({
    mutationFn: ({ id, note }: { id: number; note: string }) => AdminDepositApi.reject(id, { admin_notes: note }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-deposits'] }); qc.invalidateQueries({ queryKey: ['admin-deposit-stats'] }); toast.success('Deposit rejected'); setSelected(null); setShowReject(false); setRejectNote('') },
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Failed to reject'),
  })

  const bulk = useMutation({
    mutationFn: (action: 'confirm' | 'reject') => AdminDepositApi.bulkAction({ action, deposit_ids: selectedIds }),
    onSuccess: (_, action) => { qc.invalidateQueries({ queryKey: ['admin-deposits'] }); qc.invalidateQueries({ queryKey: ['admin-deposit-stats'] }); toast.success(`Bulk ${action} done`); setSelectedIds([]) },
    onError: () => toast.error('Bulk action failed'),
  })

  function toggleId(id: number) {
    setSelectedIds(prev => prev.includes(id) ? prev.filter(x => x !== id) : [...prev, id])
  }

  function toggleAll() {
    const pending = deposits.filter(d => d.status === 'pending').map(d => d.id)
    setSelectedIds(prev => prev.length === pending.length ? [] : pending)
  }

  async function loadProof(deposit: Deposit) {
    if (!deposit.proof_document) return
    const url = `${API_BASE}/admin/files/local/${btoa(deposit.proof_document)}`
    const token = localStorage.getItem('auth_token')
    try {
      const res = await fetch(url, { headers: { Authorization: `Bearer ${token}` } })
      const blob = await res.blob()
      setProofUrl(URL.createObjectURL(blob))
    } catch { setProofUrl(null) }
  }

  function openDetail(d: Deposit) {
    setSelected(d); setShowReject(false); setRejectNote(''); setAdminNote(''); setProofUrl(null)
    loadProof(d)
  }

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Deposit Requests</h1>
        <p className="text-sm text-muted mt-0.5">Review and confirm user deposit requests</p>
      </div>

      {/* Stats */}
      <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
        {[
          { label: 'Pending', value: stats.total_pending, color: 'text-amber-600' },
          { label: 'Confirmed', value: stats.total_confirmed, color: 'text-emerald' },
          { label: 'Rejected', value: stats.total_rejected, color: 'text-brick' },
          { label: 'Today', value: stats.today_deposits, color: 'text-ink' },
          { label: 'Pending Amt', value: stats.pending_amount ? Number(stats.pending_amount).toFixed(2) : '—', color: 'text-amber-600' },
          { label: 'Confirmed Amt', value: stats.confirmed_amount ? Number(stats.confirmed_amount).toFixed(2) : '—', color: 'text-emerald' },
        ].map((s) => (
          <div key={s.label} className="bg-white border border-paper2 rounded-lg p-4 text-center">
            <p className="text-xs text-muted mb-1">{s.label}</p>
            <p className={`font-display font-semibold text-lg ${s.color}`}>{s.value ?? 0}</p>
          </div>
        ))}
      </div>

      {/* Filters + bulk */}
      <div className="flex flex-wrap items-center gap-3">
        <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search reference or user…"
          className="border border-paper2 rounded-md px-3 py-2 text-sm outline-none focus:border-gold w-64" />
        <select value={statusFilter} onChange={(e) => setStatusFilter(e.target.value)}
          className="border border-paper2 rounded-md px-3 py-2 text-sm outline-none focus:border-gold bg-white">
          <option value="">All statuses</option>
          <option value="pending">Pending</option>
          <option value="confirmed">Confirmed</option>
          <option value="rejected">Rejected</option>
        </select>
        {selectedIds.length > 0 && (
          <div className="flex items-center gap-2 ml-auto">
            <span className="text-xs text-muted">{selectedIds.length} selected</span>
            <button onClick={() => bulk.mutate('confirm')} disabled={bulk.isPending}
              className="text-xs bg-emerald text-white px-3 py-1.5 rounded-md hover:bg-emerald/90 disabled:opacity-60">
              Confirm all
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
                  <input type="checkbox" onChange={toggleAll}
                    checked={selectedIds.length > 0 && selectedIds.length === deposits.filter(d => d.status === 'pending').length}
                    className="rounded" />
                </th>
                <th className="font-medium px-5 py-2.5">Reference</th>
                <th className="font-medium px-5 py-2.5">User</th>
                <th className="font-medium px-5 py-2.5">Currency</th>
                <th className="font-medium px-5 py-2.5">Amount</th>
                <th className="font-medium px-5 py-2.5">Status</th>
                <th className="font-medium px-5 py-2.5">Submitted</th>
                <th className="font-medium px-5 py-2.5">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading ? (
                <tr><td colSpan={8} className="px-5 py-8 text-center text-sm text-muted">Loading…</td></tr>
              ) : !deposits.length ? (
                <tr><td colSpan={8} className="px-5 py-8 text-center text-sm text-muted">No deposit requests found.</td></tr>
              ) : deposits.map((d) => (
                <tr key={d.id} className="hover:bg-paper/50 transition-colors">
                  <td className="px-5 py-3">
                    {d.status === 'pending' && (
                      <input type="checkbox" checked={selectedIds.includes(d.id)} onChange={() => toggleId(d.id)} className="rounded" />
                    )}
                  </td>
                  <td className="px-5 py-3 font-mono text-xs">{d.reference}</td>
                  <td className="px-5 py-3">
                    <p className="text-sm font-medium">{d.user?.name ?? '—'}</p>
                    <p className="text-xs text-muted">{d.user?.email}</p>
                  </td>
                  <td className="px-5 py-3 font-mono font-semibold text-xs">{d.currency?.code ?? '—'}</td>
                  <td className="px-5 py-3 font-mono text-emerald font-medium">+{parseFloat(d.amount).toLocaleString()}</td>
                  <td className="px-5 py-3"><StatusBadge status={d.status} /></td>
                  <td className="px-5 py-3 text-muted text-xs">{fmt(d.created_at)}</td>
                  <td className="px-5 py-3">
                    <div className="flex items-center gap-2">
                      <button onClick={() => openDetail(d)} className="text-xs border border-ink/20 px-2.5 py-1 rounded-md hover:bg-paper transition-colors">
                        View
                      </button>
                      {d.status === 'pending' && (
                        <>
                          <button onClick={() => confirm.mutate({ id: d.id })} disabled={confirm.isPending}
                            className="text-xs bg-emerald text-white px-2.5 py-1 rounded-md hover:bg-emerald/90 disabled:opacity-60 transition-colors">
                            Confirm
                          </button>
                          <button onClick={() => openDetail(d)} disabled={reject.isPending}
                            className="text-xs bg-brick text-white px-2.5 py-1 rounded-md hover:bg-brick/90 disabled:opacity-60 transition-colors">
                            Reject
                          </button>
                        </>
                      )}
                    </div>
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
              <h3 className="font-display font-semibold">Deposit {selected.reference}</h3>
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
              {/* Deposit info */}
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-2">Deposit</p>
                <div className="bg-paper rounded-md px-3">
                  <Row label="Reference" value={selected.reference} />
                  <Row label="Currency" value={selected.currency?.code} />
                  <Row label="Amount" value={`${selected.amount} ${selected.currency?.code ?? ''}`} />
                  <Row label="Status" value={selected.status} />
                  <Row label="TX Hash" value={selected.transaction_hash} />
                  <Row label="Address" value={selected.wallet_address?.address} />
                  <Row label="User note" value={selected.note} />
                  <Row label="Admin note" value={selected.admin_notes} />
                  <Row label="Submitted" value={fmt(selected.created_at)} />
                  <Row label="Confirmed at" value={fmt(selected.confirmed_at)} />
                  <Row label="Confirmed by" value={selected.confirmed_by?.name} />
                </div>
              </div>
              {/* Proof */}
              {selected.proof_document && (
                <div>
                  <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-2">Payment Proof</p>
                  {proofUrl ? (
                    /\.(jpg|jpeg|png|webp)$/i.test(selected.proof_document) ? (
                      <img src={proofUrl} alt="Payment proof" className="w-full rounded-md border border-paper2 max-h-64 object-contain" />
                    ) : (
                      <a href={proofUrl} target="_blank" rel="noreferrer" className="text-xs font-medium border border-ink/20 px-3 py-2 rounded-md hover:bg-paper inline-flex items-center gap-2">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><path d="M14 2v6h6"/></svg>
                        View document
                      </a>
                    )
                  ) : <p className="text-xs text-muted">Loading proof…</p>}
                </div>
              )}
              {/* Actions */}
              {selected.status === 'pending' && (
                <div className="space-y-3 pt-2 border-t border-paper2">
                  {!showReject ? (
                    <>
                      <div>
                        <label className="text-xs font-medium text-muted uppercase tracking-wide">Admin note (optional)</label>
                        <input type="text" value={adminNote} onChange={(e) => setAdminNote(e.target.value)} placeholder="Internal note"
                          className="w-full mt-1 border border-paper2 rounded-md px-3 py-2 text-sm outline-none focus:border-gold" />
                      </div>
                      <div className="flex gap-2">
                        <button onClick={() => confirm.mutate({ id: selected.id, note: adminNote || undefined })} disabled={confirm.isPending}
                          className="flex-1 text-sm font-medium bg-emerald text-white py-2.5 rounded-md hover:bg-emerald/90 disabled:opacity-60 transition-colors">
                          {confirm.isPending ? 'Confirming…' : 'Confirm Deposit'}
                        </button>
                        <button onClick={() => setShowReject(true)}
                          className="flex-1 text-sm font-medium bg-brick text-white py-2.5 rounded-md hover:bg-brick/90 transition-colors">
                          Reject
                        </button>
                      </div>
                    </>
                  ) : (
                    <div className="space-y-2">
                      <textarea rows={3} value={rejectNote} onChange={(e) => setRejectNote(e.target.value)}
                        placeholder="Reason for rejection (required)"
                        className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-brick resize-none" />
                      <div className="flex gap-2">
                        <button onClick={() => setShowReject(false)}
                          className="flex-1 text-sm font-medium border border-ink/20 py-2.5 rounded-md hover:bg-paper transition-colors">
                          Cancel
                        </button>
                        <button onClick={() => reject.mutate({ id: selected.id, note: rejectNote })}
                          disabled={reject.isPending || !rejectNote.trim()}
                          className="flex-1 text-sm font-medium bg-brick text-white py-2.5 rounded-md hover:bg-brick/90 disabled:opacity-60 transition-colors">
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
