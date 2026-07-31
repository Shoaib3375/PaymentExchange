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
  })

  const CARDS = stats ? [
    { label: 'Total Users', value: stats.total_users, color: '' },
    { label: 'Active Users', value: stats.active_users, color: 'text-emerald' },
    { label: 'Pending Exchanges', value: stats.pending_exchanges, color: 'text-gold' },
    { label: 'Pending KYC', value: stats.pending_kyc, color: 'text-brick' },
    { label: 'Open Tickets', value: stats.open_tickets, color: 'text-brick' },
    { label: 'Total Volume (USD)', value: `$${Number(stats.total_volume_usd).toLocaleString()}`, color: 'text-emerald' },
  ] : []

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Dashboard</h1>
        <p className="text-sm text-muted mt-0.5">Live platform overview.</p>
      </div>

      <div className="grid grid-cols-2 lg:grid-cols-3 gap-4">
        {isLoading
          ? Array.from({ length: 6 }).map((_, i) => <CardSkeleton key={i} />)
          : CARDS.map((c) => (
            <div key={c.label} className="bg-white border border-paper2 rounded-lg p-5">
              <p className="text-muted text-xs tracking-[0.1em] uppercase mb-2">{c.label}</p>
              <p className={`font-mono font-tab text-2xl font-medium ${c.color}`}>{c.value}</p>
            </div>
          ))}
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
            <Link href="/admin/exchanges" className="block text-center text-xs font-medium text-emerald hover:underline pt-2">Review pending exchanges →</Link>
          </div>
        ) : null}
      </div>
    </>
  )
}
