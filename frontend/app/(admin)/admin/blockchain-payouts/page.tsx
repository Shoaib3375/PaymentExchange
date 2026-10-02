'use client'
import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { AdminOrderApi } from '@/lib/api/admin'

type BlockchainPayout = {
  tx_hash: string | null
  network: string
  currency: string
  payout_address: string
  received_amount: string | null
  expected_amount: string
  confirmations: number
  required: number
  status: 'pending' | 'detected' | 'confirming' | 'verified' | 'mismatch' | 'amount_low' | 'failed'
  address_verified: boolean
  amount_verified: boolean
  verified_at: string | null
}

type OrderRow = {
  order_id: string
  sell_asset: string
  buy_asset: string
  status: string
  settlement_txid: string | null
  created_at: string
  user?: { email: string }
}

const PAYOUT_STATUS_COLORS: Record<string, string> = {
  pending:    'bg-gray-100 text-gray-500',
  detected:   'bg-blue-50 text-blue-700',
  confirming: 'bg-yellow-50 text-yellow-700',
  verified:   'bg-emerald-100 text-emerald-700',
  mismatch:   'bg-red-100 text-red-700',
  amount_low: 'bg-orange-100 text-orange-700',
  failed:     'bg-red-100 text-red-700',
}

function CheckIcon({ ok }: { ok: boolean }) {
  return ok
    ? <span className="text-emerald-600 font-bold text-xs">✓</span>
    : <span className="text-red-500 font-bold text-xs">✗</span>
}

function OrderPayoutRow({ order }: { order: OrderRow }) {
  const [expanded, setExpanded] = useState(false)

  const { data: timeline, isLoading } = useQuery({
    queryKey: ['swap-timeline', order.order_id],
    queryFn: () => AdminOrderApi.swapTimeline(order.order_id).then(r => r.data),
    enabled: expanded,
  })

  const payouts: BlockchainPayout[] = timeline?.blockchain_payouts ?? []

  const explorerUrl = (txid: string, network: string): string => {
    const n = network.toUpperCase()
    if (n.includes('TRC') || n === 'TRX') return `https://tronscan.org/#/transaction/${txid}`
    if (n.includes('BEP') || n === 'BSC') return `https://bscscan.com/tx/${txid}`
    if (n.includes('SOL'))                return `https://solscan.io/tx/${txid}`
    if (n === 'BTC')                      return `https://mempool.space/tx/${txid}`
    return `https://etherscan.io/tx/${txid}`
  }

  return (
    <>
      <tr className="hover:bg-paper/50">
        <td className="px-4 py-3 font-mono text-xs text-muted">
          <button onClick={() => setExpanded(!expanded)} className="flex items-center gap-1 text-muted hover:text-ink">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className={`transition-transform ${expanded ? 'rotate-90' : ''}`}><path d="M9 18l6-6-6-6"/></svg>
            {order.order_id.slice(0, 8)}…
          </button>
        </td>
        <td className="px-4 py-3 text-xs">{order.user?.email ?? '—'}</td>
        <td className="px-4 py-3 font-mono text-xs">
          <span className="font-semibold">{order.sell_asset}</span>
          <span className="text-muted mx-1">→</span>
          <span className="font-semibold text-emerald-700">{order.buy_asset}</span>
        </td>
        <td className="px-4 py-3">
          <span className={`px-2 py-0.5 rounded-full text-[10px] font-medium ${
            order.status === 'completed' ? 'bg-emerald-100 text-emerald-700' :
            order.status === 'payout_pending' ? 'bg-purple-100 text-purple-700' :
            'bg-paper border border-paper2 text-muted'
          }`}>{order.status}</span>
        </td>
        <td className="px-4 py-3 font-mono text-xs text-muted">
          {order.settlement_txid ? `${order.settlement_txid.slice(0, 14)}…` : '—'}
        </td>
        <td className="px-4 py-3 text-xs text-muted">{new Date(order.created_at).toLocaleDateString()}</td>
      </tr>
      {expanded && (
        <tr>
          <td colSpan={6} className="px-4 pb-3 bg-paper/50">
            {isLoading ? (
              <div className="animate-pulse h-10 bg-paper2 rounded mx-8" />
            ) : payouts.length === 0 ? (
              <p className="text-xs text-muted ml-8 py-2">No payout records for this order yet.</p>
            ) : (
              <div className="ml-8 space-y-2 py-2">
                {payouts.map((p, i) => (
                  <div key={i} className="bg-white border border-paper2 rounded-lg p-4 text-xs space-y-2">
                    {/* Header row */}
                    <div className="flex items-center justify-between">
                      <div className="flex items-center gap-2">
                        <span className={`px-2 py-0.5 rounded-full text-[10px] font-medium ${PAYOUT_STATUS_COLORS[p.status] ?? 'bg-gray-100 text-gray-600'}`}>{p.status}</span>
                        <span className="font-mono font-semibold">{p.received_amount ?? '?'} {p.currency}</span>
                        <span className="text-muted">on {p.network}</span>
                      </div>
                      {p.verified_at && <span className="text-emerald-600 text-[10px]">Verified {new Date(p.verified_at).toLocaleString()}</span>}
                    </div>

                    {/* Verification flags */}
                    <div className="flex gap-4 font-mono text-[11px]">
                      <span><CheckIcon ok={p.address_verified} /> Address</span>
                      <span><CheckIcon ok={p.amount_verified} /> Amount</span>
                      <span><CheckIcon ok={p.confirmations >= p.required} /> Confs ({p.confirmations}/{p.required})</span>
                    </div>

                    {/* Amounts */}
                    <div className="flex gap-6 font-mono text-[11px] text-muted">
                      <span>Expected: <span className="text-ink">{p.expected_amount}</span></span>
                      <span>Received: <span className={p.amount_verified ? 'text-emerald-600' : 'text-red-600'}>{p.received_amount ?? '—'}</span></span>
                      <span>To: <span className="text-ink">{p.payout_address.slice(0, 16)}…</span></span>
                    </div>

                    {/* TX link */}
                    {p.tx_hash && (
                      <div className="flex items-center gap-2 font-mono text-[11px]">
                        <span className="text-muted">TX:</span>
                        <span>{p.tx_hash.slice(0, 24)}…</span>
                        <a href={explorerUrl(p.tx_hash, p.network)} target="_blank" rel="noopener noreferrer"
                          className="text-gold hover:underline flex items-center gap-0.5">
                          View ↗
                        </a>
                      </div>
                    )}
                  </div>
                ))}
              </div>
            )}
          </td>
        </tr>
      )}
    </>
  )
}

