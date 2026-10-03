'use client'
import Link from 'next/link'
import { useOrders } from '@/lib/hooks'
import type { Order } from '@/lib/types'
import { StatusBadge } from './_shared'

// ── CSV export ────────────────────────────────────────────────────────────────
function ordersToCSV(orders: Order[]): string {
  const headers = [
    'Order ID', 'Date', 'Status',
    'Sell Asset', 'Sell Amount',
    'Buy Asset', 'Buy Amount',
    'Fee', 'Rate',
    'Deposit TxID', 'Settlement TxID',
  ]
  const rows = orders.map(o => [
    o.order_id,
    new Date(o.created_at).toISOString(),
    o.status,
    o.sell_asset,
    o.sell_amount,
    o.buy_asset,
    o.buy_amount,
    o.fee_amount,
    o.rate,
    o.deposit_txid ?? '',
    o.settlement_txid ?? '',
  ])
  return [headers, ...rows]
    .map(row => row.map(v => `"${String(v ?? '').replace(/"/g, '""')}"`).join(','))
    .join('\n')
}

function downloadCSV(orders: Order[]) {
  const csv = ordersToCSV(orders)
  const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = `agio-orders-${new Date().toISOString().slice(0, 10)}.csv`
  a.click()
  URL.revokeObjectURL(url)
}

// ── Page ──────────────────────────────────────────────────────────────────────
export default function OrdersPage() {
  const { data: orders, isLoading } = useOrders()
  const hasOrders = !isLoading && Array.isArray(orders) && (orders as Order[]).length > 0

  return (
    <div className="max-w-2xl mx-auto px-4 py-6 space-y-6">
      <div className="flex items-center justify-between gap-3 flex-wrap">
        <div>
          <h1 className="text-xl font-semibold text-ink">My Orders</h1>
          <p className="text-sm text-muted mt-0.5">Quote-based exchange orders</p>
        </div>
        <div className="flex items-center gap-2">
          {hasOrders && (
            <button
              onClick={() => downloadCSV(orders as Order[])}
              className="flex items-center gap-1.5 px-3 py-2 border border-paper2 rounded-xl text-sm text-muted hover:text-ink hover:border-ink/30 transition-colors"
              title="Export order history as CSV"
            >
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                <path d="M12 16V4M12 16l-4-4M12 16l4-4"/><path d="M4 20h16"/>
              </svg>
              Export CSV
            </button>
          )}
          <Link href="/exchange" className="px-4 py-2 bg-gold text-ink text-sm font-semibold rounded-xl hover:opacity-90 transition-opacity">
            + New Exchange
          </Link>
        </div>
      </div>

      {isLoading ? (
        <div className="space-y-3">{[1,2,3].map(i => <div key={i} className="bg-paper2 rounded-2xl h-24 animate-pulse" />)}</div>
      ) : !hasOrders ? (
        <div className="text-center py-20 space-y-3">
          <div className="w-16 h-16 rounded-full bg-paper2 flex items-center justify-center mx-auto">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" className="text-muted">
              <path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2"/>
              <rect x="9" y="3" width="6" height="4" rx="1"/>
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
                  <div className="flex items-center gap-2 flex-wrap">
                    <span className="font-mono font-bold text-ink">{o.sell_amount} {o.sell_asset}</span>
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="text-muted">
                      <path d="M5 12h14M13 6l6 6-6 6"/>
                    </svg>
                    <span className="font-mono font-bold text-emerald-700">{o.buy_amount} {o.buy_asset}</span>
                  </div>
                  <div className="flex items-center gap-2 flex-wrap">
                    <StatusBadge status={o.status} />
                    {(o.sell_network || o.buy_network) && (
                      <span className="text-xs text-muted">{o.sell_network} → {o.buy_network}</span>
                    )}
                  </div>
                  <p className="text-xs text-muted font-mono">
                    {o.order_id.slice(0, 8)}… · {new Date(o.created_at).toLocaleDateString()}
                  </p>
                </div>
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="text-muted shrink-0 mt-1">
                  <path d="M9 18l6-6-6-6"/>
                </svg>
              </div>

              {o.status === 'awaiting_deposit' && o.deposit_instructions && (
                <div className="mt-3 flex items-center gap-2 bg-yellow-50 rounded-lg px-3 py-2 text-xs text-yellow-700 border border-yellow-100">
                  <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                    <circle cx="12" cy="12" r="10"/><path d="M12 8v4l3 3"/>
                  </svg>
                  Send {o.deposit_instructions.amount} {o.deposit_instructions.asset} · Tap to view instructions
                </div>
              )}

              {o.status === 'completed' && o.settlement_txid && (
                <p className="mt-2 text-xs text-emerald-700 font-mono">
                  ✓ Completed · {o.settlement_txid.slice(0, 14)}…
                </p>
              )}
            </Link>
          ))}
        </div>
      )}
    </div>
  )
}
