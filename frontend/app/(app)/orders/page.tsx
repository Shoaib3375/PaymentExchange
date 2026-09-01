'use client'
import { useState } from 'react'
import Link from 'next/link'
import { useOrders, useOrder, useCancelOrder } from '@/lib/hooks'
import type { Order } from '@/lib/types'

const STATUS_COLORS: Record<string, string> = {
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

function StatusBadge({ status }: { status: Order['status'] }) {
  return (
    <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full border text-xs font-medium ${STATUS_COLORS[status] ?? 'bg-gray-50 text-gray-500 border-gray-200'}`}>
      {status.replace(/_/g, ' ')}
    </span>
  )
}

function CopyButton({ value }: { value: string }) {
  const [copied, setCopied] = useState(false)
  return (
    <button type="button" onClick={async () => { await navigator.clipboard.writeText(value); setCopied(true); setTimeout(() => setCopied(false), 1500) }}
      className="ml-1 text-muted hover:text-ink transition-colors">
      {copied ? '✓' : <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15V5a2 2 0 012-2h10"/></svg>}
    </button>
  )
}

function OrderDetail({ orderId, onBack }: { orderId: string; onBack: () => void }) {
  const { data: order, isLoading } = useOrder(orderId)
  const cancelOrder = useCancelOrder()

  if (isLoading) return <div className="animate-pulse h-64 bg-paper2 rounded-2xl" />
  if (!order) return <p className="text-muted text-sm">Order not found</p>

  const isActive = !['completed','failed','refunded','cancelled'].includes(order.status)

  return (
    <div className="space-y-5">
      <div className="flex items-center gap-3">
        <button onClick={onBack} className="text-muted hover:text-ink transition-colors">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M19 12H5M12 5l-7 7 7 7"/></svg>
        </button>
        <h2 className="text-lg font-semibold text-ink">Order {order.order_id.slice(0,8)}…</h2>
        <StatusBadge status={order.status} />
      </div>

      {/* Amounts */}
      <div className="bg-ink rounded-2xl p-5 flex items-center justify-between">
        <div>
          <p className="text-paper/50 text-xs mb-1">You send</p>
          <p className="text-2xl font-bold font-mono text-paper">{order.sell_amount}</p>
          <p className="text-paper/50 text-sm">{order.sell_asset} {order.sell_network && `(${order.sell_network})`}</p>
        </div>
        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="white" strokeWidth="1.5" className="opacity-30"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
        <div className="text-right">
          <p className="text-paper/50 text-xs mb-1">You receive</p>
          <p className="text-2xl font-bold font-mono text-emerald-400">{order.buy_amount}</p>
          <p className="text-paper/50 text-sm">{order.buy_asset} {order.buy_network && `(${order.buy_network})`}</p>
        </div>
      </div>

      {/* Deposit instructions */}
      {order.status === 'awaiting_deposit' && (
        order.deposit_instructions ? (
        <div className="border border-yellow-200 bg-yellow-50 rounded-xl p-4 space-y-3">
          <div className="flex items-center gap-2 text-yellow-800">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><circle cx="12" cy="12" r="10"/><path d="M12 8v4l3 3"/></svg>
            <span className="text-sm font-semibold">Send exactly {order.deposit_instructions.amount} {order.deposit_instructions.asset} to this address</span>
          </div>
          <div className="bg-white rounded-lg p-3 flex items-center gap-2 border border-yellow-100">
            <code className="font-mono text-sm text-ink break-all flex-1">{order.deposit_instructions.address}</code>
            <CopyButton value={order.deposit_instructions.address} />
          </div>
          {order.deposit_instructions.memo && (
            <div>
              <p className="text-xs text-yellow-700 font-semibold mb-1">Memo / Tag (required)</p>
              <div className="bg-white rounded-lg p-2.5 flex items-center gap-2 border border-yellow-100">
                <code className="font-mono text-sm text-ink flex-1">{order.deposit_instructions.memo}</code>
                <CopyButton value={order.deposit_instructions.memo} />
              </div>
            </div>
          )}
          <div className="flex gap-3 text-xs text-yellow-700">
            <span>Network: <strong>{order.deposit_instructions.network}</strong></span>
          </div>
        </div>
        ) : (
        <div className="border border-paper2 bg-paper rounded-xl p-4 flex items-center gap-3">
          <div className="w-4 h-4 border-2 border-paper2 border-t-gold rounded-full animate-spin shrink-0" />
          <div>
            <p className="text-sm font-medium text-ink">Generating your deposit address…</p>
            <p className="text-xs text-muted mt-0.5">Usually ready in under 10 seconds — this page refreshes automatically</p>
          </div>
        </div>
        )
      )}

      {/* Details grid */}
      <div className="bg-paper border border-paper2 rounded-xl p-4 grid grid-cols-2 gap-x-6 gap-y-2 text-sm">
        {([
          ['Rate', `1 ${order.sell_asset} = ${parseFloat(order.rate).toFixed(6)} ${order.buy_asset}`],
          ['Fee', order.fee_amount],
          ['Deposit confirmations', String(order.deposit_confirmations)],
          ...(order.deposit_txid ? [['Deposit TxID', order.deposit_txid]] : []),
          ...(order.settlement_txid ? [['Settlement TxID', order.settlement_txid]] : []),
          ...(order.completed_at ? [['Completed', new Date(order.completed_at).toLocaleString()]] : []),
          ['Created', new Date(order.created_at).toLocaleString()],
        ] as [string, string][]).map(([k, v]) => (
          <div key={k} className="flex justify-between py-1 border-b border-paper2 last:border-0 col-span-2">
            <span className="text-muted">{k}</span>
            <span className="font-mono text-xs text-ink break-all max-w-[60%] text-right">{v}</span>
          </div>
        ))}
      </div>

      {/* Event history */}
      {order.events?.length > 0 && (
        <div className="space-y-2">
          <p className="text-xs font-semibold text-muted uppercase tracking-wider">History</p>
          <div className="space-y-2">
            {order.events.map((ev: { from_status: string | null; to_status: string; actor_type: string; reason: string | null; occurred_at: string }, i: number) => (
              <div key={i} className="flex items-start gap-3 text-xs bg-paper border border-paper2 rounded-lg p-3">
                <div className="w-2 h-2 rounded-full bg-gold mt-1 shrink-0" />
                <div>
                  <span className="font-semibold text-ink">{ev.from_status ?? 'start'} → {ev.to_status}</span>
                  <span className="text-muted ml-2">via {ev.actor_type}</span>
                  {ev.reason && <p className="text-muted mt-0.5">{ev.reason}</p>}
                  <p className="text-muted/50 mt-0.5">{new Date(ev.occurred_at).toLocaleString()}</p>
                </div>
              </div>
            ))}
          </div>
        </div>
      )}

      {/* Status messages */}
      {order.status === 'completed' && order.settlement_txid && (
        <div className="bg-emerald-50 border border-emerald-200 rounded-xl p-4 text-emerald-800 text-sm">
          ✓ Exchange complete — {order.buy_amount} {order.buy_asset} sent to your wallet.
          <div className="mt-1 flex items-center gap-1 font-mono text-xs">TxID: {order.settlement_txid.slice(0,16)}… <CopyButton value={order.settlement_txid} /></div>
        </div>
      )}

      {order.status === 'risk_review' && (
        <div className="bg-orange-50 border border-orange-200 rounded-xl p-4 text-orange-800 text-sm">
          Your order is under compliance review. This is typically completed within 24 hours.
        </div>
      )}

      {/* Cancel */}
      {order.status === 'awaiting_deposit' && (
        <button onClick={() => cancelOrder.mutate({ orderId: order.order_id, reason: 'Cancelled by customer' })} disabled={cancelOrder.isPending}
          className="w-full py-2.5 rounded-xl border border-red-200 text-red-600 text-sm font-medium hover:bg-red-50 transition-colors">
          {cancelOrder.isPending ? 'Cancelling…' : 'Cancel this order'}
        </button>
      )}

      {isActive && (
        <p className="text-xs text-muted text-center">This page auto-refreshes every 10 seconds while your order is active.</p>
      )}
    </div>
  )
}

export default function OrdersPage() {
  const [selectedId, setSelectedId] = useState<string | null>(null)
  const { data: orders, isLoading } = useOrders()

  if (selectedId) {
    return (
      <div className="max-w-xl mx-auto px-4 py-6">
        <OrderDetail orderId={selectedId} onBack={() => setSelectedId(null)} />
      </div>
    )
  }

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
            <button key={o.order_id} onClick={() => setSelectedId(o.order_id)} className="w-full text-left bg-white border border-paper2 rounded-2xl p-4 hover:border-gold/40 hover:shadow-sm transition-all">
              <div className="flex items-start justify-between gap-3">
                <div className="space-y-1.5">
                  <div className="flex items-center gap-2 flex-wrap">
                    <span className="font-mono font-bold text-ink">{o.sell_amount} {o.sell_asset}</span>
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="text-muted"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                    <span className="font-mono font-bold text-emerald-700">{o.buy_amount} {o.buy_asset}</span>
                  </div>
                  <div className="flex items-center gap-2 flex-wrap">
                    <StatusBadge status={o.status} />
                    {(o.sell_network || o.buy_network) && (
                      <span className="text-xs text-muted">{o.sell_network} → {o.buy_network}</span>
                    )}
                  </div>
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
                <p className="mt-2 text-xs text-emerald-700">✓ Completed · {o.settlement_txid.slice(0,12)}…</p>
              )}
            </button>
          ))}
        </div>
      )}
    </div>
  )
}
