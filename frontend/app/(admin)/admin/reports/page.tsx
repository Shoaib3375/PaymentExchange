'use client'
import { useQuery } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminReportApi } from '@/lib/api/admin'

export default function AdminReportsPage() {
  const { data: summary, isLoading } = useQuery({
    queryKey: ['admin-reports-summary'],
    queryFn: () => AdminReportApi.summary().then((r) => r.data.data ?? r.data),
  })

  const exportCsv = async () => {
    try {
      const res = await AdminReportApi.exportExchanges()
      const url = URL.createObjectURL(new Blob([res.data]))
      const a = document.createElement('a')
      a.href = url
      a.download = `agio-exchanges-${new Date().toISOString().slice(0, 10)}.csv`
      a.click()
      URL.revokeObjectURL(url)
    } catch {
      toast.error('Export failed')
    }
  }

  const CARDS = summary ? [
    { label: 'Total exchanges', value: summary.total_exchanges ?? '—' },
    { label: 'Total volume (USD)', value: summary.total_volume_usd ? `$${Number(summary.total_volume_usd).toLocaleString()}` : '—' },
    { label: 'Total fees collected', value: summary.total_fees_usd ? `$${Number(summary.total_fees_usd).toLocaleString()}` : '—' },
    { label: 'Avg exchange size', value: summary.avg_exchange_usd ? `$${Number(summary.avg_exchange_usd).toLocaleString()}` : '—' },
  ] : []

  return (
    <>
      <div className="flex items-center justify-between">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Reports</h1>
          <p className="text-sm text-muted mt-0.5">Platform financial summary</p>
        </div>
        <button onClick={exportCsv}
          className="flex items-center gap-2 border border-ink/20 text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink hover:text-white transition-colors">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M12 16V4M12 16l-4-4M12 16l4-4"/><path d="M4 20h16"/></svg>
          Export CSV
        </button>
      </div>

      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        {isLoading
          ? Array.from({ length: 4 }).map((_, i) => (
            <div key={i} className="bg-white border border-paper2 rounded-lg p-5 space-y-3">
              <div className="skeleton h-3 w-24" /><div className="skeleton h-8 w-20" />
            </div>
          ))
          : CARDS.map((c) => (
            <div key={c.label} className="bg-white border border-paper2 rounded-lg p-5">
              <p className="text-muted text-xs tracking-[0.1em] uppercase mb-3">{c.label}</p>
              <p className="font-mono font-tab text-2xl font-medium">{c.value}</p>
            </div>
          ))
        }
      </div>

      {!isLoading && !summary && (
        <div className="bg-white border border-paper2 rounded-lg p-10 text-center">
          <p className="text-sm text-muted">No report data available yet.</p>
        </div>
      )}
    </>
  )
}
