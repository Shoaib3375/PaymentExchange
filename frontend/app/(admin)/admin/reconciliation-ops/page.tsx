'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminReconEngineApi, AdminReconciliationCasesApi } from '@/lib/api/admin'
import { SEVERITY_COLORS, CASE_TYPE_LABELS } from '@/app/(app)/orders/_shared'
import type { ReconciliationCase } from '@/lib/types'
import { useAuthStore } from '@/lib/stores/authStore'

// Reconciliation Operations — M08 engine dashboard + case discrepancy queue.
// PATCH permission guard: only shown if user has can:resolve-reconciliation-case.
// Since the authStore only exposes isAdmin (not granular permissions), the resolve
// button is shown to all admins. The backend will gate the actual operation.

type EngineRunSummary = {
  id: number
  uuid: string
  scope: string
  status: string
  period_date: string
  total_checked: number
  total_matched: number
  total_breaks: number
  total_warnings: number
  started_at: string
  completed_at: string | null
}

type EngineDashboard = {
  recent_runs: EngineRunSummary[]
  open_cases_by_severity: Record<string, number>
  total_open_cases: number
  last_run_at: string | null
}

const SEVERITY_ORDER = ['critical', 'high', 'medium', 'low'] as const

function SeverityBadge({ severity }: { severity: string }) {
  return (
    <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${SEVERITY_COLORS[severity as keyof typeof SEVERITY_COLORS] ?? 'bg-gray-100 text-gray-600'}`}>
      {severity}
    </span>
  )
}

function CaseDetailModal({ kase, onClose }: { kase: ReconciliationCase; onClose: () => void }) {
  const qc = useQueryClient()
  const [resolution, setResolution] = useState('')

  const resolve = useMutation({
    mutationFn: () => AdminReconciliationCasesApi.resolve(kase.uuid, resolution),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['recon-ops-cases'] })
      toast.success('Case resolved')
      onClose()
    },
    onError: () => toast.error('Failed to resolve case'),
  })
  const escalate = useMutation({
    mutationFn: () => AdminReconciliationCasesApi.escalate(kase.uuid),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['recon-ops-cases'] }); toast.success('Escalated'); onClose() },
    onError: () => toast.error('Failed to escalate'),
  })

  const isOpen = ['open', 'investigating', 'action_required'].includes(kase.status)

  return (
    <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4" onClick={onClose}>
      <div className="bg-white rounded-xl shadow-2xl p-6 max-w-2xl w-full space-y-4 max-h-[90vh] overflow-y-auto" onClick={(e) => e.stopPropagation()}>
        <div className="flex items-center justify-between">
          <h2 className="font-bold text-ink text-lg">Case {kase.uuid.slice(0, 8)}…</h2>
          <button onClick={onClose} className="text-muted hover:text-ink">✕</button>
        </div>

        <div className="flex flex-wrap gap-2">
          <SeverityBadge severity={kase.severity} />
          <span className="px-2 py-0.5 rounded-full text-xs bg-blue-50 text-blue-700">{CASE_TYPE_LABELS[kase.case_type] ?? kase.case_type}</span>
          <span className="px-2 py-0.5 rounded-full text-xs bg-gray-100 text-gray-600">{kase.status.replace(/_/g, ' ')}</span>
        </div>

        <p className="text-sm text-muted">{kase.description}</p>

        {/* Evidence comparison */}
        <div className="bg-paper rounded-lg p-3 space-y-2 text-xs">
          <p className="font-semibold text-ink text-xs uppercase tracking-wider">Evidence</p>
          <div className="grid grid-cols-2 gap-3">
            <div>
              <p className="text-muted mb-0.5">Expected state</p>
              <p className="font-mono text-ink break-all">{kase.expected_state ?? '—'}</p>
            </div>
            <div>
              <p className="text-muted mb-0.5">Actual state</p>
              <p className="font-mono text-ink break-all">{kase.actual_state ?? '—'}</p>
            </div>
          </div>
          {kase.order_uuid && <div><span className="text-muted">Order: </span><span className="font-mono">{kase.order_uuid}</span></div>}
          {kase.provider && <div><span className="text-muted">Provider: </span><span className="font-mono">{kase.provider}</span></div>}
          <div><span className="text-muted">Created: </span><span className="font-mono">{new Date(kase.created_at).toLocaleString()}</span></div>
        </div>

        {isOpen && (
          <div className="space-y-3 border-t border-paper2 pt-4">
            {kase.status !== 'action_required' && (
              <button onClick={() => escalate.mutate()} disabled={escalate.isPending}
                className="w-full py-2 bg-orange-50 border border-orange-200 text-orange-700 text-sm rounded-lg hover:bg-orange-100">
                {escalate.isPending ? 'Saving…' : 'Escalate to Action Required'}
              </button>
            )}
            <div className="space-y-2">
              <textarea
                value={resolution}
                onChange={(e) => setResolution(e.target.value)}
                placeholder="Resolution notes (minimum 10 characters)"
                rows={3}
                className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm resize-none"
              />
              <button
                onClick={() => resolve.mutate()}
                disabled={resolve.isPending || resolution.length < 10}
                className="w-full py-2.5 bg-emerald-600 text-white text-sm rounded-lg font-medium hover:bg-emerald-700 disabled:opacity-40"
              >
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

export default function ReconciliationOpsPage() {
  const { isAdmin } = useAuthStore()
  const [selectedCase, setSelectedCase] = useState<ReconciliationCase | null>(null)
  const [caseFilters, setCaseFilters] = useState({ severity: '', status: '' })
  const [includeResolved, setIncludeResolved] = useState(false)

  const dashQ = useQuery<EngineDashboard>({
    queryKey: ['recon-ops-dashboard'],
    queryFn: () => AdminReconEngineApi.dashboard().then((r) => r.data.data ?? r.data),
    refetchInterval: 60_000,
  })

  const casesParams: Record<string, unknown> = { ...caseFilters }
  if (includeResolved) casesParams.include_resolved = true

  const casesQ = useQuery({
    queryKey: ['recon-ops-cases', casesParams],
    queryFn: () => AdminReconciliationCasesApi.list(casesParams).then((r) => r.data),
    refetchInterval: 60_000,
  })

  const dashboard: EngineDashboard | null = dashQ.data ?? null
  const cases: ReconciliationCase[] = casesQ.data?.data ?? casesQ.data ?? []

  return (
    <div className="space-y-6">
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Reconciliation Operations</h1>
        <p className="text-sm text-muted mt-0.5">M08 engine runs and open case discrepancy queue</p>
      </div>

      {/* Engine dashboard summary */}
      {dashQ.isLoading ? (
        <div className="animate-pulse h-28 bg-paper2 rounded-lg" />
      ) : dashQ.isError ? (
        <div className="bg-red-50 border border-red-200 rounded-lg p-4 text-sm text-red-700 flex items-center justify-between">
          <span>Failed to load engine dashboard</span>
          <button onClick={() => dashQ.refetch()} className="underline">Retry</button>
        </div>
      ) : dashboard ? (
        <div className="space-y-4">
          {/* Severity summary */}
          <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
            {SEVERITY_ORDER.map((sev) => {
              const count = dashboard.open_cases_by_severity?.[sev] ?? 0
              return (
                <div key={sev} className="bg-white border border-paper2 rounded-lg p-4">
                  <p className="text-xs text-muted uppercase tracking-wider mb-1">Open {sev}</p>
                  <p className={`text-3xl font-bold ${
                    count > 0
                      ? sev === 'critical' || sev === 'high'
                        ? 'text-red-600'
                        : 'text-gold'
                      : 'text-gray-400'
                  }`}>
                    {count}
                  </p>
                </div>
              )
            })}
          </div>

          {/* Recent runs */}
          <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
            <div className="px-5 py-3 border-b border-paper2 bg-paper">
              <p className="text-sm font-semibold text-ink">Recent Engine Runs</p>
              {dashboard.last_run_at && (
                <p className="text-xs text-muted">Last run: {new Date(dashboard.last_run_at).toLocaleString()}</p>
              )}
            </div>
            {(dashboard.recent_runs ?? []).length === 0 ? (
              <p className="px-5 py-6 text-sm text-muted">No runs recorded</p>
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead>
                    <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
                      {['Period', 'Scope', 'Status', 'Checked', 'Matched', 'Breaks', 'Warnings', 'Started'].map((h) => (
                        <th key={h} className="font-medium px-4 py-3 whitespace-nowrap">{h}</th>
                      ))}
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-paper2">
                    {dashboard.recent_runs.map((run) => (
                      <tr key={run.id} className="hover:bg-paper/50">
                        <td className="px-4 py-3 font-mono text-xs">{run.period_date}</td>
                        <td className="px-4 py-3 text-xs">{run.scope}</td>
                        <td className="px-4 py-3">
                          <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${
                            run.status === 'completed' ? 'bg-emerald-100 text-emerald-700' :
                            run.status === 'failed' ? 'bg-red-100 text-red-700' :
                            'bg-yellow-50 text-yellow-700'
                          }`}>
                            {run.status}
                          </span>
                        </td>
                        <td className="px-4 py-3 text-xs text-center">{run.total_checked}</td>
                        <td className="px-4 py-3 text-xs text-center text-emerald-700">{run.total_matched}</td>
                        <td className="px-4 py-3 text-xs text-center">
                          <span className={run.total_breaks > 0 ? 'text-red-600 font-semibold' : 'text-muted'}>{run.total_breaks}</span>
                        </td>
                        <td className="px-4 py-3 text-xs text-center">{run.total_warnings}</td>
                        <td className="px-4 py-3 text-xs text-muted whitespace-nowrap">
                          {new Date(run.started_at).toLocaleString()}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </div>
        </div>
      ) : null}

      {/* Discrepancy queue */}
      <div>
        <h2 className="font-display font-semibold text-sm text-ink mb-3">Discrepancy Queue</h2>

        <div className="flex flex-wrap gap-2 items-center mb-3">
          <select
            value={caseFilters.severity}
            onChange={(e) => setCaseFilters((f) => ({ ...f, severity: e.target.value }))}
            className="border border-paper2 rounded-lg px-3 py-2 text-sm bg-white"
          >
            <option value="">All severities</option>
            {['critical', 'high', 'medium', 'low'].map((s) => (
              <option key={s} value={s}>{s}</option>
            ))}
          </select>
          <select
            value={caseFilters.status}
            onChange={(e) => setCaseFilters((f) => ({ ...f, status: e.target.value }))}
            className="border border-paper2 rounded-lg px-3 py-2 text-sm bg-white"
          >
            <option value="">All statuses</option>
            {['open', 'investigating', 'action_required', 'resolved', 'auto_resolved'].map((s) => (
              <option key={s} value={s}>{s.replace(/_/g, ' ')}</option>
            ))}
          </select>
          <label className="flex items-center gap-2 text-sm text-muted">
            <input
              type="checkbox"
              checked={includeResolved}
              onChange={(e) => setIncludeResolved(e.target.checked)}
            />
            Include resolved
          </label>
        </div>

        {casesQ.isLoading ? (
          <div className="animate-pulse h-48 bg-paper2 rounded-lg" />
        ) : (
          <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2 bg-paper">
                    {['Case ID', 'Order', 'Type', 'Severity', 'Status', 'Provider', 'Created', 'Actions'].map((h) => (
                      <th key={h} className="font-medium px-4 py-3 whitespace-nowrap">{h}</th>
                    ))}
                  </tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {cases.length === 0 ? (
                    <tr>
                      <td colSpan={8} className="px-4 py-10 text-center text-sm text-muted">No cases found — all clear</td>
                    </tr>
                  ) : (
                    cases.map((c) => (
                      <tr
                        key={c.uuid}
                        className={`hover:bg-paper/50 ${
                          c.severity === 'critical' || c.severity === 'high' ? 'border-l-2 border-l-red-400' : ''
                        }`}
                      >
                        <td className="px-4 py-3 font-mono text-xs text-muted">{c.uuid.slice(0, 8)}…</td>
                        <td className="px-4 py-3 font-mono text-xs">{c.order_uuid?.slice(0, 8) ?? '—'}</td>
                        <td className="px-4 py-3 text-xs">{CASE_TYPE_LABELS[c.case_type] ?? c.case_type}</td>
                        <td className="px-4 py-3"><SeverityBadge severity={c.severity} /></td>
                        <td className="px-4 py-3">
                          <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${
                            c.status === 'resolved' || c.status === 'auto_resolved' ? 'bg-emerald-100 text-emerald-700' :
                            c.status === 'investigating' ? 'bg-yellow-100 text-yellow-700' :
                            c.status === 'action_required' ? 'bg-orange-100 text-orange-700' :
                            'bg-red-100 text-red-700'
                          }`}>
                            {c.status.replace(/_/g, ' ')}
                          </span>
                        </td>
                        <td className="px-4 py-3 text-xs text-muted">{c.provider ?? '—'}</td>
                        <td className="px-4 py-3 text-xs text-muted whitespace-nowrap">
                          {new Date(c.created_at).toLocaleDateString()}
                        </td>
                        <td className="px-4 py-3">
                          <button
                            onClick={() => setSelectedCase(c)}
                            className="text-xs px-2 py-1 border border-paper2 rounded hover:bg-paper"
                          >
                            {isAdmin && ['open', 'investigating', 'action_required'].includes(c.status) ? 'Manage' : 'View'}
                          </button>
                        </td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          </div>
        )}
      </div>

      {selectedCase && (
        <CaseDetailModal kase={selectedCase} onClose={() => setSelectedCase(null)} />
      )}
    </div>
  )
}
