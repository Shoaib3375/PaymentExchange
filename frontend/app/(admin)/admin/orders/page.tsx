'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminOrderApi } from '@/lib/api/admin'
import type { SwapTimeline } from '@/lib/types'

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
  awaiting_deposit: 'bg-yellow-50 text-yellow-700',
  deposit_detected: 'bg-blue-50 text-blue-700',
  deposit_confirmed: 'bg-blue-100 text-blue-800',
  risk_review: 'bg-orange-50 text-orange-700',
  provider_execution_pending: 'bg-blue-50 text-blue-700',
  provider_executed: 'bg-blue-100 text-blue-800',
  settlement_pending: 'bg-purple-50 text-purple-700',
  payout_pending: 'bg-purple-100 text-purple-800',
  payout_verified: 'bg-emerald-50 text-emerald-700',
  completed: 'bg-emerald-100 text-emerald-700',
  failed: 'bg-red-100 text-red-700',
  cancelled: 'bg-gray-100 text-gray-500',
  refund_pending: 'bg-yellow-100 text-yellow-700',
  refunded: 'bg-emerald-50 text-emerald-600',
  provider_hold: 'bg-orange-100 text-orange-700',
  amount_mismatch: 'bg-red-50 text-red-600',
  reconciliation_required: 'bg-orange-50 text-orange-700',
}

const ALL_STATUSES = [
  'awaiting_deposit','deposit_detected','deposit_confirmed','risk_review',
  'provider_execution_pending','provider_executed','settlement_pending',
  'payout_pending','payout_verified',
  'completed','failed','cancelled','refund_pending','refunded',
  'provider_hold','amount_mismatch','reconciliation_required',
]

// ── Provider Execution section ────────────────────────────────────────────────
type ProviderExecution = {
  id: number
  order_uuid: string
  provider_identifier: string
  provider_order_id: string | null
  provider_status: string | null
  sell_asset: string | null
  buy_asset: string | null
  sell_amount: string | null
  buy_amount: string | null
  provider_fee: string | null
  network_fee: string | null
  executed_at: string | null
  raw_response: Record<string, unknown> | null
  error_message: string | null
  created_at: string
}

