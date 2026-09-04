'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminOrderApi } from '@/lib/api/admin'

type OrderEvent = { from_status: string | null; to_status: string; actor_type: string; reason: string | null; occurred_at: string }
type Order = {
  order_id: string; sell_asset: string; buy_asset: string
  sell_network: string | null; buy_network: string | null
  sell_amount: string; buy_amount: string; fee_amount: string; rate: string
  status: string; risk_status: string; reconciliation_status: string
  deposit_txid: string | null; settlement_txid: string | null
  deposit_confirmations: number; completed_at: string | null; created_at: string
  deposit_instructions?: { address: string; asset: string; network: string; amount: string; memo?: string } | null
  events: OrderEvent[]
  user?: { id: number; name: string; email: string }
}

const STATUS_COLORS: Record<string, string> = {
  awaiting_deposit: 'bg-yellow-50 text-yellow-700', deposit_detected: 'bg-blue-50 text-blue-700',
  deposit_confirmed: 'bg-blue-100 text-blue-800', risk_review: 'bg-orange-50 text-orange-700',
  provider_execution_pending: 'bg-blue-50 text-blue-700', provider_executed: 'bg-blue-100 text-blue-800',
  settlement_pending: 'bg-blue-50 text-blue-700', completed: 'bg-emerald-100 text-emerald-700',
  failed: 'bg-red-100 text-red-700', cancelled: 'bg-gray-100 text-gray-500',
  refund_pending: 'bg-yellow-100 text-yellow-700', refunded: 'bg-emerald-50 text-emerald-600',
}

