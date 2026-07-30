'use client'
import { useQuery } from '@tanstack/react-query'
import { AdminLogApi } from '@/lib/api/admin'
import { TableRowSkeleton } from '@/components/shared/Skeleton'
import type { ActivityLog } from '@/lib/types'

export default function AdminLogsPage() {
  const { data, isLoading } = useQuery({
    queryKey: ['admin-logs'],
    queryFn: () => AdminLogApi.list().then((r) => r.data),
    refetchInterval: 30_000,
  })

  const logs: ActivityLog[] = data?.data ?? data ?? []

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Activity Logs</h1>
        <p className="text-sm text-muted mt-0.5">All admin actions — auto-refreshes every 30s</p>
      </div>

      <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
                <th className="font-medium px-5 py-3">Action</th>
                <th className="font-medium px-5 py-3">By</th>
                <th className="font-medium px-5 py-3">Time</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading
                ? Array.from({ length: 8 }).map((_, i) => <TableRowSkeleton key={i} cols={3} />)
                : logs.length === 0
                  ? <tr><td colSpan={3} className="px-5 py-10 text-center text-sm text-muted">No activity logged yet.</td></tr>
                  : logs.map((l) => (
                    <tr key={l.id} className="hover:bg-paper/50">
                      <td className="px-5 py-3">{l.description}</td>
                      <td className="px-5 py-3 text-muted">{l.causer ?? '—'}</td>
                      <td className="px-5 py-3 text-muted font-mono text-xs">{new Date(l.created_at).toLocaleString()}</td>
                    </tr>
                  ))
              }
            </tbody>
          </table>
        </div>
      </div>
    </>
  )
}