function ProviderExecutionSection({ orderUuid }: { orderUuid: string }) {
  const [open, setOpen] = useState(false)
  const [showRaw, setShowRaw] = useState(false)

  const { data: ex, isLoading, isError } = useQuery<ProviderExecution>({
    queryKey: ['order-execution', orderUuid],
    queryFn: () => AdminOrderApi.execution(orderUuid).then(r => r.data?.execution ?? r.data),
    enabled: open,
    retry: 1,
  })

  return (
    <div>
      <button
        onClick={() => setOpen(o => !o)}
        className="flex items-center justify-between w-full text-left group"
      >
        <p className="text-xs font-semibold text-muted uppercase tracking-wider">
          Provider Execution
        </p>
        <svg
          width="12" height="12" viewBox="0 0 24 24" fill="none"
          stroke="currentColor" strokeWidth="2"
          className={`text-muted transition-transform ${open ? 'rotate-180' : ''}`}
        >
          <path d="M6 9l6 6 6-6"/>
        </svg>
      </button>

      {open && (
        <div className="mt-2">
          {isLoading && (
            <div className="space-y-2 animate-pulse">
              <div className="h-4 bg-paper2 rounded w-2/3" />
              <div className="h-4 bg-paper2 rounded w-1/2" />
            </div>
          )}
          {isError && (
            <p className="text-xs text-muted italic">No execution record found for this order.</p>
          )}
          {ex && (
            <div className="space-y-3">
              {/* Key fields */}
              <div className="bg-paper rounded-lg p-3 font-mono text-xs grid grid-cols-2 gap-x-4 gap-y-1.5">
                <div><span className="text-muted">Provider: </span><span className="font-semibold capitalize">{ex.provider_identifier}</span></div>
                <div><span className="text-muted">Provider Order ID: </span><span className="break-all">{ex.provider_order_id ?? '—'}</span></div>
                <div><span className="text-muted">Provider Status: </span>
                  <span className={`font-semibold ${ex.provider_status === 'finished' || ex.provider_status === 'completed' ? 'text-emerald-700' : ex.provider_status === 'failed' || ex.provider_status === 'error' ? 'text-red-600' : 'text-amber-600'}`}>
                    {ex.provider_status ?? '—'}
                  </span>
                </div>
                <div><span className="text-muted">Executed at: </span><span>{ex.executed_at ? new Date(ex.executed_at).toLocaleString() : '—'}</span></div>
                <div><span className="text-muted">Sell: </span><span>{ex.sell_amount} {ex.sell_asset}</span></div>
                <div><span className="text-muted">Buy: </span><span>{ex.buy_amount} {ex.buy_asset}</span></div>
                <div><span className="text-muted">Provider fee: </span><span>{ex.provider_fee ?? '—'}</span></div>
                <div><span className="text-muted">Network fee: </span><span>{ex.network_fee ?? '—'}</span></div>
                {ex.error_message && (
                  <div className="col-span-2 text-red-600">
                    <span className="text-muted">Error: </span>{ex.error_message}
                  </div>
                )}
              </div>

              {/* Raw response */}
              {ex.raw_response && (
                <div>
                  <button
                    onClick={() => setShowRaw(s => !s)}
                    className="flex items-center gap-1.5 text-xs text-muted hover:text-ink transition-colors"
                  >
                    <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className={`transition-transform ${showRaw ? 'rotate-90' : ''}`}><path d="M9 18l6-6-6-6"/></svg>
                    {showRaw ? 'Hide' : 'Show'} raw provider response
                  </button>
                  {showRaw && (
                    <pre className="mt-2 rounded-lg p-3 text-[10px] font-mono overflow-x-auto max-h-64 overflow-y-auto leading-relaxed" style={{ background: '#1a2332', color: '#a3e6b0' }}>
                      {JSON.stringify(ex.raw_response, null, 2)}
                    </pre>
                  )}
                </div>
              )}
            </div>
          )}
        </div>
      )}
    </div>
  )
}

