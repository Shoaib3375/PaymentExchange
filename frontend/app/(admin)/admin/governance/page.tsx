'use client'
import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { AdminGovernanceApi } from '@/lib/api/admin'
import { TableRowSkeleton } from '@/components/shared/Skeleton'

// All values rendered as-is from API — no Number/parseFloat on money.

type GovernanceSummary = {
  pending_approvals: number
  completed_approvals_today: number
  rejected_today: number
  emergency_overrides_last_30_days: number
  permission_changes_last_7_days: number
}

type ApprovalRequest = {
  id: number
  uuid: string
  action_type: string
  status: string
  requested_by: string | null
  approved_by: string | null
  rejected_by: string | null
  description: string | null
  metadata: Record<string, unknown> | null
  emergency_override: boolean
  created_at: string
  updated_at: string
}

type PermissionChange = {
  id: number
  user_id: number
  user_name: string | null
  changed_by: string | null
  change_type: string
  permission: string | null
  role: string | null
  reason: string | null
  created_at: string
}

type Paginated<T> = {
  data: T[]
  current_page: number
  last_page: number
  total: number
  per_page: number
}

function StatusPill({ status }: { status: string }) {
  const cls =
    status === 'approved' ? 'bg-emerald-100 text-emerald-700' :
    status === 'rejected' ? 'bg-red-100 text-red-700' :
    status === 'PENDING' || status === 'pending' ? 'bg-yellow-100 text-yellow-700' :
    status === 'ESCALATED' || status === 'escalated' ? 'bg-orange-100 text-orange-700' :
    'bg-gray-100 text-gray-500'
  return (
    <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${cls}`}>
      {status.toLowerCase().replace(/_/g, ' ')}
    </span>
  )
}

export default function GovernanceDashboardPage() {
  const [approvalsTab, setApprovalsTab] = useState<'pending' | 'history'>('pending')
  const [approvalsPage, setApprovalsPage] = useState(1)
  const [historyPage, setHistoryPage] = useState(1)
  const [permPage, setPermPage] = useState(1)

  const summaryQ = useQuery<GovernanceSummary>({
    queryKey: ['governance-summary'],
    queryFn: () => AdminGovernanceApi.summary().then((r) => r.data.data ?? r.data),
    refetchInterval: 60_000,
  })

  const pendingQ = useQuery<Paginated<ApprovalRequest>>({
    queryKey: ['approval-requests-pending', approvalsPage],
    queryFn: () =>
      AdminGovernanceApi.approvalRequests({ status: 'PENDING', page: approvalsPage }).then((r) => r.data),
    refetchInterval: 30_000,
    enabled: approvalsTab === 'pending',
  })

  const historyQ = useQuery<Paginated<ApprovalRequest>>({
    queryKey: ['approval-requests-history', historyPage],
    queryFn: () =>
      AdminGovernanceApi.approvalRequests({ exclude_pending: true, page: historyPage }).then((r) => r.data),
    enabled: approvalsTab === 'history',
  })

  const emergencyQ = useQuery<Paginated<ApprovalRequest>>({
    queryKey: ['emergency-overrides'],
    queryFn: () =>
      AdminGovernanceApi.approvalRequests({ emergency_override: true, per_page: 20 }).then((r) => r.data),
    refetchInterval: 60_000,
  })

  const permHistoryQ = useQuery<Paginated<PermissionChange>>({
    queryKey: ['permission-history', permPage],
    queryFn: () =>
      AdminGovernanceApi.permissionHistory({ page: permPage }).then((r) => r.data),
    refetchInterval: 60_000,
  })

  const summary = summaryQ.data
  const pending: ApprovalRequest[] = pendingQ.data?.data ?? []
  const history: ApprovalRequest[] = historyQ.data?.data ?? []
  const emergencies: ApprovalRequest[] = emergencyQ.data?.data ?? []
  const permChanges: PermissionChange[] = permHistoryQ.data?.data ?? []

  return (
    <div className="space-y-6">
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Governance Dashboard</h1>
        <p className="text-sm text-muted mt-0.5">Approval requests, permission changes, and emergency overrides.</p>
      </div>

      {/* Summary row */}
      {summaryQ.isLoading ? (
        <div className="grid grid-cols-2 sm:grid-cols-5 gap-3">
          {Array.from({ length: 5 }).map((_, i) => (
            <div key={i} className="animate-pulse h-20 bg-paper2 rounded-lg" />
          ))}
        </div>
      ) : summaryQ.isError ? (
        <div className="bg-red-50 border border-red-200 rounded-lg p-4 text-sm text-red-700 flex items-center justify-between">
          <span>Failed to load governance summary</span>
          <button onClick={() => summaryQ.refetch()} className="underline">Retry</button>
        </div>
      ) : summary ? (
        <div className="grid grid-cols-2 sm:grid-cols-5 gap-3">
          <div className="bg-white border border-paper2 rounded-lg p-4">
            <p className="text-xs text-muted uppercase tracking-wider mb-1">Pending</p>
            <p className={`text-3xl font-bold ${summary.pending_approvals > 0 ? 'text-gold' : 'text-gray-400'}`}>
              {summary.pending_approvals}
            </p>
          </div>
          <div className="bg-white border border-paper2 rounded-lg p-4">
            <p className="text-xs text-muted uppercase tracking-wider mb-1">Completed Today</p>
            <p className="text-3xl font-bold text-emerald-700">{summary.completed_approvals_today}</p>
          </div>
          <div className="bg-white border border-paper2 rounded-lg p-4">
            <p className="text-xs text-muted uppercase tracking-wider mb-1">Rejected Today</p>
            <p className={`text-3xl font-bold ${summary.rejected_today > 0 ? 'text-brick' : 'text-gray-400'}`}>
              {summary.rejected_today}
            </p>
          </div>
          <div className="bg-white border border-paper2 rounded-lg p-4">
            <p className="text-xs text-muted uppercase tracking-wider mb-1">Emergency (30d)</p>
            <p className={`text-3xl font-bold ${summary.emergency_overrides_last_30_days > 0 ? 'text-red-600' : 'text-gray-400'}`}>
              {summary.emergency_overrides_last_30_days}
            </p>
          </div>
          <div className="bg-white border border-paper2 rounded-lg p-4">
            <p className="text-xs text-muted uppercase tracking-wider mb-1">Perm Changes (7d)</p>
            <p className={`text-3xl font-bold ${summary.permission_changes_last_7_days > 0 ? 'text-gold' : 'text-gray-400'}`}>
              {summary.permission_changes_last_7_days}
            </p>
          </div>
        </div>
      ) : null}

      {/* Emergency overrides */}
      {(emergencies.length > 0 || emergencyQ.isLoading) && (
        <div className="bg-red-50 border border-red-200 rounded-lg overflow-hidden">
          <div className="px-5 py-3 border-b border-red-200 bg-red-100 flex items-center gap-2">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#b91c1c" strokeWidth="2"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
            <p className="text-sm font-semibold text-red-800">Emergency Override Events</p>
          </div>
          {emergencyQ.isLoading ? (
            <div className="animate-pulse h-16 bg-red-50 m-4 rounded" />
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="text-left text-xs text-red-700 uppercase tracking-wide border-b border-red-200">
                    {['ID', 'Action Type', 'Status', 'Requested By', 'Description', 'Date'].map((h) => (
                      <th key={h} className="font-medium px-4 py-2 whitespace-nowrap">{h}</th>
                    ))}
                  </tr>
                </thead>
                <tbody className="divide-y divide-red-200">
                  {emergencies.map((req) => (
                    <tr key={req.id} className="hover:bg-red-100/50">
                      <td className="px-4 py-2 font-mono text-xs text-red-700">{req.id}</td>
                      <td className="px-4 py-2 text-xs font-medium text-red-800">{req.action_type}</td>
                      <td className="px-4 py-2"><StatusPill status={req.status} /></td>
                      <td className="px-4 py-2 text-xs text-muted">{req.requested_by ?? '—'}</td>
                      <td className="px-4 py-2 text-xs text-muted max-w-xs truncate">{req.description ?? '—'}</td>
                      <td className="px-4 py-2 text-xs text-muted whitespace-nowrap">
                        {new Date(req.created_at).toLocaleString()}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}

      {/* Approvals queue */}
      <div>
        <div className="flex gap-1 border-b border-paper2 mb-4">
          {(['pending', 'history'] as const).map((t) => (
            <button
              key={t}
              onClick={() => setApprovalsTab(t)}
              className={`px-4 py-2 text-sm font-medium border-b-2 -mb-px transition-colors capitalize ${
                approvalsTab === t ? 'border-gold text-ink' : 'border-transparent text-muted hover:text-ink'
              }`}
            >
              {t === 'pending' ? 'Pending Approvals' : 'Completed / Rejected'}
            </button>
          ))}
        </div>

        {approvalsTab === 'pending' && (
          <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2 bg-paper">
                    {['ID', 'Action Type', 'Status', 'Requested By', 'Description', 'Emergency', 'Requested At'].map((h) => (
                      <th key={h} className="font-medium px-4 py-3 whitespace-nowrap">{h}</th>
                    ))}
                  </tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {pendingQ.isLoading
                    ? Array.from({ length: 4 }).map((_, i) => <TableRowSkeleton key={i} cols={7} />)
                    : pending.length === 0
                      ? (
                        <tr>
                          <td colSpan={7} className="px-4 py-10 text-center text-sm text-muted">No pending approvals</td>
                        </tr>
                      )
                      : pending.map((req) => (
                        <tr key={req.id} className="hover:bg-paper/50">
                          <td className="px-4 py-3 font-mono text-xs text-muted">{req.id}</td>
                          <td className="px-4 py-3 text-xs font-medium">{req.action_type}</td>
                          <td className="px-4 py-3"><StatusPill status={req.status} /></td>
                          <td className="px-4 py-3 text-xs text-muted">{req.requested_by ?? '—'}</td>
                          <td className="px-4 py-3 text-xs text-muted max-w-xs truncate">{req.description ?? '—'}</td>
                          <td className="px-4 py-3 text-center">
                            {req.emergency_override
                              ? <span className="px-2 py-0.5 rounded-full text-[11px] bg-red-100 text-red-700 font-medium">YES</span>
                              : <span className="text-muted text-xs">—</span>
                            }
                          </td>
                          <td className="px-4 py-3 text-xs text-muted whitespace-nowrap">
                            {new Date(req.created_at).toLocaleString()}
                          </td>
                        </tr>
                      ))
                  }
                </tbody>
              </table>
            </div>
            {pendingQ.data && pendingQ.data.last_page > 1 && (
              <div className="px-4 py-3 border-t border-paper2 flex items-center justify-between text-xs text-muted">
                <span>Page {pendingQ.data.current_page} of {pendingQ.data.last_page}</span>
                <div className="flex gap-2">
                  <button disabled={approvalsPage <= 1} onClick={() => setApprovalsPage((p) => p - 1)}
                    className="px-2 py-1 border border-paper2 rounded hover:bg-paper disabled:opacity-40">← Prev</button>
                  <button disabled={approvalsPage >= pendingQ.data.last_page} onClick={() => setApprovalsPage((p) => p + 1)}
                    className="px-2 py-1 border border-paper2 rounded hover:bg-paper disabled:opacity-40">Next →</button>
                </div>
              </div>
            )}
          </div>
        )}

        {approvalsTab === 'history' && (
          <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2 bg-paper">
                    {['ID', 'Action Type', 'Status', 'Requested By', 'Approved/Rejected By', 'Emergency', 'Date'].map((h) => (
                      <th key={h} className="font-medium px-4 py-3 whitespace-nowrap">{h}</th>
                    ))}
                  </tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {historyQ.isLoading
                    ? Array.from({ length: 5 }).map((_, i) => <TableRowSkeleton key={i} cols={7} />)
                    : history.length === 0
                      ? (
                        <tr>
                          <td colSpan={7} className="px-4 py-10 text-center text-sm text-muted">No completed approvals</td>
                        </tr>
                      )
                      : history.map((req) => (
                        <tr key={req.id} className="hover:bg-paper/50">
                          <td className="px-4 py-3 font-mono text-xs text-muted">{req.id}</td>
                          <td className="px-4 py-3 text-xs font-medium">{req.action_type}</td>
                          <td className="px-4 py-3"><StatusPill status={req.status} /></td>
                          <td className="px-4 py-3 text-xs text-muted">{req.requested_by ?? '—'}</td>
                          <td className="px-4 py-3 text-xs text-muted">
                            {req.approved_by ?? req.rejected_by ?? '—'}
                          </td>
                          <td className="px-4 py-3 text-center">
                            {req.emergency_override
                              ? <span className="px-2 py-0.5 rounded-full text-[11px] bg-red-100 text-red-700 font-medium">YES</span>
                              : <span className="text-muted text-xs">—</span>
                            }
                          </td>
                          <td className="px-4 py-3 text-xs text-muted whitespace-nowrap">
                            {new Date(req.updated_at).toLocaleString()}
                          </td>
                        </tr>
                      ))
                  }
                </tbody>
              </table>
            </div>
            {historyQ.data && historyQ.data.last_page > 1 && (
              <div className="px-4 py-3 border-t border-paper2 flex items-center justify-between text-xs text-muted">
                <span>Page {historyQ.data.current_page} of {historyQ.data.last_page}</span>
                <div className="flex gap-2">
                  <button disabled={historyPage <= 1} onClick={() => setHistoryPage((p) => p - 1)}
                    className="px-2 py-1 border border-paper2 rounded hover:bg-paper disabled:opacity-40">← Prev</button>
                  <button disabled={historyPage >= historyQ.data.last_page} onClick={() => setHistoryPage((p) => p + 1)}
                    className="px-2 py-1 border border-paper2 rounded hover:bg-paper disabled:opacity-40">Next →</button>
                </div>
              </div>
            )}
          </div>
        )}
      </div>

      {/* Permission changes log */}
      <div>
        <h2 className="font-display font-semibold text-sm text-ink mb-3">Permission Changes Log</h2>
        <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2 bg-paper">
                  {['User', 'Changed By', 'Change Type', 'Permission / Role', 'Reason', 'Date'].map((h) => (
                    <th key={h} className="font-medium px-4 py-3 whitespace-nowrap">{h}</th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-paper2">
                {permHistoryQ.isLoading
                  ? Array.from({ length: 5 }).map((_, i) => <TableRowSkeleton key={i} cols={6} />)
                  : permChanges.length === 0
                    ? (
                      <tr>
                        <td colSpan={6} className="px-4 py-10 text-center text-sm text-muted">No permission changes recorded</td>
                      </tr>
                    )
                    : permChanges.map((pc) => (
                      <tr key={pc.id} className="hover:bg-paper/50">
                        <td className="px-4 py-3 text-sm">{pc.user_name ?? `User #${pc.user_id}`}</td>
                        <td className="px-4 py-3 text-xs text-muted">{pc.changed_by ?? '—'}</td>
                        <td className="px-4 py-3">
                          <span className="px-2 py-0.5 rounded-full text-[11px] font-medium bg-blue-100 text-blue-700">
                            {pc.change_type}
                          </span>
                        </td>
                        <td className="px-4 py-3 font-mono text-xs">{pc.permission ?? pc.role ?? '—'}</td>
                        <td className="px-4 py-3 text-xs text-muted max-w-xs truncate">{pc.reason ?? '—'}</td>
                        <td className="px-4 py-3 text-xs text-muted whitespace-nowrap">
                          {new Date(pc.created_at).toLocaleString()}
                        </td>
                      </tr>
                    ))
                }
              </tbody>
            </table>
          </div>
          {permHistoryQ.data && permHistoryQ.data.last_page > 1 && (
            <div className="px-4 py-3 border-t border-paper2 flex items-center justify-between text-xs text-muted">
              <span>Page {permHistoryQ.data.current_page} of {permHistoryQ.data.last_page}</span>
              <div className="flex gap-2">
                <button disabled={permPage <= 1} onClick={() => setPermPage((p) => p - 1)}
                  className="px-2 py-1 border border-paper2 rounded hover:bg-paper disabled:opacity-40">← Prev</button>
                <button disabled={permPage >= permHistoryQ.data.last_page} onClick={() => setPermPage((p) => p + 1)}
                  className="px-2 py-1 border border-paper2 rounded hover:bg-paper disabled:opacity-40">Next →</button>
              </div>
            </div>
          )}
        </div>
      </div>
    </div>
  )
}
