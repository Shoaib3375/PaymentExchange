'use client'
import Link from 'next/link'
import { useQuery } from '@tanstack/react-query'
import { QuoteApi } from '@/lib/api'
import type { Quote } from '@/lib/types'

const STATUS = {
  pending:   'bg-yellow-50 text-yellow-700 border-yellow-200',
  accepted:  'bg-emerald-50 text-emerald-700 border-emerald-200',
  expired:   'bg-gray-50 text-gray-500 border-gray-200',
  cancelled: 'bg-red-50 text-red-500 border-red-200',
}

export default function QuotesPage() {
  const { data: quotes, isLoading } = useQuery<Quote[]>({
    queryKey: ['quotes'],
    queryFn: () => QuoteApi.list().then(r => {
      const d = r.data.data ?? r.data
      return Array.isArray(d) ? d : []
    }),
    refetchInterval: 30_000,
  })

  return (
    <div className="max-w-2xl mx-auto px-4 py-6 space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-xl font-semibold text-ink">Quote History</h1>
          <p className="text-sm text-muted mt-0.5">Recent price quotes requested</p>
        </div>
        <Link href="/exchange" className="px-4 py-2 bg-gold text-ink text-sm font-semibold rounded-xl hover:opacity-90">
          + Get Quote
        </Link>
      </div>

      {isLoading ? (
        <div className="space-y-3">{[1,2,3].map(i => <div key={i} className="bg-paper2 rounded-2xl h-20 animate-pulse" />)}</div>
      ) : !quotes?.length ? (
        <div className="text-center py-20 space-y-3">
          <div className="w-16 h-16 rounded-full bg-paper2 flex items-center justify-center mx-auto">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" className="text-muted">
              <path d="M13 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V9z"/><path d="M13 2v7h7"/>
            </svg>
          </div>
          <p className="text-muted">No quotes yet</p>
          <Link href="/exchange" className="inline-block px-6 py-2.5 bg-gold text-ink text-sm font-semibold rounded-xl hover:opacity-90">
            Request your first quote
          </Link>
        </div>
      ) : (
        <div className="space-y-3">
          {quotes.map(q => {
            const expired = q.status === 'expired' || (q.status === 'pending' && new Date(q.expires_at) < new Date())
            const effectiveStatus = expired && q.status === 'pending' ? 'expired' : q.status
            const cls = STATUS[effectiveStatus as keyof typeof STATUS] ?? STATUS.expired

            return (
              <div key={q.quote_id} className="bg-white border border-paper2 rounded-2xl p-4 space-y-3">
                <div className="flex items-start justify-between gap-3">
                  <div className="space-y-1">
                    <div className="flex items-center gap-2 flex-wrap">
                      <span className="font-mono font-bold text-ink">{q.sell_amount} {q.sell_asset}</span>
                      {q.sell_network && <span className="text-xs text-muted">({q.sell_network})</span>}
                      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="text-muted"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                      <span className="font-mono font-bold text-emerald-700">{q.receive_amount} {q.buy_asset}</span>
                      {q.buy_network && <span className="text-xs text-muted">({q.buy_network})</span>}
                    </div>
                    <div className="flex items-center gap-3 text-xs text-muted">
                      <span>Rate: <span className="font-mono text-ink">{parseFloat(q.rate).toFixed(6)}</span></span>
                      <span>Fee: <span className="font-mono">{q.fee}</span></span>
                    </div>
                  </div>
                  <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full border text-xs font-medium shrink-0 ${cls}`}>
                    {effectiveStatus}
                  </span>
                </div>

                <div className="flex items-center justify-between text-xs text-muted border-t border-paper2 pt-2">
                  <span className="font-mono">{q.quote_id.slice(0,8)}…</span>
                  <div className="flex items-center gap-3">
                    <span>
                      {q.status === 'pending' && !expired
                        ? `Expires ${new Date(q.expires_at).toLocaleTimeString()}`
                        : q.accepted_at
                          ? `Accepted ${new Date(q.accepted_at).toLocaleString()}`
                          : `Expired ${new Date(q.expires_at).toLocaleString()}`
                      }
                    </span>
                    {q.status === 'accepted' && (
                      <Link href="/orders" className="text-gold font-medium hover:underline">View Order →</Link>
                    )}
                    {q.status === 'pending' && !expired && (
                      <Link href="/exchange" className="text-gold font-medium hover:underline">Continue →</Link>
                    )}
                  </div>
                </div>
              </div>
            )
          })}
        </div>
      )}
    </div>
  )
}
