'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminQuoteApi } from '@/lib/api/admin'

type Quote = {
  id: number; quote_id: string; sell_asset: string; buy_asset: string
  sell_network: string | null; buy_network: string | null
  sell_amount: string; receive_amount: string; fee: string; fee_percent: string
  rate: string; status: string; expires_at: string; accepted_at: string | null
  pricing_version?: string; created_at?: string
  user?: { id: number; name: string; email: string }
}

const STATUS_COLORS: Record<string, string> = {
  pending: 'bg-gold/10 text-yellow-700',
  accepted: 'bg-emerald-100 text-emerald-700',
  expired: 'bg-gray-100 text-gray-500',
  cancelled: 'bg-red-50 text-red-600',
}

export default function AdminQuotesPage() {
  const qc = useQueryClient()
  const [selected, setSelected] = useState<Quote | null>(null)
  const [filters, setFilters] = useState({ status: '', sell_asset: '', buy_asset: '', user_id: '' })
  const [page] = useState(1)

  const { data, isLoading } = useQuery({
    queryKey: ['admin-quotes', filters, page],
    queryFn: () => AdminQuoteApi.list({ ...filters, page }).then(r => r.data),
  })
  const quotes: Quote[] = data?.data ?? data ?? []

  const cancelMutation = useMutation({
    mutationFn: (quoteId: string) => AdminQuoteApi.cancel(quoteId),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-quotes'] }); setSelected(null); toast.success('Quote cancelled') },
    onError: () => toast.error('Failed to cancel'),
  })

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold text-ink">Quotes</h1>
        <p className="text-sm text-muted mt-0.5">All provider-backed price quotes issued to customers</p>
      </div>

      {/* Filters */}
      <div className="flex flex-wrap gap-2">
        <select value={filters.status} onChange={e => setFilters(f => ({ ...f, status: e.target.value }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm">
          <option value="">All statuses</option>
          {['pending','accepted','expired','cancelled'].map(s => <option key={s} value={s}>{s}</option>)}
        </select>
        <input placeholder="Sell asset" value={filters.sell_asset} onChange={e => setFilters(f => ({ ...f, sell_asset: e.target.value.toUpperCase() }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm w-28" />
        <input placeholder="Buy asset" value={filters.buy_asset} onChange={e => setFilters(f => ({ ...f, buy_asset: e.target.value.toUpperCase() }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm w-28" />
        <input placeholder="User ID" value={filters.user_id} onChange={e => setFilters(f => ({ ...f, user_id: e.target.value }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm w-28" />
      </div>

      {isLoading ? <div className="animate-pulse h-64 bg-paper2 rounded-xl" /> : (
        <div className="bg-white rounded-xl border border-paper2 overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="bg-paper border-b border-paper2">
              <tr>{['Quote ID','User','Pair','Sell Amt','Receive Amt','Rate','Fee','Status','Expires','Actions'].map(h => (
                <th key={h} className="px-4 py-3 text-left text-xs font-medium text-muted uppercase whitespace-nowrap">{h}</th>
              ))}</tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {quotes.map(q => (
                <tr key={q.quote_id} className="hover:bg-paper/50">
                  <td className="px-4 py-3 font-mono text-xs text-muted">{q.quote_id.slice(0, 8)}…</td>
                  <td className="px-4 py-3 text-xs">{q.user?.email ?? '—'}</td>
                  <td className="px-4 py-3">
                    <span className="font-mono font-semibold text-ink">{q.sell_asset}</span>
                    <span className="text-muted mx-1">→</span>
                    <span className="font-mono font-semibold text-emerald-700">{q.buy_asset}</span>
                    {(q.sell_network || q.buy_network) && <span className="text-[10px] text-muted ml-1">({q.sell_network}/{q.buy_network})</span>}
                  </td>
                  <td className="px-4 py-3 font-mono">{q.sell_amount}</td>
                  <td className="px-4 py-3 font-mono text-emerald-700">{q.receive_amount}</td>
                  <td className="px-4 py-3 font-mono text-xs">{parseFloat(q.rate).toFixed(6)}</td>
                  <td className="px-4 py-3 font-mono text-xs">{q.fee}</td>
                  <td className="px-4 py-3">
                    <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${STATUS_COLORS[q.status] ?? 'bg-gray-100 text-gray-500'}`}>{q.status}</span>
                  </td>
                  <td className="px-4 py-3 text-xs text-muted whitespace-nowrap">{new Date(q.expires_at).toLocaleString()}</td>
                  <td className="px-4 py-3">
                    <div className="flex gap-1">
                      <button onClick={() => setSelected(q)} className="text-xs px-2 py-1 border border-paper2 rounded hover:bg-paper">View</button>
                      {q.status === 'pending' && (
                        <button onClick={() => cancelMutation.mutate(q.quote_id)} className="text-xs px-2 py-1 bg-red-50 border border-red-200 text-red-600 rounded hover:bg-red-100">Cancel</button>
                      )}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          {quotes.length === 0 && <p className="text-center text-muted py-10 text-sm">No quotes found</p>}
        </div>
      )}

      {/* Detail modal */}
      {selected && (
        <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4" onClick={() => setSelected(null)}>
          <div className="bg-white rounded-xl shadow-2xl p-6 max-w-lg w-full space-y-4" onClick={e => e.stopPropagation()}>
            <div className="flex items-center justify-between">
              <h2 className="font-bold text-ink">Quote Detail</h2>
              <button onClick={() => setSelected(null)} className="text-muted hover:text-ink">✕</button>
            </div>
            <div className="bg-paper rounded-lg p-4 font-mono text-xs space-y-1.5">
              {([['ID', selected.quote_id],['User', selected.user ? `${selected.user.name} <${selected.user.email}>` : '—'],['Status', selected.status],['Sell', `${selected.sell_amount} ${selected.sell_asset}${selected.sell_network ? ` (${selected.sell_network})` : ''}`],['Receive', `${selected.receive_amount} ${selected.buy_asset}${selected.buy_network ? ` (${selected.buy_network})` : ''}`],['Rate', selected.rate],['Fee', `${selected.fee} (${selected.fee_percent}%)`],['Pricing Ver.', selected.pricing_version ?? '—'],['Created', selected.created_at ?? '—'],['Expires', selected.expires_at],['Accepted', selected.accepted_at ?? '—']] as [string,string][]).map(([k,v]) => (
                <div key={k} className="flex justify-between"><span className="text-muted">{k}</span><span className="text-ink font-semibold">{v}</span></div>
              ))}
            </div>
            {selected.status === 'pending' && (
              <button onClick={() => cancelMutation.mutate(selected.quote_id)} disabled={cancelMutation.isPending} className="w-full py-2 bg-red-600 text-white rounded-lg text-sm font-medium hover:bg-red-700">
                {cancelMutation.isPending ? 'Cancelling…' : 'Cancel Quote'}
              </button>
            )}
          </div>
        </div>
      )}
    </div>
  )
}
