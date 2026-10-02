'use client'
import { useState, useEffect } from 'react'
import Link from 'next/link'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { QuoteApi } from '@/lib/api'
import type { Quote } from '@/lib/types'

const STATUS_CLS = {
  pending:   'bg-yellow-50 text-yellow-700 border-yellow-200',
  accepted:  'bg-emerald-50 text-emerald-700 border-emerald-200',
  expired:   'bg-gray-50 text-gray-500 border-gray-200',
  cancelled: 'bg-red-50 text-red-500 border-red-200',
}

// ── Live countdown for a single pending quote ─────────────────────────────────
function ExpiryCountdown({ expiresAt, secondsUntil }: { expiresAt: string; secondsUntil: number }) {
  const [remaining, setRemaining] = useState(() => {
    // Prefer server-supplied seconds; fall back to computing from timestamp
    if (secondsUntil > 0) return secondsUntil
    return Math.max(0, Math.floor((new Date(expiresAt).getTime() - Date.now()) / 1000))
  })

  useEffect(() => {
    if (remaining <= 0) return
    const t = setInterval(() => setRemaining(r => Math.max(0, r - 1)), 1000)
    return () => clearInterval(t)
  }, [remaining])

  if (remaining <= 0) {
    return <span className="font-mono text-xs text-red-500 font-semibold">Expired</span>
  }

  const mins = Math.floor(remaining / 60)
  const secs = remaining % 60
  const label = mins > 0 ? `${mins}m ${secs.toString().padStart(2, '0')}s` : `${secs}s`
  const pct   = Math.min(100, (remaining / Math.max(secondsUntil, 30)) * 100)

  return (
    <div className="flex items-center gap-2">
      <div className="w-16 h-1.5 bg-gray-100 rounded-full overflow-hidden">
        <div
          className={`h-full rounded-full transition-all ${remaining > 15 ? 'bg-emerald-500' : remaining > 5 ? 'bg-yellow-500' : 'bg-red-500'}`}
          style={{ width: `${pct}%` }}
        />
      </div>
      <span className={`font-mono text-xs font-semibold ${remaining <= 5 ? 'text-red-500' : remaining <= 15 ? 'text-yellow-600' : 'text-muted'}`}>
        {label}
      </span>
    </div>
  )
}

// ── Quote card ────────────────────────────────────────────────────────────────
function QuoteCard({ q, onRefresh }: { q: Quote; onRefresh: () => void }) {
  const qc = useQueryClient()
  const isClientExpired = q.status === 'pending' && new Date(q.expires_at) < new Date()
  const effectiveStatus = (isClientExpired && q.status === 'pending') ? 'expired' : q.status
  const cls = STATUS_CLS[effectiveStatus as keyof typeof STATUS_CLS] ?? STATUS_CLS.expired

  // Re-open exchange wizard with same pair
  const wizardHref = `/exchange?sell=${encodeURIComponent(q.sell_asset)}${q.sell_network ? `-${q.sell_network}` : ''}&buy=${encodeURIComponent(q.buy_asset)}${q.buy_network ? `-${q.buy_network}` : ''}`

  return (
    <div className="bg-white border border-paper2 rounded-2xl p-4 space-y-3">
      {/* Pair + status */}
      <div className="flex items-start justify-between gap-3">
        <div className="space-y-1">
          <div className="flex items-center gap-2 flex-wrap">
            <span className="font-mono font-bold text-ink">{q.sell_amount} {q.sell_asset}</span>
            {q.sell_network && <span className="text-xs text-muted">({q.sell_network})</span>}
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="text-muted">
              <path d="M5 12h14M13 6l6 6-6 6"/>
            </svg>
            <span className="font-mono font-bold text-emerald-700">{q.receive_amount} {q.buy_asset}</span>
            {q.buy_network && <span className="text-xs text-muted">({q.buy_network})</span>}
          </div>
          <div className="flex items-center gap-3 text-xs text-muted">
            <span>Rate: <span className="font-mono text-ink">{parseFloat(q.rate).toFixed(6)}</span></span>
            <span>Fee: <span className="font-mono">{q.fee}</span></span>
            {q.selected_provider_identifier && (
              <span className="capitalize text-muted/70">via {q.selected_provider_identifier}</span>
            )}
          </div>
        </div>
        <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full border text-xs font-medium shrink-0 ${cls}`}>
          {effectiveStatus}
        </span>
      </div>

      {/* Footer row */}
      <div className="flex items-center justify-between text-xs text-muted border-t border-paper2 pt-2 gap-3 flex-wrap">
        <span className="font-mono">{q.quote_id.slice(0, 8)}…</span>

        <div className="flex items-center gap-3 flex-wrap">
          {/* Live countdown for active pending quotes */}
          {q.status === 'pending' && !isClientExpired && (
            <ExpiryCountdown expiresAt={q.expires_at} secondsUntil={q.seconds_until_expiry} />
          )}

          {/* CTA links */}
          {q.status === 'accepted' && (
            <Link href="/orders" className="text-gold font-medium hover:underline">View Order →</Link>
          )}
          {q.status === 'pending' && !isClientExpired && (
            <Link href="/exchange" className="text-gold font-medium hover:underline">Continue →</Link>
          )}
          {(effectiveStatus === 'expired' || effectiveStatus === 'cancelled') && (
            <Link href={wizardHref} className="inline-flex items-center gap-1 text-emerald-600 font-medium hover:underline">
              <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5">
                <path d="M1 4v6h6"/><path d="M23 20v-6h-6"/>
                <path d="M20.49 9A9 9 0 005.64 5.64L1 10m22 4l-4.64 4.36A9 9 0 013.51 15"/>
              </svg>
              Get new quote →
            </Link>
          )}
        </div>
      </div>
    </div>
  )
}

// ── Page ──────────────────────────────────────────────────────────────────────
export default function QuotesPage() {
  const qc = useQueryClient()
  const { data: quotes, isLoading } = useQuery<Quote[]>({
    queryKey: ['quotes'],
    queryFn: () => QuoteApi.list().then(r => {
      const d = r.data.data ?? r.data
      return Array.isArray(d) ? d : []
    }),
    refetchInterval: 30_000,
  })

  const refresh = () => qc.invalidateQueries({ queryKey: ['quotes'] })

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
        <div className="space-y-3">
          {[1,2,3].map(i => <div key={i} className="bg-paper2 rounded-2xl h-20 animate-pulse" />)}
        </div>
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
          {quotes.map(q => <QuoteCard key={q.quote_id} q={q} onRefresh={refresh} />)}
        </div>
      )}
    </div>
  )
}
