'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminReconciliationCasesApi } from '@/lib/api/admin'
import { SEVERITY_COLORS, CASE_TYPE_LABELS } from '@/app/(app)/orders/_shared'
import type { ReconciliationCase, ReconciliationCaseSeverity } from '@/lib/types'

const CASE_STATUS_COLORS: Record<string, string> = {
  open:             'bg-red-100 text-red-700',
  investigating:    'bg-yellow-100 text-yellow-700',
  action_required:  'bg-orange-100 text-orange-700',
  resolved:         'bg-emerald-100 text-emerald-700',
  auto_resolved:    'bg-blue-100 text-blue-700',
}

function SummaryCards() {
  const { data } = useQuery({
    queryKey: ['recon-cases-summary'],
    queryFn: () => AdminReconciliationCasesApi.summary().then(r => r.data),
    refetchInterval: 30_000,
  })
  if (!data) return null
  const total = data.open_total ?? 0
  const critical = data.by_severity?.critical ?? 0
  const high     = data.by_severity?.high ?? 0
  return (
    <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
      <div className="bg-white border border-paper2 rounded-xl p-4">
        <p className="text-xs text-muted uppercase tracking-wider mb-1">Open Cases</p>
        <p className={`text-3xl font-bold ${total > 0 ? 'text-red-600' : 'text-emerald-700'}`}>{total}</p>
      </div>
      <div className="bg-white border border-paper2 rounded-xl p-4">
        <p className="text-xs text-muted uppercase tracking-wider mb-1">Critical</p>
        <p className={`text-3xl font-bold ${critical > 0 ? 'text-red-600' : 'text-gray-400'}`}>{critical}</p>
      </div>
      <div className="bg-white border border-paper2 rounded-xl p-4">
        <p className="text-xs text-muted uppercase tracking-wider mb-1">High Priority</p>
        <p className={`text-3xl font-bold ${high > 0 ? 'text-orange-600' : 'text-gray-400'}`}>{high}</p>
      </div>
      <div className="bg-white border border-paper2 rounded-xl p-4">
        <p className="text-xs text-muted uppercase tracking-wider mb-1">Top Type</p>
        <p className="text-sm font-semibold text-ink truncate">
          {Object.entries(data.by_type ?? {}).sort((a, b) => (b[1] as number) - (a[1] as number))[0]?.[0]
            ? CASE_TYPE_LABELS[Object.entries(data.by_type ?? {}).sort((a, b) => (b[1] as number) - (a[1] as number))[0][0]]
              ?? Object.entries(data.by_type ?? {}).sort((a, b) => (b[1] as number) - (a[1] as number))[0][0]
            : '—'}
        </p>
      </div>
    </div>
  )
}

