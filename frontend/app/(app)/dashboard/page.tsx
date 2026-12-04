'use client'
import Link from 'next/link'
import { useWallets, useExchangeRequests, useNotifications, useOrders } from '@/lib/hooks'
import { useAuthStore } from '@/lib/stores/authStore'
import { CardSkeleton, TableRowSkeleton } from '@/components/shared/Skeleton'
import StatusStamp from '@/components/shared/StatusStamp'
import type { ExchangeRequest, UserNotification, Wallet, Order } from '@/lib/types'
import { currencyCode } from '@/lib/types'
import { formatDecimalString, isPositiveDecimal } from '@/lib/format'

const MAX_BALANCE_ROWS = 4

export default function DashboardPage() {
  const user = useAuthStore((s) => s.user)
  const { data: wallets, isLoading: walletsLoading } = useWallets()
  const { data: exchanges } = useExchangeRequests()
  const { data: notifications } = useNotifications()
  const { data: orders } = useOrders()

  // Stable partition: wallets holding a balance first, API order otherwise.
  const walletList: Wallet[] = wallets ?? []
  const sortedWallets = [
    ...walletList.filter((w) => isPositiveDecimal(w.balance)),
    ...walletList.filter((w) => !isPositiveDecimal(w.balance)),
  ]
  const shownWallets = sortedWallets.slice(0, MAX_BALANCE_ROWS)
  const hiddenWallets = sortedWallets.length - shownWallets.length
  const pending = exchanges?.data?.filter((e: ExchangeRequest) => e.status === 'pending').length ?? 0
  const completed = exchanges?.data?.filter((e: ExchangeRequest) => e.status === 'completed').length ?? 0
  const recent = exchanges?.data?.slice(0, 4) ?? []
  const latestNotifs = notifications?.slice(0, 4) ?? []

  // New order stats
  const activeOrders = (orders as Order[] | undefined)?.filter(o => !['completed','failed','refunded','cancelled'].includes(o.status)) ?? []
  const completedOrders = (orders as Order[] | undefined)?.filter(o => o.status === 'completed') ?? []
  const awaitingDeposit = activeOrders.filter(o => o.status === 'awaiting_deposit')

  const hour = new Date().getHours()
  const greeting = hour < 12 ? 'Good morning' : hour < 17 ? 'Good afternoon' : 'Good evening'

  return (
    <>
      {/* Greeting */}
      <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">{greeting}, {user?.name?.split(' ')[0] ?? 'there'}</h1>
          <p className="text-sm text-muted mt-0.5">Here&apos;s the state of your accounts as of today.</p>
        </div>
        <div className="flex items-center gap-2 overflow-x-auto pb-1">
          {[
            { label: 'Buy', href: '/exchange', bg: 'bg-emerald text-white hover:bg-emerald/90' },
            { label: 'Sell', href: '/exchange', bg: 'bg-brick text-white hover:bg-brick/90' },
            { label: 'Exchange', href: '/exchange', bg: 'border border-ink/20 text-ink hover:bg-ink hover:text-white' },
            { label: 'Transactions', href: '/transactions', bg: 'border border-ink/20 text-ink hover:bg-ink hover:text-white' },
          ].map((b) => (
            <Link key={b.label} href={b.href} className={`shrink-0 text-sm font-medium px-4 py-2.5 rounded-md transition-colors ${b.bg}`}>{b.label}</Link>
          ))}
        </div>
      </div>

      {/* Stat cards */}
      <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4">
        {walletsLoading ? (
          Array.from({ length: 6 }).map((_, i) => <CardSkeleton key={i} />)
        ) : (
          <>
            <div className="xl:col-span-1 sm:col-span-2 bg-ink rounded-lg p-5 relative overflow-hidden">
              <div className="flex items-center justify-between mb-4">
                <p className="text-paper/60 text-xs tracking-[0.1em] uppercase">Wallet Balances</p>
              </div>
              {shownWallets.length === 0 ? (
                <p className="text-paper/60 text-sm">
                  No wallets yet. <Link href="/wallets" className="text-gold hover:underline">View wallets</Link>
                </p>
              ) : (
                <ul className="space-y-1.5">
                  {shownWallets.map((w: Wallet) => (
                    <li key={w.currency} className="flex items-baseline justify-between gap-3 text-paper">
                      <span className="text-sm text-paper/70">{w.currency}</span>
                      <span className="font-mono font-tab text-lg">{formatDecimalString(w.balance)}</span>
                    </li>
                  ))}
                </ul>
              )}
              {hiddenWallets > 0 && (
                <p className="mt-3 text-xs">
                  <Link href="/wallets" className="text-gold hover:underline">+{hiddenWallets} more</Link>
                </p>
              )}
            </div>
            <div className="bg-white border border-paper2 rounded-lg p-5">
              <p className="text-muted text-xs tracking-[0.1em] uppercase mb-3">Total Exchange</p>
              <p className="font-mono font-tab text-3xl font-medium">{exchanges?.meta?.total ?? exchanges?.data?.length ?? 0}</p>
              <p className="text-xs text-muted mt-2">Across all currency pairs</p>
            </div>
            <div className="bg-white border border-paper2 rounded-lg p-5">
              <p className="text-muted text-xs tracking-[0.1em] uppercase mb-3">Available Wallets</p>
              <p className="font-mono font-tab text-3xl font-medium">{wallets?.length ?? 0}</p>
              <p className="text-xs text-muted mt-2">{wallets?.map((w: Wallet) => w.currency).join(' · ')}</p>
            </div>
            <div className="bg-white border border-paper2 rounded-lg p-5">
              <p className="text-muted text-xs tracking-[0.1em] uppercase mb-3">Pending Exchange</p>
              <p className="font-mono font-tab text-3xl font-medium text-gold">{pending}</p>
              <p className="text-xs text-muted mt-2">Awaiting verification</p>
            </div>
            <div className="bg-white border border-paper2 rounded-lg p-5">
              <p className="text-muted text-xs tracking-[0.1em] uppercase mb-3">Completed Exchange</p>
              <p className="font-mono font-tab text-3xl font-medium text-emerald">{completed}</p>
              <p className="text-xs text-muted mt-2">All time</p>
            </div>
            <div className="bg-white border border-paper2 rounded-lg p-5">
              <p className="text-muted text-xs tracking-[0.1em] uppercase mb-3">KYC Status</p>
              <p className="font-mono font-tab text-3xl font-medium">{user?.kyc_status ?? '—'}</p>
              <p className="text-xs text-muted mt-2"><Link href="/kyc" className="text-emerald hover:underline">Manage documents</Link></p>
            </div>
          </>
        )}
      </div>

      {/* Exchange Platform Stats */}
      {(orders as Order[] | undefined) && (orders as Order[]).length > 0 && (
        <div className="space-y-3">
          <div className="flex items-center justify-between">
            <h2 className="font-display font-semibold text-ink">Exchange Orders</h2>
            <Link href="/orders" className="text-xs font-medium text-emerald hover:underline">View all orders</Link>
          </div>
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
            <div className="bg-yellow-50 border border-yellow-100 rounded-lg p-4">
              <p className="text-yellow-700 text-xs uppercase tracking-wider mb-1">Active Orders</p>
              <p className="text-2xl font-bold font-mono text-yellow-800">{activeOrders.length}</p>
              <p className="text-xs text-yellow-600 mt-1">{awaitingDeposit.length} awaiting deposit</p>
            </div>
            <div className="bg-emerald-50 border border-emerald-100 rounded-lg p-4">
              <p className="text-emerald-700 text-xs uppercase tracking-wider mb-1">Completed Orders</p>
              <p className="text-2xl font-bold font-mono text-emerald-800">{completedOrders.length}</p>
              <p className="text-xs text-emerald-600 mt-1">All time</p>
            </div>
            <div className="bg-white border border-paper2 rounded-lg p-4 flex flex-col justify-between">
              <p className="text-muted text-xs uppercase tracking-wider mb-1">New Exchange</p>
              <Link href="/exchange" className="mt-2 w-full py-2 bg-gold text-ink text-sm font-semibold rounded-lg text-center hover:opacity-90 transition-opacity block">
                Start Exchange →
              </Link>
            </div>
          </div>

          {/* Active swap banner — for in-progress states beyond awaiting_deposit */}
          {activeOrders.filter(o => o.status !== 'awaiting_deposit').slice(0, 1).map((o: Order) => {
            const statusLabel: Record<string, string> = {
              deposit_detected:           'Deposit detected — confirming on-chain',
              deposit_confirmed:          'Deposit confirmed — executing swap',
              risk_review:                'Order under compliance review',
              provider_execution_pending: 'Swap in progress with provider',
              provider_executed:          'Swap executed — settling funds',
              settlement_pending:         'Sending funds to your wallet',
              payout_pending:             'Verifying payout on-chain',
              payout_verified:            'Payout confirmed — completing',
              provider_hold:              'Order temporarily held by provider',
              reconciliation_required:    'Order under review',
              amount_mismatch:            'Payment amount issue — review needed',
            }
            return (
              <Link key={o.order_id} href={`/orders/${o.order_id}`}
                className="flex items-center gap-3 bg-blue-50 border border-blue-200 rounded-lg p-3.5 hover:border-blue-300 transition-colors">
                <div className="w-3 h-3 border-2 border-blue-300 border-t-blue-600 rounded-full animate-spin shrink-0" />
                <div className="flex-1 min-w-0">
                  <p className="text-sm font-medium text-blue-800">
                    {statusLabel[o.status] ?? 'Swap in progress'}
                  </p>
                  <p className="text-xs text-blue-600 font-mono mt-0.5">
                    {o.sell_amount} {o.sell_asset} → {o.buy_amount} {o.buy_asset}
                  </p>
                </div>
                <span className="text-xs font-medium text-blue-700 whitespace-nowrap shrink-0">
                  Track order →
                </span>
              </Link>
            )
          })}

          {/* Awaiting deposit reminders */}
          {awaitingDeposit.length > 0 && (
            <div className="space-y-2">
              {awaitingDeposit.slice(0,2).map((o: Order) => (
                <Link key={o.order_id} href={`/orders/${o.order_id}`} className="flex items-center gap-3 bg-yellow-50 border border-yellow-200 rounded-lg p-3 hover:border-yellow-300 transition-colors">
                  <div className="w-2 h-2 rounded-full bg-yellow-500 shrink-0 animate-pulse" />
                  <div className="flex-1 min-w-0">
                    <p className="text-sm font-medium text-yellow-800">
                      Awaiting deposit: <span className="font-mono">{o.sell_amount} {o.sell_asset}</span> → <span className="font-mono text-emerald-700">{o.buy_amount} {o.buy_asset}</span>
                    </p>
                    {o.deposit_instructions && (
                      <p className="text-xs text-yellow-600 truncate mt-0.5">Send to: {o.deposit_instructions.address.slice(0,20)}…</p>
                    )}
                  </div>
                  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="text-yellow-600 shrink-0"><path d="M9 18l6-6-6-6"/></svg>
                </Link>
              ))}
            </div>
          )}
        </div>
      )}

      {/* Recent activity */}
      <div className="grid grid-cols-1 lg:grid-cols-5 gap-4 pb-8">
        <div className="lg:col-span-3 bg-white border border-paper2 rounded-lg overflow-hidden">
          <div className="flex items-center justify-between p-5 pb-3">
            <h2 className="font-display font-semibold">Recent Transactions</h2>
            <Link href="/transactions" className="text-xs font-medium text-emerald hover:underline">View all</Link>
          </div>
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="text-left text-muted text-xs uppercase tracking-wide border-y border-paper2">
                  <th className="font-medium px-5 py-2.5">Pair</th>
                  <th className="font-medium px-5 py-2.5">Amount</th>
                  <th className="font-medium px-5 py-2.5">Status</th>
                  <th className="font-medium px-5 py-2.5">Date</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-paper2">
                {recent.length === 0 ? (
                  <tr><td colSpan={4} className="px-5 py-8 text-center text-sm text-muted">No transactions yet.</td></tr>
                ) : recent.map((ex: ExchangeRequest) => (
                  <tr key={ex.id}>
                    <td className="px-5 py-3 font-medium">{currencyCode(ex.from_currency)} → {currencyCode(ex.to_currency)}</td>
                    <td className="px-5 py-3 font-mono font-tab">{ex.amount}</td>
                    <td className="px-5 py-3"><StatusStamp status={ex.status} /></td>
                    <td className="px-5 py-3 text-muted font-mono text-xs">{new Date(ex.created_at).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}</td>
                  </tr>
                ))}
                {walletsLoading && <TableRowSkeleton cols={4} />}
              </tbody>
            </table>
          </div>
        </div>

        <div className="lg:col-span-2 bg-white border border-paper2 rounded-lg p-5">
          <h2 className="font-display font-semibold mb-4">Latest Notifications</h2>
          {latestNotifs.length === 0 ? (
            <p className="text-sm text-muted">No notifications.</p>
          ) : (
            <ul className="space-y-4">
              {latestNotifs.map((n: UserNotification) => (
                <li key={n.id} className="flex gap-3">
                  <span className="mt-0.5 w-7 h-7 shrink-0 rounded-full bg-emerald/10 text-emerald flex items-center justify-center">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2"><path d="M20 6L9 17l-5-5"/></svg>
                  </span>
                  <div>
                    <p className="text-sm">{n.data?.message}</p>
                    <p className="text-xs text-muted mt-0.5 font-mono">{new Date(n.created_at).toLocaleDateString()}</p>
                  </div>
                </li>
              ))}
            </ul>
          )}
        </div>
      </div>
    </>
  )
}
