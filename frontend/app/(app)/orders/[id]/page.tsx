'use client'
import Link from 'next/link'
import { useOrder, useCancelOrder } from '@/lib/hooks'
import { StatusBadge, ProviderBadge } from '../_shared'
import type { Order } from '@/lib/types'

// ── Rate formatter ────────────────────────────────────────────────────────────
function formatRate(rateStr: string): string {
  const n = parseFloat(rateStr)
  if (!isFinite(n) || n === 0) return '0'
  if (n >= 1) return n.toPrecision(6).replace(/\.?0+$/, '')
  return n.toFixed(8).replace(/\.?0+$/, '')
}

// ── Block explorer helper (same logic as QuoteExchangeWizard) ─────────────────
function explorerUrl(txid: string, network?: string | null): string | null {
  if (!txid) return null
  const n = (network ?? '').toUpperCase()
  if (n.includes('TRC') || n === 'TRX')            return `https://tronscan.org/#/transaction/${txid}`
  if (n.includes('BEP') || n === 'BSC')            return `https://bscscan.com/tx/${txid}`
  if (n.includes('SOL'))                           return `https://solscan.io/tx/${txid}`
  if (n.includes('MATIC') || n === 'POLYGON')      return `https://polygonscan.com/tx/${txid}`
  if (n.includes('ARB') || n === 'ARBITRUM')       return `https://arbiscan.io/tx/${txid}`
  if (n.includes('OP') || n === 'OPTIMISM')        return `https://optimistic.etherscan.io/tx/${txid}`
  if (n === 'BTC')                                 return `https://mempool.space/tx/${txid}`
  if (n === 'XRP')                                 return `https://xrpscan.com/tx/${txid}`
  if (n === 'LTC')                                 return `https://litecoinspace.org/tx/${txid}`
  return `https://etherscan.io/tx/${txid}`
}

// ── Small helpers ─────────────────────────────────────────────────────────────
function CopyButton({ value }: { value: string }) {
  return (
    <button
      type="button"
      onClick={async (e) => { e.preventDefault(); await navigator.clipboard.writeText(value) }}
      className="text-muted hover:text-ink transition-colors shrink-0"
      title="Copy"
    >
      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
        <rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15V5a2 2 0 012-2h10"/>
      </svg>
    </button>
  )
}

function TxRow({ label, txid, network }: { label: string; txid: string; network?: string | null }) {
  const url = explorerUrl(txid, network)
  return (
    <div className="flex justify-between py-1.5 border-b border-paper2 last:border-0 col-span-2 items-center gap-2">
      <span className="text-muted text-sm shrink-0">{label}</span>
      <div className="flex items-center gap-1.5 min-w-0">
        <span className="font-mono text-xs text-ink truncate">{txid.slice(0, 18)}…</span>
        {url && (
          <a href={url} target="_blank" rel="noopener noreferrer"
            className="text-gold/70 hover:text-gold shrink-0" title="View on block explorer">
            <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
              <path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/>
              <polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>
            </svg>
          </a>
        )}
        <CopyButton value={txid} />
      </div>
    </div>
  )
}