export default function BlockchainPayoutsPage() {
  const [statusFilter, setStatusFilter] = useState('settlement_pending')

  const { data, isLoading } = useQuery({
    queryKey: ['blockchain-payouts-orders', statusFilter],
    queryFn: () => AdminOrderApi.list({
      status: statusFilter || undefined,
    }).then(r => r.data),
    refetchInterval: 30_000,
  })
  const orders: OrderRow[] = data?.data ?? data ?? []

  const PAYOUT_ORDER_STATUSES = [
    'settlement_pending', 'payout_pending', 'payout_verified', 'completed',
    'reconciliation_required',
  ]

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold text-ink">Blockchain Payouts</h1>
        <p className="text-sm text-muted mt-0.5">
          Outgoing payout transactions — expand a row to see verification flags and TX details
        </p>
      </div>

      {/* Filters */}
      <div className="flex flex-wrap gap-2 items-center">
        <select value={statusFilter} onChange={e => setStatusFilter(e.target.value)} className="border border-paper2 rounded-lg px-3 py-2 text-sm">
          <option value="">All</option>
          {PAYOUT_ORDER_STATUSES.map(s => <option key={s} value={s}>{s}</option>)}
        </select>
        <span className="text-xs text-muted">Expand a row to see its blockchain payout verification details</span>
      </div>

      {isLoading ? <div className="animate-pulse h-64 bg-paper2 rounded-xl" /> : (
        <div className="bg-white rounded-xl border border-paper2 overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="bg-paper border-b border-paper2">
              <tr>
                {['Order ID', 'User', 'Pair', 'Status', 'Settlement TX', 'Created'].map(h => (
                  <th key={h} className="px-4 py-3 text-left text-xs font-medium text-muted uppercase whitespace-nowrap">{h}</th>
                ))}
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {orders.map(o => <OrderPayoutRow key={o.order_id} order={o} />)}
            </tbody>
          </table>
          {orders.length === 0 && <p className="text-center text-muted py-10 text-sm">No orders match this filter.</p>}
        </div>
      )}
    </div>
  )
}