function CaseModal({ kase, onClose }: { kase: ReconciliationCase; onClose: () => void }) {
  const qc = useQueryClient()
  const [resolution, setResolution] = useState('')

  const resolve = useMutation({
    mutationFn: () => AdminReconciliationCasesApi.resolve(kase.uuid, resolution),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['recon-cases'] }); qc.invalidateQueries({ queryKey: ['recon-cases-summary'] }); toast.success('Case resolved'); onClose() },
    onError: () => toast.error('Failed to resolve'),
  })
  const escalate = useMutation({
    mutationFn: () => AdminReconciliationCasesApi.escalate(kase.uuid),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['recon-cases'] }); toast.success('Escalated'); onClose() },
    onError: () => toast.error('Failed'),
  })
  const investigate = useMutation({
    mutationFn: () => AdminReconciliationCasesApi.investigate(kase.uuid),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['recon-cases'] }); toast.success('Marked as investigating'); onClose() },
    onError: () => toast.error('Failed'),
  })

  const isOpen = ['open', 'investigating', 'action_required'].includes(kase.status)

  return (
    <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4" onClick={onClose}>
      <div className="bg-white rounded-xl shadow-2xl p-6 max-w-2xl w-full space-y-4 max-h-[90vh] overflow-y-auto" onClick={e => e.stopPropagation()}>
        <div className="flex items-center justify-between">
          <h2 className="font-bold text-ink text-lg">Case {kase.uuid.slice(0, 8)}…</h2>
          <button onClick={onClose} className="text-muted hover:text-ink">✕</button>
        </div>

        <div className="flex flex-wrap gap-2">
          <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${CASE_STATUS_COLORS[kase.status] ?? 'bg-gray-100 text-gray-600'}`}>{kase.status.replace(/_/g, ' ')}</span>
          <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${SEVERITY_COLORS[kase.severity]}`}>{kase.severity}</span>
          <span className="px-2 py-0.5 rounded-full bg-blue-50 text-blue-700 text-xs">{CASE_TYPE_LABELS[kase.case_type] ?? kase.case_type}</span>
        </div>

        <p className="text-sm text-muted">{kase.description}</p>

        <div className="bg-paper rounded-lg p-3 space-y-2 text-xs font-mono">
          {kase.order_uuid && <div><span className="text-muted">Order: </span><span className="text-ink">{kase.order_uuid}</span></div>}
          {kase.provider && <div><span className="text-muted">Provider: </span><span className="text-ink">{kase.provider}</span></div>}
          {kase.expected_state && <div><span className="text-muted">Expected: </span><span className="text-ink">{kase.expected_state}</span></div>}
          {kase.actual_state && <div><span className="text-muted">Actual: </span><span className="text-ink">{kase.actual_state}</span></div>}
          <div><span className="text-muted">Created: </span><span className="text-ink">{new Date(kase.created_at).toLocaleString()}</span></div>
        </div>

        {kase.order && (
          <div className="bg-paper rounded-lg p-3 space-y-2 text-xs">
            <p className="font-semibold text-ink">Order events</p>
            <div className="space-y-1">
              {(kase.order.events ?? []).slice(-6).map((ev, i) => (
                <div key={i} className="flex items-start gap-2">
                  <div className="w-1.5 h-1.5 rounded-full bg-gold mt-1 shrink-0" />
                  <span className="font-mono text-ink">{ev.from_status ?? '—'} → {ev.to_status}</span>
                  {ev.reason && <span className="text-muted">· {ev.reason}</span>}
                </div>
              ))}
            </div>
          </div>
        )}

        {isOpen && (
          <div className="space-y-3 border-t border-paper2 pt-4">
            {kase.status === 'open' && (
              <button onClick={() => investigate.mutate()} disabled={investigate.isPending}
                className="w-full py-2 bg-yellow-50 border border-yellow-200 text-yellow-800 text-sm rounded-lg hover:bg-yellow-100">
                {investigate.isPending ? 'Saving…' : 'Mark as Investigating'}
              </button>
            )}
            {kase.status !== 'action_required' && (
              <button onClick={() => escalate.mutate()} disabled={escalate.isPending}
                className="w-full py-2 bg-orange-50 border border-orange-200 text-orange-700 text-sm rounded-lg hover:bg-orange-100">
                {escalate.isPending ? 'Saving…' : 'Escalate to Action Required'}
              </button>
            )}
            <div className="space-y-2">
              <textarea value={resolution} onChange={e => setResolution(e.target.value)} placeholder="Resolution notes (min 10 characters)" rows={3}
                className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm resize-none" />
              <button onClick={() => resolve.mutate()} disabled={resolve.isPending || resolution.length < 10}
                className="w-full py-2.5 bg-emerald-600 text-white text-sm rounded-lg font-medium hover:bg-emerald-700 disabled:opacity-40">
                {resolve.isPending ? 'Resolving…' : 'Resolve Case'}
              </button>
            </div>
          </div>
        )}

        {kase.resolution && (
          <div className="bg-emerald-50 border border-emerald-200 rounded-lg p-3 text-sm text-emerald-800">
            <p className="font-semibold mb-1">Resolution</p>
            <p>{kase.resolution}</p>
            {kase.resolved_at && <p className="text-xs mt-1">{new Date(kase.resolved_at).toLocaleString()}</p>}
          </div>
        )}
      </div>
    </div>
  )
}