// ── Order detail component ────────────────────────────────────────────────────
function OrderDetail({ order }: { order: Order }) {
  const cancelOrder = useCancelOrder()
  const isActive = !['completed', 'failed', 'refunded', 'cancelled'].includes(order.status)

  return (
    <div className="space-y-5">
      {/* Header */}
      <div className="flex items-center gap-3 flex-wrap">
        <Link href="/orders" className="text-muted hover:text-ink transition-colors shrink-0">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
            <path d="M19 12H5M12 5l-7 7 7 7"/>
          </svg>
        </Link>
        <h1 className="text-lg font-semibold text-ink">
          Order <span className="font-mono">{order.order_id.slice(0, 8)}…</span>
        </h1>
        <StatusBadge status={order.status} />
      </div>

      {/* Amounts hero */}
      <div className="bg-ink rounded-2xl p-5">
        <div className="flex items-start justify-between gap-3">
          <div className="min-w-0 flex-1">
            <p className="text-[#F2F4EF]/50 text-xs mb-1">You send</p>
            <p className="text-xl sm:text-2xl font-bold font-mono text-[#F2F4EF] break-all leading-tight">{order.sell_amount}</p>
            <p className="text-[#F2F4EF]/50 text-sm mt-0.5">
              {order.sell_asset}{order.sell_network && ` · ${order.sell_network}`}
            </p>
          </div>
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#F2F4EF" strokeWidth="1.5" className="opacity-30 shrink-0 mt-2">
            <path d="M5 12h14M13 6l6 6-6 6"/>
          </svg>
          <div className="text-right min-w-0 flex-1">
            <p className="text-[#F2F4EF]/50 text-xs mb-1">You receive</p>
            <p className="text-xl sm:text-2xl font-bold font-mono text-[#34d399] break-all leading-tight">{order.buy_amount}</p>
            <p className="text-[#F2F4EF]/50 text-sm mt-0.5">
              {order.buy_asset}{order.buy_network && ` · ${order.buy_network}`}
            </p>
          </div>
        </div>
      </div>

      {/* Deposit instructions */}
      {order.status === 'awaiting_deposit' && (
        order.deposit_instructions ? (
          <div className="border border-yellow-200 bg-yellow-50 rounded-xl p-4 space-y-3">
            <div className="flex items-center gap-2 text-yellow-800">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                <circle cx="12" cy="12" r="10"/><path d="M12 8v4l3 3"/>
              </svg>
              <span className="text-sm font-semibold">
                Send exactly {order.deposit_instructions.amount} {order.deposit_instructions.asset} to this address
              </span>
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
            <div className="flex gap-4 text-xs text-yellow-700">
              <span>Network: <strong>{order.deposit_instructions.network}</strong></span>
              <span>Amount: <strong>{order.deposit_instructions.amount} {order.deposit_instructions.asset}</strong></span>
            </div>
          </div>
        ) : (
          <div className="border border-paper2 bg-paper rounded-xl p-4 flex items-center gap-3">
            <div className="w-4 h-4 border-2 border-paper2 border-t-gold rounded-full animate-spin shrink-0" />
            <div>
              <p className="text-sm font-medium text-ink">Generating your deposit address…</p>
              <p className="text-xs text-muted mt-0.5">Usually ready in under 10 seconds</p>
            </div>
          </div>
        )
      )}

      {/* Deposit detection / confirmation progress */}
      {(order.status === 'deposit_detected' || order.status === 'deposit_confirmed') && (
        <div className="border border-blue-200 bg-blue-50 rounded-xl p-4 space-y-3">
          <div className="flex items-center gap-2 text-blue-800 font-semibold text-sm">
            <div className="w-4 h-4 border-2 border-blue-300 border-t-blue-700 rounded-full animate-spin shrink-0" />
            {order.status === 'deposit_detected' ? 'Deposit detected — awaiting confirmations' : 'Deposit confirmed — processing exchange'}
          </div>

          {/* Confirmation progress bar */}
          {order.deposit_confirmations > 0 && (
            <div className="space-y-1.5">
              <div className="flex items-center justify-between text-xs text-blue-700">
                <span>Confirmations</span>
                <span className="font-mono font-semibold">{order.deposit_confirmations} confirmed</span>
              </div>
              <div className="h-2 bg-blue-100 rounded-full overflow-hidden">
                <div
                  className="h-full bg-blue-500 rounded-full transition-all duration-500"
                  style={{ width: `${Math.min(100, (order.deposit_confirmations / Math.max(order.deposit_confirmations, 3)) * 100)}%` }}
                />
              </div>
            </div>
          )}

          {/* TX hash prominently shown during deposit_detected */}
          {order.deposit_txid && (
            <div className="bg-white rounded-lg p-3 border border-blue-100">
              <p className="text-[10px] text-blue-600 uppercase tracking-wide font-semibold mb-1">Deposit transaction</p>
              <div className="flex items-center gap-2">
                <span className="font-mono text-xs text-blue-900 truncate flex-1">{order.deposit_txid.slice(0, 22)}…</span>
                {explorerUrl(order.deposit_txid, order.sell_network) && (
                  <a href={explorerUrl(order.deposit_txid, order.sell_network)!}
                    target="_blank" rel="noopener noreferrer"
                    className="flex items-center gap-1 text-xs text-blue-600 hover:text-blue-800 font-medium whitespace-nowrap shrink-0">
                    View on explorer
                    <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                      <path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/>
                      <polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>
                    </svg>
                  </a>
                )}
              </div>
            </div>
          )}
        </div>
      )}


      {order.status === 'completed' && (
        <div className="bg-emerald-50 border border-emerald-200 rounded-xl p-4 text-emerald-800 text-sm space-y-2">
          <p className="font-semibold">✓ Exchange complete</p>
          <p>{order.buy_amount} {order.buy_asset} sent to your wallet.</p>
          {order.settlement_txid && explorerUrl(order.settlement_txid, order.buy_network) && (
            <a href={explorerUrl(order.settlement_txid, order.buy_network)!}
              target="_blank" rel="noopener noreferrer"
              className="inline-flex items-center gap-1.5 text-xs text-emerald-700 hover:text-emerald-900 underline">
              <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                <path d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6"/>
                <polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>
              </svg>
              View settlement on block explorer
            </a>
          )}
        </div>
      )}

      {order.status === 'risk_review' && (
        <div className="bg-orange-50 border border-orange-200 rounded-xl p-4 text-orange-800 text-sm">
          Your order is under compliance review. This is typically completed within 24 hours.
          Contact support if this persists.
        </div>
      )}

      {/* M11: Verifying payout — do NOT say completed yet */}
      {(order.status === 'settlement_pending' || order.status === 'payout_pending') && (
        <div className="bg-purple-50 border border-purple-200 rounded-xl p-4 space-y-1.5 text-purple-800">
          <div className="flex items-center gap-2 font-semibold text-sm">
            <div className="w-4 h-4 border-2 border-purple-300 border-t-purple-700 rounded-full animate-spin shrink-0" />
            Verifying payout
          </div>
          <p className="text-sm">We are confirming that your {order.buy_asset} reached the destination address. This usually takes 1–3 minutes.</p>
          <p className="text-xs text-purple-600">You don&apos;t need to do anything — do not send the payment again.</p>
        </div>
      )}

      {/* M6: Provider hold */}
      {order.status === 'provider_hold' && (
        <div className="bg-orange-50 border border-orange-200 rounded-xl p-4 text-orange-800 text-sm space-y-1.5">
          <p className="font-semibold">Transaction temporarily held</p>
          <p>Your transaction is undergoing an additional security check. Your funds are safe — this is usually resolved within a few hours.</p>
        </div>
      )}

      {/* M9: Amount mismatch */}
      {order.status === 'amount_mismatch' && (
        <div className="bg-red-50 border border-red-200 rounded-xl p-4 text-red-800 text-sm space-y-1.5">
          <p className="font-semibold">Payment amount issue</p>
          <p>The amount received on-chain differs from the expected amount. Your funds have been received and our team is reviewing this. Do not send another payment.</p>
          <p className="text-xs">Contact support with reference: <span className="font-mono font-semibold">{order.order_id.slice(0, 8)}</span></p>
        </div>
      )}

      {/* M12: Reconciliation required — customer-friendly wording */}
      {order.status === 'reconciliation_required' && (
        <div className="bg-orange-50 border border-orange-200 rounded-xl p-4 text-orange-800 text-sm space-y-1.5">
          <p className="font-semibold">We&apos;re verifying your transaction</p>
          <p>Your payment has been received. We are currently confirming the final payout with the liquidity provider. You don&apos;t need to send the payment again.</p>
          <p className="text-xs">Reference: <span className="font-mono font-semibold">{order.order_id.slice(0, 8)}</span></p>
        </div>
      )}

      {order.status === 'failed' && (
        <div className="bg-red-50 border border-red-200 rounded-xl p-4 text-red-800 text-sm">
          This order failed. If funds were sent, please contact support with order ID{' '}
          <span className="font-mono font-semibold">{order.order_id.slice(0, 8)}</span>.
        </div>
      )}

      {/* Details */}
      <div className="bg-paper border border-paper2 rounded-xl p-4 text-sm divide-y divide-paper2">
        <div className="flex justify-between py-1.5 col-span-2">
          <span className="text-muted">Order ID</span>
          <span className="font-mono text-xs text-ink">{order.order_id}</span>
        </div>
        <div className="flex justify-between py-1.5">
          <span className="text-muted">Rate</span>
          <span className="font-mono text-xs text-ink">
            1 {order.sell_asset} = {formatRate(
              parseFloat(order.sell_amount) > 0
                ? String(parseFloat(order.buy_amount) / parseFloat(order.sell_amount))
                : order.rate
            )} {order.buy_asset}
          </span>
        </div>
        <div className="flex justify-between py-1.5">
          <span className="text-muted">Fee</span>
          <span className="font-mono text-xs text-ink">{order.fee_amount} {order.sell_asset}</span>
        </div>
        <div className="flex justify-between py-1.5">
          <span className="text-muted">Confirmations</span>
          <span className="font-mono text-xs text-ink">
            {order.deposit_confirmations > 0 ? `${order.deposit_confirmations} confirmed` : '—'}
          </span>
        </div>
        {order.deposit_txid && (
          <TxRow label="Deposit TxID" txid={order.deposit_txid} network={order.sell_network} />
        )}
        {order.settlement_txid && (
          <TxRow label="Settlement TxID" txid={order.settlement_txid} network={order.buy_network} />
        )}
        {order.completed_at && (
          <div className="flex justify-between py-1.5">
            <span className="text-muted">Completed</span>
            <span className="font-mono text-xs text-ink">{new Date(order.completed_at).toLocaleString()}</span>
          </div>
        )}
        <div className="flex justify-between py-1.5">
          <span className="text-muted">Created</span>
          <span className="font-mono text-xs text-ink">{new Date(order.created_at).toLocaleString()}</span>
        </div>
        {order.idempotency_key && (
          <div className="flex justify-between py-1.5 items-center gap-2">
            <span className="text-muted shrink-0">Support ref</span>
            <div className="flex items-center gap-1.5 min-w-0">
              <span className="font-mono text-xs text-muted truncate">{order.idempotency_key}</span>
              <CopyButton value={order.idempotency_key} />
            </div>
          </div>
        )}
      </div>

      {/* Event history */}
      {(order.events?.length ?? 0) > 0 && (
        <div className="space-y-2">
          <p className="text-xs font-semibold text-muted uppercase tracking-wider">History</p>
          <div className="space-y-2">
            {(order.events ?? []).map((ev, i) => (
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

      {/* Cancel */}
      {order.status === 'awaiting_deposit' && (
        <button
          onClick={() => cancelOrder.mutate({ orderId: order.order_id, reason: 'Cancelled by customer' })}
          disabled={cancelOrder.isPending}
          className="w-full py-2.5 rounded-xl border border-red-200 text-red-600 text-sm font-medium hover:bg-red-50 transition-colors disabled:opacity-50"
        >
          {cancelOrder.isPending ? 'Cancelling…' : 'Cancel this order'}
        </button>
      )}

      {isActive && (
        <p className="text-xs text-muted text-center">
          This page auto-refreshes every 10 seconds while your order is active.
        </p>
      )}
    </div>
  )
}

// ── Page ──────────────────────────────────────────────────────────────────────
export default function OrderDetailPage({ params }: { params: { id: string } }) {
  const { id } = params
  const { data: order, isLoading } = useOrder(id)

  if (isLoading) {
    return (
      <div className="max-w-xl mx-auto px-4 py-6 space-y-4">
        <div className="h-8 bg-paper2 rounded-lg animate-pulse w-48" />
        <div className="h-32 bg-paper2 rounded-2xl animate-pulse" />
        <div className="h-48 bg-paper2 rounded-xl animate-pulse" />
      </div>
    )
  }

  if (!order) {
    return (
      <div className="max-w-xl mx-auto px-4 py-6 text-center space-y-4">
        <p className="text-muted">Order not found.</p>
        <Link href="/orders" className="text-sm text-gold hover:underline">← Back to orders</Link>
      </div>
    )
  }

  return (
    <div className="max-w-xl mx-auto px-4 py-6">
      <OrderDetail order={order} />
    </div>
  )
}
