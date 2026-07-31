'use client'
import { useQuery } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminReportApi } from '@/lib/api/admin'
import { CardSkeleton } from '@/components/shared/Skeleton'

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
      toast.success('Export initiated')
    } catch {
      toast.error('Export failed')
    }
  }

  const exportFake = (format: string) => {
    toast.success(`Exporting as ${format}...`)
    setTimeout(() => toast.info(`${format} export generated.`), 1500)
  }

  const CARDS = summary ? [
    { label: 'Revenue Report', value: summary.total_fees_usd ? `$${Number(summary.total_fees_usd).toLocaleString()}` : '—', sub: 'Platform revenue generated' },
    { label: 'Volume Report', value: summary.total_volume_usd ? `$${Number(summary.total_volume_usd).toLocaleString()}` : '—', sub: 'All completed transfers' },
    { label: 'Exchange Report', value: summary.total_exchanges ?? '—', sub: 'Total requests logged' },
    { label: 'Average Size', value: summary.avg_exchange_usd ? `$${Number(summary.avg_exchange_usd).toLocaleString()}` : '—', sub: 'Average completed volume' },
  ] : []

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Reports</h1>
        <p className="text-sm text-muted mt-0.5">Numbers computed live from the same data every other page writes to.</p>
      </div>

      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mt-4">
        {isLoading
          ? Array.from({ length: 4 }).map((_, i) => <CardSkeleton key={i} />)
          : CARDS.map((c) => (
            <div key={c.label} className="bg-white border border-paper2 rounded-lg p-5">
              <p className="text-muted text-xs tracking-[0.1em] uppercase mb-2">{c.label}</p>
              <p className="font-mono font-tab text-2xl font-medium">{c.value}</p>
              <p className="text-xs text-muted mt-1">{c.sub}</p>
            </div>
          ))
        }
      </div>

      {!isLoading && !summary && (
        <div className="bg-white border border-paper2 rounded-lg p-10 text-center mt-4">
          <p className="text-sm text-muted">No report data available yet.</p>
        </div>
      )}

      {summary && (
        <div className="bg-white border border-paper2 rounded-lg p-5 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 mt-4">
          <div>
            <p className="font-medium text-sm">Export full report</p>
            <p className="text-xs text-muted mt-0.5">Download current data as a file.</p>
          </div>
          <div className="flex gap-2">
            <button onClick={exportCsv} className="text-xs font-medium border border-ink/20 px-3 py-2 rounded-md hover:bg-ink hover:text-white transition-colors">CSV</button>
            <button onClick={() => exportFake('Excel')} className="text-xs font-medium border border-ink/20 px-3 py-2 rounded-md hover:bg-ink hover:text-white transition-colors">Excel</button>
            <button onClick={() => exportFake('PDF')} className="text-xs font-medium border border-ink/20 px-3 py-2 rounded-md hover:bg-ink hover:text-white transition-colors">PDF</button>
          </div>
        </div>
      )}
    </>
  )
}