export default function ReconciliationCasesPage() {
  const [selected, setSelected] = useState<ReconciliationCase | null>(null)
  const [filters, setFilters] = useState({ status: '', severity: '', case_type: '' })
  const [includeResolved, setIncludeResolved] = useState(false)

  const params: Record<string, unknown> = { ...filters }
  if (includeResolved) params.include_resolved = true

  const { data, isLoading } = useQuery({
    queryKey: ['recon-cases', params],
    queryFn: () => AdminReconciliationCasesApi.list(params).then(r => r.data),
    refetchInterval: 30_000,
  })
  const cases: ReconciliationCase[] = data?.data ?? data ?? []

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold text-ink">Reconciliation Cases</h1>
        <p className="text-sm text-muted mt-0.5">Swap-specific anomalies detected by the reconciliation engine</p>
      </div>

      <SummaryCards />

      {/* Filters */}
      <div className="flex flex-wrap gap-2 items-center">
        <select value={filters.status} onChange={e => setFilters(f => ({ ...f, status: e.target.value }))}
          className="border border-paper2 rounded-lg px-3 py-2 text-sm">
          <option value="">All statuses</option>
          {['open','investigating','action_required','resolved','auto_resolved'].map(s =>
            <option key={s} value={s}>{s.replace(/_/g, ' ')}</option>)}
        </select>
        <select value={filters.severity} onChange={e => setFilters(f => ({ ...f, severity: e.target.value }))}
          className="border border-paper2 rounded-lg px-3 py-2 text-sm">
          <option value="">All severities</option>
          {['low','medium','high','critical'].map(s => <option key={s} value={s}>{s}</option>)}
        </select>
        <select value={filters.case_type} onChange={e => setFilters(f => ({ ...f, case_type: e.target.value }))}
          className="border border-paper2 rounded-lg px-3 py-2 text-sm">
          <option value="">All types</option>
          {Object.entries(CASE_TYPE_LABELS).map(([k,v]) => <option key={k} value={k}>{v}</option>)}
        </select>
        <label className="flex items-center gap-2 text-sm text-muted">
          <input type="checkbox" checked={includeResolved} onChange={e => setIncludeResolved(e.target.checked)} />
          Include resolved
        </label>
      </div>

      {isLoading ? (
        <div className="animate-pulse h-64 bg-paper2 rounded-xl" />
      ) : (
        <div className="bg-white rounded-xl border border-paper2 overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="bg-paper border-b border-paper2">
              <tr>
                {['Case ID','Order','Type','Severity','Status','Provider','Created','Actions'].map(h => (
                  <th key={h} className="px-4 py-3 text-left text-xs font-medium text-muted uppercase whitespace-nowrap">{h}</th>
                ))}
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {cases.map(c => (
                <tr key={c.uuid} className="hover:bg-paper/50">
                  <td className="px-4 py-3 font-mono text-xs text-muted">{c.uuid.slice(0, 8)}…</td>
                  <td className="px-4 py-3 font-mono text-xs">{c.order_uuid?.slice(0, 8) ?? '—'}</td>
                  <td className="px-4 py-3 text-xs">{CASE_TYPE_LABELS[c.case_type] ?? c.case_type}</td>
                  <td className="px-4 py-3">
                    <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${SEVERITY_COLORS[c.severity]}`}>{c.severity}</span>
                  </td>
                  <td className="px-4 py-3">
                    <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${CASE_STATUS_COLORS[c.status] ?? 'bg-gray-100 text-gray-600'}`}>
                      {c.status.replace(/_/g, ' ')}
                    </span>
                  </td>
                  <td className="px-4 py-3 text-xs text-muted">{c.provider ?? '—'}</td>
                  <td className="px-4 py-3 text-xs text-muted whitespace-nowrap">{new Date(c.created_at).toLocaleDateString()}</td>
                  <td className="px-4 py-3">
                    <button onClick={() => setSelected(c)} className="text-xs px-2 py-1 border border-paper2 rounded hover:bg-paper">
                      {['open','investigating','action_required'].includes(c.status) ? 'Manage' : 'View'}
                    </button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          {cases.length === 0 && <p className="text-center text-muted py-10 text-sm">No cases found</p>}
        </div>
      )}

      {selected && <CaseModal kase={selected} onClose={() => setSelected(null)} />}
    </div>
  )
}