// ── Swap Timeline Drawer ──────────────────────────────────────────────────────
function SwapTimelineDrawer({ orderUuid, onClose }: { orderUuid: string; onClose: () => void }) {
  const { data: timeline, isLoading } = useQuery<SwapTimeline>({
    queryKey: ['swap-timeline', orderUuid],
    queryFn: () => AdminOrderApi.swapTimeline(orderUuid).then(r => r.data),
  })

  return (
    <div className="fixed inset-0 bg-black/50 z-[60] flex items-end sm:items-center justify-center p-4" onClick={onClose}>
      <div className="bg-white rounded-xl shadow-2xl w-full max-w-3xl max-h-[90vh] overflow-y-auto" onClick={e => e.stopPropagation()}>
        <div className="sticky top-0 bg-white border-b border-paper2 px-6 py-4 flex items-center justify-between">
          <h2 className="font-bold text-ink">Swap Timeline — {orderUuid.slice(0, 8)}…</h2>
          <button onClick={onClose} className="text-muted hover:text-ink text-lg">✕</button>
        </div>

        {isLoading ? (
          <div className="p-6 space-y-3">{[1,2,3].map(i => <div key={i} className="animate-pulse h-16 bg-paper2 rounded-lg" />)}</div>
        ) : !timeline ? (
          <div className="p-6 text-center text-muted text-sm">Timeline not available.</div>
        ) : (
          <div className="p-6 space-y-6 text-sm">
            {/* Order summary */}
            <div className="bg-paper rounded-lg p-4 font-mono text-xs grid grid-cols-2 gap-2">
              <div><span className="text-muted">Status: </span><span className="font-semibold">{timeline.order.status}</span></div>
              <div><span className="text-muted">Provider: </span><span>{timeline.order.provider ?? '—'}</span></div>
              <div><span className="text-muted">Sell: </span><span>{timeline.order.sell_amount} {timeline.order.sell_currency}</span></div>
              <div><span className="text-muted">Buy: </span><span>{timeline.order.buy_amount} {timeline.order.buy_currency}</span></div>
              {timeline.order.deposit_txid && <div className="col-span-2"><span className="text-muted">Deposit TX: </span><span className="break-all">{timeline.order.deposit_txid}</span></div>}
              {timeline.order.settlement_txid && <div className="col-span-2"><span className="text-muted">Settlement TX: </span><span className="break-all">{timeline.order.settlement_txid}</span></div>}
            </div>

            {/* State transitions */}
            {timeline.events.length > 0 && (
              <div>
                <p className="text-xs font-semibold text-muted uppercase tracking-wider mb-2">State Transitions</p>
                <div className="space-y-1.5">
                  {timeline.events.map((ev, i) => (
                    <div key={i} className="flex items-start gap-2 text-xs">
                      <div className="w-2 h-2 rounded-full bg-gold mt-1 shrink-0" />
                      <span className="font-mono font-semibold text-ink">{ev.from_status ?? '—'} → {ev.to_status}</span>
                      <span className="text-muted">· {ev.actor_type}</span>
                      {ev.reason && <span className="text-muted truncate">· {ev.reason}</span>}
                      <span className="text-muted/40 shrink-0 ml-auto">{new Date(ev.occurred_at).toLocaleTimeString()}</span>
                    </div>
                  ))}
                </div>
              </div>
            )}

            {/* Blockchain deposits */}
            {timeline.blockchain_deposits.length > 0 && (
              <div>
                <p className="text-xs font-semibold text-muted uppercase tracking-wider mb-2">Blockchain Deposits</p>
                {timeline.blockchain_deposits.map((d, i) => (
                  <div key={i} className="bg-paper rounded-lg p-3 text-xs font-mono space-y-1 mb-2">
                    <div className="flex items-center justify-between">
                      <span className="font-semibold">{d.received_amount} {d.currency} ({d.network})</span>
                      <span className={`px-2 py-0.5 rounded-full text-[10px] ${d.status === 'confirmed' ? 'bg-emerald-100 text-emerald-700' : 'bg-yellow-50 text-yellow-700'}`}>{d.status}</span>
                    </div>
                    <p className="text-muted">{d.confirmations}/{d.required} confirmations{d.tx_hash ? ` · TX: ${d.tx_hash.slice(0,16)}…` : ''}</p>
                  </div>
                ))}
              </div>
            )}

            {/* Blockchain payouts */}
            {timeline.blockchain_payouts.length > 0 && (
              <div>
                <p className="text-xs font-semibold text-muted uppercase tracking-wider mb-2">Blockchain Payouts</p>
                {timeline.blockchain_payouts.map((p, i) => (
                  <div key={i} className="bg-paper rounded-lg p-3 text-xs font-mono space-y-1 mb-2">
                    <div className="flex items-center justify-between">
                      <span className="font-semibold">{p.received_amount ?? '?'} {p.currency} ({p.network})</span>
                      <span className={`px-2 py-0.5 rounded-full text-[10px] ${p.status === 'verified' ? 'bg-emerald-100 text-emerald-700' : p.status === 'mismatch' || p.status === 'amount_low' ? 'bg-red-100 text-red-700' : 'bg-yellow-50 text-yellow-700'}`}>{p.status}</span>
                    </div>
                    <p className="text-muted">Address: {p.address_verified ? '✓' : '✗'} · Amount: {p.amount_verified ? '✓' : '✗'}{p.tx_hash ? ` · TX: ${p.tx_hash.slice(0,16)}…` : ''}</p>
                  </div>
                ))}
              </div>
            )}

            {/* Reconciliation cases */}
            {timeline.reconciliation_cases.length > 0 && (
              <div>
                <p className="text-xs font-semibold text-muted uppercase tracking-wider mb-2">Reconciliation Cases ({timeline.reconciliation_cases.length})</p>
                {timeline.reconciliation_cases.map((c, i) => (
                  <div key={i} className="bg-orange-50 border border-orange-200 rounded-lg p-3 text-xs mb-2">
                    <div className="flex items-center justify-between mb-1">
                      <span className="font-semibold text-orange-800">{c.case_type.replace(/_/g, ' ')}</span>
                      <span className={`px-1.5 py-0.5 rounded text-[10px] font-medium ${c.status === 'resolved' || c.status === 'auto_resolved' ? 'bg-emerald-100 text-emerald-700' : 'bg-orange-100 text-orange-700'}`}>{c.status.replace(/_/g, ' ')}</span>
                    </div>
                    <p className="text-orange-700">{c.description}</p>
                  </div>
                ))}
              </div>
            )}

            {/* Recovery actions */}
            {timeline.recovery_actions.length > 0 && (
              <div>
                <p className="text-xs font-semibold text-muted uppercase tracking-wider mb-2">Recovery Actions ({timeline.recovery_actions.length})</p>
                {timeline.recovery_actions.map((a, i) => (
                  <div key={i} className="flex items-center gap-2 text-xs bg-paper rounded-lg p-2 mb-1">
                    <span className={`px-1.5 py-0.5 rounded text-[10px] font-medium shrink-0 ${a.status === 'completed' ? 'bg-emerald-100 text-emerald-700' : a.status === 'failed' ? 'bg-red-100 text-red-700' : 'bg-yellow-50 text-yellow-700'}`}>{a.status}</span>
                    <span className="font-semibold text-ink">{a.action_type.replace(/_/g, ' ')}</span>
                    {a.result && <span className="text-muted truncate">· {a.result}</span>}
                    <span className="text-muted/40 ml-auto shrink-0">{new Date(a.created_at).toLocaleTimeString()}</span>
                  </div>
                ))}
              </div>
            )}

            {/* Provider execution — lazy-loaded on expand */}
            <ProviderExecutionSection orderUuid={orderUuid} />
          </div>
        )}
      </div>
    </div>
  )
}