function ActionModal({ order, onClose }: { order: Order; onClose: () => void }) {
  const qc = useQueryClient()
  const [reason, setReason] = useState('')

  const clearRisk    = useMutation({ mutationFn: () => AdminOrderApi.clearRisk(order.order_id, reason), onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-orders'] }); toast.success('Risk cleared'); onClose() }, onError: () => toast.error('Failed') })
  const refund       = useMutation({ mutationFn: () => AdminOrderApi.refund(order.order_id, { reason }), onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-orders'] }); toast.success('Refund initiated'); onClose() }, onError: () => toast.error('Failed') })
  const markRefunded = useMutation({ mutationFn: () => AdminOrderApi.markRefunded(order.order_id, { reason }), onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-orders'] }); toast.success('Marked refunded'); onClose() }, onError: () => toast.error('Failed') })
  const fail         = useMutation({ mutationFn: () => AdminOrderApi.fail(order.order_id, { reason }), onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-orders'] }); toast.success('Marked failed'); onClose() }, onError: () => toast.error('Failed') })
  const cancel       = useMutation({ mutationFn: () => AdminOrderApi.cancel(order.order_id, { reason }), onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-orders'] }); toast.success('Cancelled'); onClose() }, onError: () => toast.error('Failed') })

  const canClearRisk    = order.status === 'risk_review'
  const canRefund       = ['failed', 'cancelled'].includes(order.status)
  const canMarkRefunded = order.status === 'refund_pending'
  const canFail         = !['completed', 'failed', 'refunded'].includes(order.status)
  const canCancel       = order.status === 'awaiting_deposit'

  return (
    <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4" onClick={onClose}>
      <div className="bg-white rounded-xl shadow-2xl p-6 max-w-2xl w-full space-y-5 max-h-[90vh] overflow-y-auto" onClick={e => e.stopPropagation()}>
        <div className="flex items-center justify-between">
          <h2 className="font-bold text-ink text-lg">Order {order.order_id.slice(0,8)}…</h2>
          <button onClick={onClose} className="text-muted hover:text-ink text-xl">✕</button>
        </div>

        {/* Summary */}
        <div className="grid grid-cols-2 gap-3 bg-paper rounded-lg p-4 font-mono text-xs">
          {([
            ['Sell', `${order.sell_amount} ${order.sell_asset}${order.sell_network ? ` (${order.sell_network})` : ''}`],
            ['Receive', `${order.buy_amount} ${order.buy_asset}${order.buy_network ? ` (${order.buy_network})` : ''}`],
            ['Fee', order.fee_amount], ['Rate', parseFloat(order.sell_amount) > 0 ? `1 ${order.sell_asset} = ${(parseFloat(order.buy_amount) / parseFloat(order.sell_amount)).toPrecision(6).replace(/\.?0+$/, '')} ${order.buy_asset}` : order.rate],
            ['Status', order.status], ['Risk', order.risk_status],
            ['Reconciliation', order.reconciliation_status],
            ['Deposit TxID', order.deposit_txid ?? '—'], ['Settlement TxID', order.settlement_txid ?? '—'],
            ['Confirmations', String(order.deposit_confirmations)],
            ['Completed', order.completed_at ?? '—'], ['Created', order.created_at],
          ] as [string, string][]).map(([k, v]) => (
            <div key={k}><span className="text-muted">{k}: </span><span className="text-ink font-semibold break-all">{v}</span></div>
          ))}
        </div>

        {/* Deposit instructions */}
        {order.deposit_instructions && (
          <div className="bg-yellow-50 border border-yellow-200 rounded-lg p-3 text-xs font-mono space-y-1">
            <p className="font-semibold text-yellow-800 mb-1">Deposit Instructions</p>
            <p>Address: <span className="font-semibold break-all">{order.deposit_instructions.address}</span></p>
            {order.deposit_instructions.memo && <p>Memo: {order.deposit_instructions.memo}</p>}
            <p>Network: {order.deposit_instructions.network} · Amount: {order.deposit_instructions.amount} {order.deposit_instructions.asset}</p>
          </div>
        )}

        {/* Events */}
        {(order.events?.length ?? 0) > 0 && (
          <div className="space-y-2">
            <p className="text-xs font-semibold text-muted uppercase tracking-widest">Event History</p>
            <div className="space-y-1.5">
              {(order.events ?? []).map((ev, i) => (
                <div key={i} className="flex items-start gap-3 text-xs">
                  <div className="w-2 h-2 rounded-full bg-gold mt-1 shrink-0" />
                  <div>
                    <span className="font-semibold text-ink">{ev.from_status ?? '—'} → {ev.to_status}</span>
                    <span className="text-muted ml-2">({ev.actor_type})</span>
                    {ev.reason && <p className="text-muted mt-0.5">{ev.reason}</p>}
                    <p className="text-muted/60">{new Date(ev.occurred_at).toLocaleString()}</p>
                  </div>
                </div>
              ))}
            </div>
          </div>
        )}

        {/* Actions */}
        {(canClearRisk || canRefund || canMarkRefunded || canFail || canCancel) && (
          <div className="space-y-3 border-t border-paper2 pt-4">
            <textarea value={reason} onChange={e => setReason(e.target.value)} placeholder="Reason (required for most actions)" rows={2}
              className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm resize-none" />
            <div className="flex flex-wrap gap-2">
              {canClearRisk    && <button onClick={() => clearRisk.mutate()}    disabled={clearRisk.isPending}    className="px-3 py-2 bg-emerald-600 text-white text-xs rounded-lg hover:bg-emerald-700">Clear Risk Review</button>}
              {canRefund       && <button onClick={() => refund.mutate()}       disabled={refund.isPending}       className="px-3 py-2 bg-blue-600 text-white text-xs rounded-lg hover:bg-blue-700">Initiate Refund</button>}
              {canMarkRefunded && <button onClick={() => markRefunded.mutate()} disabled={markRefunded.isPending} className="px-3 py-2 bg-emerald-600 text-white text-xs rounded-lg hover:bg-emerald-700">Mark Refunded</button>}
              {canFail         && <button onClick={() => fail.mutate()}         disabled={fail.isPending}         className="px-3 py-2 bg-red-600 text-white text-xs rounded-lg hover:bg-red-700">Mark Failed</button>}
              {canCancel       && <button onClick={() => cancel.mutate()}       disabled={cancel.isPending}       className="px-3 py-2 bg-gray-600 text-white text-xs rounded-lg hover:bg-gray-700">Cancel Order</button>}
            </div>
          </div>
        )}
      </div>
    </div>
  )
}

export default function AdminOrdersPage() {
  const [selected, setSelected] = useState<Order | null>(null)
  const [filters, setFilters] = useState({ status: '', risk_status: '', user_id: '' })

  const { data, isLoading } = useQuery({
    queryKey: ['admin-orders', filters],
    queryFn: () => AdminOrderApi.list(filters).then(r => r.data),
  })
  const orders: Order[] = data?.data ?? data ?? []
  const meta = data?.meta

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold text-ink">Orders</h1>
        <p className="text-sm text-muted mt-0.5">Quote-based exchange orders — view, manage transitions</p>
      </div>

      <div className="flex flex-wrap gap-2">
        <select value={filters.status} onChange={e => setFilters(f => ({ ...f, status: e.target.value }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm">
          <option value="">All statuses</option>
          {['awaiting_deposit','deposit_detected','deposit_confirmed','risk_review','provider_execution_pending','provider_executed','settlement_pending','completed','failed','cancelled','refund_pending','refunded'].map(s => <option key={s} value={s}>{s}</option>)}
        </select>
        <select value={filters.risk_status} onChange={e => setFilters(f => ({ ...f, risk_status: e.target.value }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm">
          <option value="">All risk</option>
          {['pending','cleared','flagged','rejected'].map(s => <option key={s} value={s}>{s}</option>)}
        </select>
        <input placeholder="User ID" value={filters.user_id} onChange={e => setFilters(f => ({ ...f, user_id: e.target.value }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm w-28" />
      </div>

      {meta && <p className="text-xs text-muted">{meta.total} orders total</p>}

      {isLoading ? <div className="animate-pulse h-64 bg-paper2 rounded-xl" /> : (
        <div className="bg-white rounded-xl border border-paper2 overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="bg-paper border-b border-paper2">
              <tr>{['Order ID','User','Pair','Sell Amt','Buy Amt','Status','Risk','Created','Actions'].map(h => (
                <th key={h} className="px-4 py-3 text-left text-xs font-medium text-muted uppercase whitespace-nowrap">{h}</th>
              ))}</tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {orders.map(o => (
                <tr key={o.order_id} className="hover:bg-paper/50">
                  <td className="px-4 py-3 font-mono text-xs text-muted">{o.order_id.slice(0,8)}…</td>
                  <td className="px-4 py-3 text-xs">{o.user?.email ?? '—'}</td>
                  <td className="px-4 py-3 font-mono">
                    <span className="font-semibold">{o.sell_asset}</span>
                    <span className="text-muted mx-1">→</span>
                    <span className="font-semibold text-emerald-700">{o.buy_asset}</span>
                  </td>
                  <td className="px-4 py-3 font-mono">{o.sell_amount}</td>
                  <td className="px-4 py-3 font-mono text-emerald-700">{o.buy_amount}</td>
                  <td className="px-4 py-3">
                    <span className={`px-2 py-0.5 rounded-full text-[10px] font-medium whitespace-nowrap ${STATUS_COLORS[o.status] ?? 'bg-gray-100 text-gray-500'}`}>{o.status}</span>
                  </td>
                  <td className="px-4 py-3">
                    <span className={`px-2 py-0.5 rounded-full text-[10px] font-medium ${o.risk_status === 'flagged' ? 'bg-red-50 text-red-600' : o.risk_status === 'cleared' ? 'bg-emerald-50 text-emerald-700' : 'bg-gray-100 text-gray-500'}`}>{o.risk_status}</span>
                  </td>
                  <td className="px-4 py-3 text-xs text-muted whitespace-nowrap">{new Date(o.created_at).toLocaleDateString()}</td>
                  <td className="px-4 py-3">
                    <button onClick={() => setSelected(o)} className="text-xs px-2 py-1 border border-paper2 rounded hover:bg-paper">Manage</button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          {orders.length === 0 && <p className="text-center text-muted py-10 text-sm">No orders found</p>}
        </div>
      )}

      {selected && <ActionModal order={selected} onClose={() => setSelected(null)} />}
    </div>
  )
}
