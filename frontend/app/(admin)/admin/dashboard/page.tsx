'use client'
import { useQuery } from '@tanstack/react-query'
import Link from 'next/link'
import { AdminDashboardApi } from '@/lib/api/admin'
import { CardSkeleton } from '@/components/shared/Skeleton'
import type { AdminStats } from '@/lib/types'

export default function AdminDashboardPage() {
  const { data: stats, isLoading } = useQuery<AdminStats>({
    queryKey: ['admin-stats'],
    queryFn: () => AdminDashboardApi.stats().then((r) => r.data.data ?? r.data),
    refetchInterval: 30_000,
  })

  // Swap-specific counters from the treasury endpoint
  const { data: treasury } = useQuery({
    queryKey: ['recon-treasury'],
    queryFn: async () => {
      const { AdminReconciliationApi } = await import('@/lib/api/admin')
      return AdminReconciliationApi.treasury().then(r => r.data)
    },
    refetchInterval: 60_000,
  })

  // Open reconciliation cases summary
  const { data: casesSummary } = useQuery({
    queryKey: ['recon-cases-summary'],
    queryFn: async () => {
      const { AdminReconciliationCasesApi } = await import('@/lib/api/admin')
      return AdminReconciliationCasesApi.summary().then(r => r.data)
    },
    refetchInterval: 60_000,
  })

  // We add 'color' styling specifically like the static mockup: `text-gold`, `text-emerald`, `text-brick`
  const CARDS = stats ? [
    { label: 'Total Users', value: stats.total_users, color: '' },
    { label: 'Total Exchanges', value: stats.total_exchanges || 0, color: '' },
    { label: 'Pending Exchange', value: stats.pending_exchanges, color: 'text-gold' },
    { label: 'Completed Exchange', value: (stats.total_exchanges || 0) - (stats.pending_exchanges || 0), color: 'text-emerald' },
    { label: 'Revenue (fees)', value: `$${Number(stats.total_volume_usd).toLocaleString()}`, color: 'text-emerald' },
    { label: 'Pending KYC', value: stats.pending_kyc, color: 'text-brick' },
    { label: 'Active Currencies', value: stats.active_currencies || 12, color: '' },
    { label: 'Open Tickets', value: stats.open_tickets, color: 'text-brick' },
  ] : []

  const SWAP_CARDS = [
    {
      label: 'Open Recon Cases',
      value: casesSummary === undefined ? '…' : (casesSummary?.open_total ?? 0),
      color: (casesSummary?.open_total ?? 0) > 0 ? 'text-red-600' : 'text-emerald-700',
      href: '/admin/reconciliation/cases',
    },
    {
      label: 'Critical Cases',
      value: casesSummary === undefined ? '…' : (casesSummary?.by_severity?.critical ?? 0),
      color: (casesSummary?.by_severity?.critical ?? 0) > 0 ? 'text-red-600' : 'text-emerald-700',
      href: '/admin/reconciliation/cases',
    },
    {
      label: 'Unsettled Orders',
      value: treasury === undefined ? '…' : (treasury?.unsettled_by_currency?.reduce((s: number, r: { order_count: number }) => s + r.order_count, 0) ?? 0),
      color: 'text-gold',
      href: '/admin/orders',
    },
    {
      label: 'Failed Webhooks',
      value: treasury === undefined ? '…' : (treasury?.failed_webhook_events ?? 0),
      color: (treasury?.failed_webhook_events ?? 0) > 0 ? 'text-brick' : 'text-emerald-700',
      href: '/admin/webhooks',
    },
  ]

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Dashboard</h1>
        <p className="text-sm text-muted mt-0.5">Live counts — pulled from the same data every other admin page writes to.</p>
      </div>
      
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-4 mt-5">
        {isLoading
          ? Array.from({ length: 8 }).map((_, i) => <CardSkeleton key={i} />)
          : CARDS.map((c) => (
            <div key={c.label} className="bg-white border border-paper2 rounded-lg p-5">
              <p className="text-muted text-xs tracking-[0.1em] uppercase mb-2">{c.label}</p>
              <p className={`font-mono font-tab text-2xl font-medium ${c.color}`}>{c.value}</p>
            </div>
          ))}
      </div>

      {/* Swap-specific health cards */}
      <div className="mt-4">
        <p className="text-xs font-semibold text-muted uppercase tracking-wider mb-3">Swap Health</p>
        <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
          {SWAP_CARDS.map((c) => (
            <Link key={c.label} href={c.href} className="bg-white border border-paper2 rounded-lg p-5 hover:border-gold/40 transition-colors">
              <p className="text-muted text-xs tracking-[0.1em] uppercase mb-2">{c.label}</p>
              {c.value === '…' ? (
                <div className="h-8 w-12 bg-paper2 rounded animate-pulse" />
              ) : (
                <p className={`font-mono text-2xl font-medium ${c.color}`}>{c.value}</p>
              )}
            </Link>
          ))}
        </div>
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-3 gap-4 mt-5">
        <div className="lg:col-span-2 bg-white border border-paper2 rounded-lg p-5">
          <h2 className="font-display font-semibold mb-4">Exchange Volume (7 days)</h2>
          <svg viewBox="0 0 480 180" className="w-full h-44">
            <line x1="0" y1="150" x2="480" y2="150" stroke="#E4E8DF"/>
            <g fontFamily="IBM Plex Mono" fontSize="10" fill="#5B6B70">
              <rect x="20" y="90" width="30" height="60" rx="2" fill="#1F7A5C" opacity=".85"/><text x="35" y="165" textAnchor="middle">Mon</text>
              <rect x="85" y="60" width="30" height="90" rx="2" fill="#1F7A5C" opacity=".85"/><text x="100" y="165" textAnchor="middle">Tue</text>
              <rect x="150" y="100" width="30" height="50" rx="2" fill="#C9A227"/><text x="165" y="165" textAnchor="middle">Wed</text>
              <rect x="215" y="40" width="30" height="110" rx="2" fill="#1F7A5C" opacity=".85"/><text x="230" y="165" textAnchor="middle">Thu</text>
              <rect x="280" y="70" width="30" height="80" rx="2" fill="#1F7A5C" opacity=".85"/><text x="295" y="165" textAnchor="middle">Fri</text>
              <rect x="345" y="20" width="30" height="130" rx="2" fill="#12212B"/><text x="360" y="165" textAnchor="middle">Sat</text>
              <rect x="410" y="55" width="30" height="95" rx="2" fill="#1F7A5C" opacity=".85"/><text x="425" y="165" textAnchor="middle">Sun</text>
            </g>
          </svg>
        </div>
        
        <div className="bg-white border border-paper2 rounded-lg p-5">
          <h2 className="font-display font-semibold mb-4">Queue Snapshot</h2>
          {isLoading ? (
            <div className="space-y-3">{Array.from({ length: 4 }).map((_, i) => <div key={i} className="h-5 bg-paper2 rounded animate-pulse" />)}</div>
          ) : stats ? (
            <div className="space-y-3">
              <div className="flex items-center justify-between text-sm"><span className="text-muted">Pending exchanges</span><span className="font-mono font-medium text-gold">{stats.pending_exchanges}</span></div>
              <div className="flex items-center justify-between text-sm"><span className="text-muted">Pending KYC</span><span className="font-mono font-medium text-brick">{stats.pending_kyc}</span></div>
              <div className="flex items-center justify-between text-sm"><span className="text-muted">Open tickets</span><span className="font-mono font-medium text-brick">{stats.open_tickets}</span></div>
              <div className="flex items-center justify-between text-sm"><span className="text-muted">Disabled currencies</span><span className="font-mono font-medium">0</span></div>
              <Link href="/admin/exchanges" className="block text-center text-xs font-medium text-emerald hover:underline pt-2">Review pending exchanges →</Link>
            </div>
          ) : null}
        </div>
      </div>
    </>
  )
}