// ── Action Modal ──────────────────────────────────────────────────────────────
function ActionModal({ order, onClose }: { order: Order; onClose: () => void }) {
  const qc = useQueryClient()
  const [reason, setReason] = useState('')
  const [settleTxid, setSettleTxid] = useState('')
  const [targetStatus, setTargetStatus] = useState('provider_execution_pending')
  const [showTimeline, setShowTimeline] = useState(false)

  const clearRisk      = useMutation({ mutationFn: () => AdminOrderApi.clearRisk(order.order_id, reason),                                                      onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-orders'] }); toast.success('Risk cleared'); onClose() },           onError: () => toast.error('Failed') })
  const refund         = useMutation({ mutationFn: () => AdminOrderApi.refund(order.order_id, { reason }),                                                      onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-orders'] }); toast.success('Refund initiated'); onClose() },       onError: () => toast.error('Failed') })
  const markRefunded   = useMutation({ mutationFn: () => AdminOrderApi.markRefunded(order.order_id, { reason }),                                                onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-orders'] }); toast.success('Marked refunded'); onClose() },         onError: () => toast.error('Failed') })
  const fail           = useMutation({ mutationFn: () => AdminOrderApi.fail(order.order_id, { reason }),                                                        onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-orders'] }); toast.success('Marked failed'); onClose() },           onError: () => toast.error('Failed') })
  const cancel         = useMutation({ mutationFn: () => AdminOrderApi.cancel(order.order_id, { reason }),                                                      onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-orders'] }); toast.success('Cancelled'); onClose() },               onError: () => toast.error('Failed') })
  const retryPayout    = useMutation({ mutationFn: () => AdminOrderApi.retryPayout(order.order_id, reason),                                                     onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-orders'] }); toast.success('VerifyPayout dispatched'); onClose() }, onError: () => toast.error('Failed') })
  const resumeFromHold = useMutation({ mutationFn: () => AdminOrderApi.resumeFromHold(order.order_id, { reason, target_status: targetStatus }),                 onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-orders'] }); toast.success('Resumed'); onClose() },               onError: () => toast.error('Failed') })
  const markVerified   = useMutation({ mutationFn: () => AdminOrderApi.markPayoutVerified(order.order_id, { reason, settlement_txid: settleTxid || undefined }), onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-orders'] }); toast.success('Payout verified'); onClose() },         onError: () => toast.error('Failed') })

  const canClearRisk    = order.status === 'risk_review'
  const canRefund       = ['failed', 'cancelled'].includes(order.status)
  const canMarkRefunded = order.status === 'refund_pending'
  const canFail         = !['completed', 'failed', 'refunded'].includes(order.status)
  const canCancel       = order.status === 'awaiting_deposit'
  const canRetryPayout  = ['settlement_pending', 'payout_pending', 'reconciliation_required'].includes(order.status)
  const canResumeHold   = ['provider_hold', 'amount_mismatch', 'reconciliation_required'].includes(order.status)
  const canVerifyPayout = ['settlement_pending', 'payout_pending', 'reconciliation_required'].includes(order.status)

  return (
    <>
      <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4" onClick={onClose}>
        <div className="bg-white rounded-xl shadow-2xl p-6 max-w-2xl w-full space-y-5 max-h-[90vh] overflow-y-auto" onClick={e => e.stopPropagation()}>
          <div className="flex items-center justify-between">
            <h2 className="font-bold text-ink text-lg">Order {order.order_id.slice(0, 8)}…</h2>
            <div className="flex gap-2">
              <button onClick={() => setShowTimeline(true)} className="px-3 py-1.5 bg-blue-50 border border-blue-200 text-blue-700 text-xs rounded-lg hover:bg-blue-100">
                Swap Timeline
              </button>
              <button onClick={onClose} className="text-muted hover:text-ink text-xl">✕</button>
            </div>
          </div>

          {/* Summary */}
          <div className="grid grid-cols-2 gap-2 bg-paper rounded-lg p-4 font-mono text-xs">
            {([
              ['Sell',         `${order.sell_amount} ${order.sell_asset}${order.sell_network ? ` (${order.sell_network})` : ''}`],
              ['Receive',      `${order.buy_amount} ${order.buy_asset}${order.buy_network ? ` (${order.buy_network})` : ''}`],
              ['Status',       order.status],
              ['Risk',         order.risk_status],
              ['Deposit TxID', order.deposit_txid ?? '—'],
              ['Settle TxID',  order.settlement_txid ?? '—'],
              ['Confirmations',String(order.deposit_confirmations)],
              ['Created',      new Date(order.created_at).toLocaleString()],
            ] as [string, string][]).map(([k, v]) => (
              <div key={k}><span className="text-muted">{k}: </span><span className="font-semibold break-all">{v}</span></div>
            ))}
          </div>

          {/* Events */}
          {(order.events?.length ?? 0) > 0 && (
            <div className="space-y-1 max-h-36 overflow-y-auto">
              <p className="text-xs font-semibold text-muted uppercase tracking-widest">Events</p>
              {order.events.map((ev, i) => (
                <div key={i} className="flex items-start gap-2 text-xs">
                  <div className="w-2 h-2 rounded-full bg-gold mt-1 shrink-0" />
                  <span className="font-semibold">{ev.from_status ?? '—'} → {ev.to_status}</span>
                  <span className="text-muted">({ev.actor_type})</span>
                  {ev.reason && <span className="text-muted truncate">· {ev.reason}</span>}
                </div>
              ))}
            </div>
          )}

          {/* Actions */}
          <div className="space-y-3 border-t border-paper2 pt-4">
            <textarea value={reason} onChange={e => setReason(e.target.value)} placeholder="Reason (required for most actions)" rows={2}
              className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm resize-none" />

            {/* M17: Resume from hold */}
            {canResumeHold && (
              <div className="flex gap-2 items-end">
                <div className="flex-1">
                  <label className="text-xs text-muted mb-1 block">Resume to status</label>
                  <select value={targetStatus} onChange={e => setTargetStatus(e.target.value)} className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm">
                    <option value="provider_execution_pending">provider_execution_pending</option>
                    <option value="settlement_pending">settlement_pending</option>
                    <option value="payout_pending">payout_pending</option>
                  </select>
                </div>
                <button onClick={() => resumeFromHold.mutate()} disabled={resumeFromHold.isPending || !reason.trim()}
                  className="px-3 py-2 bg-blue-600 text-white text-xs rounded-lg disabled:opacity-40 whitespace-nowrap">
                  {resumeFromHold.isPending ? 'Resuming…' : 'Resume from Hold'}
                </button>
              </div>
            )}

            {/* M17: Payout actions */}
            {(canRetryPayout || canVerifyPayout) && (
              <div className="space-y-2">
                <input value={settleTxid} onChange={e => setSettleTxid(e.target.value)}
                  placeholder="Settlement TxID (optional for verify)" className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm font-mono" />
                <div className="flex gap-2 flex-wrap">
                  {canRetryPayout && (
                    <button onClick={() => retryPayout.mutate()} disabled={retryPayout.isPending}
                      className="px-3 py-2 bg-purple-600 text-white text-xs rounded-lg disabled:opacity-40">
                      {retryPayout.isPending ? 'Dispatching…' : 'Retry Payout Verification'}
                    </button>
                  )}
                  {canVerifyPayout && (
                    <button onClick={() => markVerified.mutate()} disabled={markVerified.isPending || !reason.trim()}
                      className="px-3 py-2 bg-emerald-600 text-white text-xs rounded-lg disabled:opacity-40">
                      {markVerified.isPending ? 'Verifying…' : 'Mark Payout Verified (Override)'}
                    </button>
                  )}
                </div>
              </div>
            )}

            <div className="flex flex-wrap gap-2">
              {canClearRisk    && <button onClick={() => clearRisk.mutate()}    disabled={clearRisk.isPending}    className="px-3 py-2 bg-emerald-600 text-white text-xs rounded-lg disabled:opacity-40">Clear Risk Review</button>}
              {canRefund       && <button onClick={() => refund.mutate()}       disabled={refund.isPending}       className="px-3 py-2 bg-blue-600 text-white text-xs rounded-lg disabled:opacity-40">Initiate Refund</button>}
              {canMarkRefunded && <button onClick={() => markRefunded.mutate()} disabled={markRefunded.isPending} className="px-3 py-2 bg-emerald-600 text-white text-xs rounded-lg disabled:opacity-40">Mark Refunded</button>}
              {canFail         && <button onClick={() => fail.mutate()}         disabled={fail.isPending}         className="px-3 py-2 bg-red-600 text-white text-xs rounded-lg disabled:opacity-40">Mark Failed</button>}
              {canCancel       && <button onClick={() => cancel.mutate()}       disabled={cancel.isPending}       className="px-3 py-2 bg-gray-600 text-white text-xs rounded-lg disabled:opacity-40">Cancel Order</button>}
            </div>
          </div>
        </div>
      </div>
      {showTimeline && <SwapTimelineDrawer orderUuid={order.order_id} onClose={() => setShowTimeline(false)} />}
    </>
  )
}

// ── Page ──────────────────────────────────────────────────────────────────────
export default function AdminOrdersPage() {
  const [selected, setSelected] = useState<Order | null>(null)
  const [filters, setFilters] = useState({
    status: '', risk_status: '', user_id: '',
    date_from: '', date_to: '', order_id: '', provider: '',
  })
  const [showAdvanced, setShowAdvanced] = useState(false)

  // Strip empty strings so they don't become ?status= in the query
  const activeFilters = Object.fromEntries(
    Object.entries(filters).filter(([, v]) => v !== '')
  )

  const { data, isLoading } = useQuery({
    queryKey: ['admin-orders', activeFilters],
    queryFn: () => AdminOrderApi.list(activeFilters).then(r => r.data),
  })
  const orders: Order[] = data?.data ?? data ?? []
  const meta = data?.meta

  const resetFilters = () => setFilters({ status: '', risk_status: '', user_id: '', date_from: '', date_to: '', order_id: '', provider: '' })

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold text-ink">Orders</h1>
        <p className="text-sm text-muted mt-0.5">Quote-based exchange orders — view, manage transitions, and investigate</p>
      </div>

      {/* Filters */}
      <div className="bg-white border border-paper2 rounded-xl p-4 space-y-3">
        <div className="flex flex-wrap gap-2 items-end">
          <select value={filters.status} onChange={e => setFilters(f => ({ ...f, status: e.target.value }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm">
            <option value="">All statuses</option>
            {ALL_STATUSES.map(s => <option key={s} value={s}>{s}</option>)}
          </select>
          <select value={filters.risk_status} onChange={e => setFilters(f => ({ ...f, risk_status: e.target.value }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm">
            <option value="">All risk</option>
            {['pending','cleared','flagged','rejected'].map(s => <option key={s} value={s}>{s}</option>)}
          </select>
          <select value={filters.provider} onChange={e => setFilters(f => ({ ...f, provider: e.target.value }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm">
            <option value="">All providers</option>
            {['changenow','changelly','simpleswap','fixedfloat','sandbox'].map(p => <option key={p} value={p}>{p}</option>)}
          </select>
          <input placeholder="User ID" value={filters.user_id} onChange={e => setFilters(f => ({ ...f, user_id: e.target.value }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm w-28" />
          <button onClick={() => setShowAdvanced(!showAdvanced)} className="text-xs text-muted px-2 py-1.5 border border-paper2 rounded-lg hover:bg-paper whitespace-nowrap">
            {showAdvanced ? 'Hide filters' : '+ More filters'}
          </button>
          {Object.values(activeFilters).some(Boolean) && (
            <button onClick={resetFilters} className="text-xs text-red-500 hover:text-red-700">Clear all</button>
          )}
        </div>
        {showAdvanced && (
          <div className="flex flex-wrap gap-2 pt-1 border-t border-paper2">
            <div>
              <label className="text-[10px] text-muted block mb-1">Order UUID</label>
              <input placeholder="paste UUID…" value={filters.order_id} onChange={e => setFilters(f => ({ ...f, order_id: e.target.value }))}
                className="border border-paper2 rounded-lg px-3 py-2 text-xs font-mono w-56" />
            </div>
            <div>
              <label className="text-[10px] text-muted block mb-1">From date</label>
              <input type="date" value={filters.date_from} onChange={e => setFilters(f => ({ ...f, date_from: e.target.value }))}
                className="border border-paper2 rounded-lg px-3 py-2 text-sm" />
            </div>
            <div>
              <label className="text-[10px] text-muted block mb-1">To date</label>
              <input type="date" value={filters.date_to} onChange={e => setFilters(f => ({ ...f, date_to: e.target.value }))}
                className="border border-paper2 rounded-lg px-3 py-2 text-sm" />
            </div>
          </div>
        )}
      </div>

      {meta && <p className="text-xs text-muted">{meta.total} orders total</p>}

      {isLoading ? (
        <div className="animate-pulse h-64 bg-paper2 rounded-xl" />
      ) : (
        <div className="bg-white rounded-xl border border-paper2 overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="bg-paper border-b border-paper2">
              <tr>
                {['Order ID','User','Pair','Sell','Receive','Status','Risk','Created',''].map(h => (
                  <th key={h} className="px-4 py-3 text-left text-xs font-medium text-muted uppercase whitespace-nowrap">{h}</th>
                ))}
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {orders.map(o => (
                <tr key={o.order_id} className="hover:bg-paper/50">
                  <td className="px-4 py-3 font-mono text-xs text-muted">{o.order_id.slice(0,8)}…</td>
                  <td className="px-4 py-3 text-xs">{o.user?.email ?? '—'}</td>
                  <td className="px-4 py-3 font-mono text-xs">
                    <span className="font-semibold">{o.sell_asset}</span>
                    <span className="text-muted mx-1">→</span>
                    <span className="font-semibold text-emerald-700">{o.buy_asset}</span>
                  </td>
                  <td className="px-4 py-3 font-mono text-xs">{o.sell_amount}</td>
                  <td className="px-4 py-3 font-mono text-xs text-emerald-700">{o.buy_amount}</td>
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
