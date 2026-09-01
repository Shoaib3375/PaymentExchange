'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminWebhookApi } from '@/lib/api/admin'

type WebhookEvent = {
  id: number; uuid: string; provider: string | null; provider_event_id: string
  event_type: string; order_id: number | null; status: string
  attempt_count: number; last_error: string | null
  processed_at: string | null; created_at: string
  payload?: Record<string, unknown>; raw_body?: string; signature?: string
}

const STATUS_COLOR: Record<string, string> = {
  received: 'bg-blue-50 text-blue-700', processing: 'bg-yellow-50 text-yellow-700',
  processed: 'bg-emerald-100 text-emerald-700', ignored: 'bg-gray-100 text-gray-500',
  failed: 'bg-red-100 text-red-700',
}

export default function AdminWebhooksPage() {
  const qc = useQueryClient()
  const [selected, setSelected] = useState<WebhookEvent | null>(null)
  const [filters, setFilters] = useState({ status: '', event_type: '', provider_id: '' })

  const { data, isLoading } = useQuery({
    queryKey: ['admin-webhooks', filters],
    queryFn: () => AdminWebhookApi.list(filters).then(r => r.data),
    refetchInterval: 15_000,
  })
  const events: WebhookEvent[] = data?.data ?? data ?? []

  const retry = useMutation({
    mutationFn: (id: number) => AdminWebhookApi.retry(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-webhooks'] }); toast.success('Queued for re-processing') },
    onError: () => toast.error('Failed'),
  })

  const { data: detail } = useQuery({
    queryKey: ['admin-webhook-detail', selected?.id],
    queryFn: () => AdminWebhookApi.show(selected!.id).then(r => r.data),
    enabled: !!selected,
  })

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold text-ink">Webhook Events</h1>
        <p className="text-sm text-muted mt-0.5">Provider webhook delivery log — inspect, retry failed events</p>
      </div>

      <div className="flex flex-wrap gap-2">
        <select value={filters.status} onChange={e => setFilters(f => ({ ...f, status: e.target.value }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm">
          <option value="">All statuses</option>
          {['received','processing','processed','ignored','failed'].map(s => <option key={s} value={s}>{s}</option>)}
        </select>
        <input placeholder="Event type" value={filters.event_type} onChange={e => setFilters(f => ({ ...f, event_type: e.target.value }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm w-48" />
        <input placeholder="Provider ID" value={filters.provider_id} onChange={e => setFilters(f => ({ ...f, provider_id: e.target.value }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm w-32" />
      </div>

      {isLoading ? <div className="animate-pulse h-64 bg-paper2 rounded-xl" /> : (
        <div className="bg-white rounded-xl border border-paper2 overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="bg-paper border-b border-paper2">
              <tr>{['Provider','Event Type','Event ID','Order ID','Status','Attempts','Last Error','Received','Actions'].map(h => (
                <th key={h} className="px-4 py-3 text-left text-xs font-medium text-muted uppercase whitespace-nowrap">{h}</th>
              ))}</tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {events.map(ev => (
                <tr key={ev.id} className="hover:bg-paper/50">
                  <td className="px-4 py-3 font-mono text-xs font-semibold">{ev.provider ?? '—'}</td>
                  <td className="px-4 py-3 font-mono text-xs">{ev.event_type}</td>
                  <td className="px-4 py-3 font-mono text-xs text-muted">{ev.provider_event_id.slice(0, 12)}…</td>
                  <td className="px-4 py-3 text-xs text-muted">{ev.order_id ?? '—'}</td>
                  <td className="px-4 py-3">
                    <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${STATUS_COLOR[ev.status] ?? 'bg-gray-100 text-gray-500'}`}>{ev.status}</span>
                  </td>
                  <td className="px-4 py-3 text-center text-xs">{ev.attempt_count}</td>
                  <td className="px-4 py-3 text-xs text-red-600 max-w-[160px] truncate">{ev.last_error ?? '—'}</td>
                  <td className="px-4 py-3 text-xs text-muted whitespace-nowrap">{new Date(ev.created_at).toLocaleString()}</td>
                  <td className="px-4 py-3">
                    <div className="flex gap-1">
                      <button onClick={() => setSelected(ev)} className="text-xs px-2 py-1 border border-paper2 rounded hover:bg-paper">View</button>
                      {!['processed','ignored'].includes(ev.status) && (
                        <button onClick={() => retry.mutate(ev.id)} disabled={retry.isPending} className="text-xs px-2 py-1 bg-yellow-50 border border-yellow-200 text-yellow-700 rounded hover:bg-yellow-100">Retry</button>
                      )}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          {events.length === 0 && <p className="text-center text-muted py-10 text-sm">No webhook events found</p>}
        </div>
      )}

      {selected && (
        <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4" onClick={() => setSelected(null)}>
          <div className="bg-white rounded-xl shadow-2xl p-6 max-w-2xl w-full space-y-4 max-h-[90vh] overflow-y-auto" onClick={e => e.stopPropagation()}>
            <div className="flex items-center justify-between">
              <h2 className="font-bold text-ink">Webhook Event #{selected.id}</h2>
              <button onClick={() => setSelected(null)} className="text-muted hover:text-ink text-xl">✕</button>
            </div>
            <div className="grid grid-cols-2 gap-2 text-xs font-mono bg-paper rounded-lg p-4">
              {([['UUID', selected.uuid],['Provider', selected.provider ?? '—'],['Event Type', selected.event_type],['Status', selected.status],['Attempts', String(selected.attempt_count)],['Last Error', selected.last_error ?? '—'],['Order ID', String(selected.order_id ?? '—')],['Processed At', selected.processed_at ?? '—'],['Received', selected.created_at]] as [string,string][]).map(([k,v]) => (
                <div key={k}><span className="text-muted">{k}: </span><span className="font-semibold text-ink break-all">{v}</span></div>
              ))}
            </div>
            {detail?.payload && (
              <div>
                <p className="text-xs font-semibold text-muted uppercase tracking-wider mb-1">Payload</p>
                <pre className="bg-ink text-paper text-xs rounded-lg p-3 overflow-x-auto">{JSON.stringify(detail.payload, null, 2)}</pre>
              </div>
            )}
            {!['processed','ignored'].includes(selected.status) && (
              <button onClick={() => { retry.mutate(selected.id); setSelected(null) }} disabled={retry.isPending} className="w-full py-2 bg-yellow-500 text-white rounded-lg text-sm font-medium hover:bg-yellow-600">
                {retry.isPending ? 'Retrying…' : 'Retry Event'}
              </button>
            )}
          </div>
        </div>
      )}
    </div>
  )
}
