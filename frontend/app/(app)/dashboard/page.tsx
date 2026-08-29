'use client'
import Link from 'next/link'
import { useWallets, useExchangeRequests, useNotifications } from '@/lib/hooks'
import { useAuthStore } from '@/lib/stores/authStore'
import { CardSkeleton, TableRowSkeleton } from '@/components/shared/Skeleton'
import StatusStamp from '@/components/shared/StatusStamp'
import type { ExchangeRequest, UserNotification, Wallet } from '@/lib/types'
import { currencyCode } from '@/lib/types'

function BalanceDigits({ value }: { value: string }) {
  return (
    <div className="flex flex-wrap gap-1" aria-label={`${value} dollars`}>
      {value.split('').map((ch, i) => (
        <span key={i} className={`digit ${ch === '.' || ch === ',' ? 'punct' : ''}`}>{ch}</span>
      ))}
    </div>
  )
}

export default function DashboardPage() {
  const user = useAuthStore((s) => s.user)
  const { data: wallets, isLoading: walletsLoading } = useWallets()
  const { data: exchanges } = useExchangeRequests()
  const { data: notifications } = useNotifications()

  const totalUsd = wallets?.reduce((sum: number, w: Wallet) => sum + parseFloat(w.balance || '0'), 0) ?? 0
  const balanceStr = totalUsd.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
  const pending = exchanges?.data?.filter((e: ExchangeRequest) => e.status === 'Pending').length ?? 0
  const completed = exchanges?.data?.filter((e: ExchangeRequest) => e.status === 'Completed').length ?? 0
  const recent = exchanges?.data?.slice(0, 4) ?? []
  const latestNotifs = notifications?.slice(0, 4) ?? []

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
                <p className="text-paper/60 text-xs tracking-[0.1em] uppercase">Total Wallet Balance</p>
                <span className="stamp text-gold">USD equiv.</span>
              </div>
              <BalanceDigits value={balanceStr} />
              <p className="mt-3 text-emerald text-sm font-mono">▲ 3.2% <span className="text-paper/50">this month</span></p>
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
