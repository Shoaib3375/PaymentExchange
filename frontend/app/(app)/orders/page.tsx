'use client'
import Link from 'next/link'
import { useOrders } from '@/lib/hooks'
import type { Order } from '@/lib/types'

export const STATUS_COLORS: Record<string, string> = {
  awaiting_deposit:           'bg-yellow-50 text-yellow-700 border-yellow-200',
  deposit_detected:           'bg-blue-50 text-blue-700 border-blue-200',
  deposit_confirmed:          'bg-blue-100 text-blue-800 border-blue-300',
  risk_review:                'bg-orange-50 text-orange-700 border-orange-200',
  provider_execution_pending: 'bg-blue-50 text-blue-700 border-blue-200',
  provider_executed:          'bg-blue-100 text-blue-800 border-blue-300',
  settlement_pending:         'bg-blue-50 text-blue-700 border-blue-200',
  completed:                  'bg-emerald-50 text-emerald-700 border-emerald-200',
  failed:                     'bg-red-50 text-red-700 border-red-200',
  cancelled:                  'bg-gray-50 text-gray-500 border-gray-200',
  refund_pending:             'bg-yellow-50 text-yellow-700 border-yellow-200',
  refunded:                   'bg-emerald-50 text-emerald-700 border-emerald-200',
}

export function StatusBadge({ status }: { status: Order['status'] }) {
  return (
    <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full border text-xs font-medium ${STATUS_COLORS[status] ?? 'bg-gray-50 text-gray-500 border-gray-200'}`}>
      {status.replace(/_/g, ' ')}
    </span>
  )
}

// ── Provider badge (same colours as wizard) ───────────────────────────────────
const PROVIDER_META: Record<string, { label: string; color: string }> = {
  changenow:  { label: 'ChangeNOW',  color: '#3B82F6' },
  changelly:  { label: 'Changelly',  color: '#F59E0B' },
  simpleswap: { label: 'SimpleSwap', color: '#10B981' },
}

export function ProviderBadge({ identifier }: { identifier?: string | null }) {
  if (!identifier) return null
  const meta = PROVIDER_META[identifier] ?? { label: identifier, color: '#6B7280' }
  return (
    <span
      className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-full border text-[10px] font-mono font-semibold"
      style={{ color: meta.color, borderColor: meta.color + '40', background: meta.color + '12' }}
    >
      <span className="w-1 h-1 rounded-full" style={{ background: meta.color }} />
      {meta.label}
    </span>
  )
}

export default function OrdersPage() {
  const { data: orders, isLoading } = useOrders()

  return (
    <div className="max-w-2xl mx-auto px-4 py-6 space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-xl font-semibold text-ink">My Orders</h1>
          <p className="text-sm text-muted mt-0.5">Quote-based exchange orders</p>
        </div>
        <Link href="/exchange" className="px-4 py-2 bg-gold text-ink text-sm font-semibold rounded-xl hover:opacity-90 transition-opacity">
          + New Exchange
        </Link>
      </div>

      {isLoading ? (
        <div className="space-y-3">{[1,2,3].map(i => <div key={i} className="bg-paper2 rounded-2xl h-24 animate-pulse" />)}</div>
      ) : !orders?.length ? (
        <div className="text-center py-20 space-y-3">
          <div className="w-16 h-16 rounded-full bg-paper2 flex items-center justify-center mx-auto">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" className="text-muted">
              <path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/>
            </svg>
          </div>
          <p className="text-muted">No orders yet</p>
          <Link href="/exchange" className="inline-block px-6 py-2.5 bg-gold text-ink text-sm font-semibold rounded-xl hover:opacity-90">
            Start your first exchange
          </Link>
        </div>
      ) : (
        <div className="space-y-3">
          {(orders as Order[]).map(o => (
            <Link
              key={o.order_id}
              href={`/orders/${o.order_id}`}
              className="block w-full text-left bg-white border border-paper2 rounded-2xl p-4 hover:border-gold/40 hover:shadow-sm transition-all"
            >
              <div className="flex items-start justify-between gap-3">
                <div className="space-y-1.5">
                  {/* Amounts */}
                  <div className="flex items-center gap-2 flex-wrap">
                    <span className="font-mono font-bold text-ink">{o.sell_amount} {o.sell_asset}</span>
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="text-muted"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                    <span className="font-mono font-bold text-emerald-700">{o.buy_amount} {o.buy_asset}</span>
                  </div>
                  {/* Status + network + provider */}
                  <div className="flex items-center gap-2 flex-wrap">
                    <StatusBadge status={o.status} />
                    {(o.sell_network || o.buy_network) && (
                      <span className="text-xs text-muted">{o.sell_network} → {o.buy_network}</span>
                    )}
                  </div>
                  {/* ID + date */}
                  <p className="text-xs text-muted font-mono">{o.order_id.slice(0,8)}… · {new Date(o.created_at).toLocaleDateString()}</p>
                </div>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="text-muted shrink-0 mt-1"><path d="M9 18l6-6-6-6"/></svg>
              </div>

              {/* Awaiting deposit hint */}
              {o.status === 'awaiting_deposit' && o.deposit_instructions && (
                <div className="mt-3 flex items-center gap-2 bg-yellow-50 rounded-lg px-3 py-2 text-xs text-yellow-700 border border-yellow-100">
                  <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><circle cx="12" cy="12" r="10"/><path d="M12 8v4l3 3"/></svg>
                  Send {o.deposit_instructions.amount} {o.deposit_instructions.asset} · Tap to view instructions
                </div>
              )}

              {o.status === 'completed' && o.settlement_txid && (
                <p className="mt-2 text-xs text-emerald-700 font-mono">✓ Completed · {o.settlement_txid.slice(0,14)}…</p>
              )}
            </Link>
          ))}
        </div>
      )}
    </div>
  )
}
