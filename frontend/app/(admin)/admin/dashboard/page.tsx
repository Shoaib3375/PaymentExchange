'use client'
import { useQuery } from '@tanstack/react-query'
import { AdminDashboardApi } from '@/lib/api/admin'
import { CardSkeleton } from '@/components/shared/Skeleton'
import type { AdminStats } from '@/lib/types'

export default function AdminDashboardPage() {
  const { data: stats, isLoading } = useQuery<AdminStats>({
    queryKey: ['admin-stats'],
    queryFn: () => AdminDashboardApi.stats().then((r) => r.data.data ?? r.data),
  })

  const CARDS = stats ? [
    { label: 'Total Users', value: stats.total_users, color: 'text-ink' },
    { label: 'Active Users', value: stats.active_users, color: 'text-emerald' },
    { label: 'Pending Exchanges', value: stats.pending_exchanges, color: 'text-gold' },
    { label: 'Pending KYC', value: stats.pending_kyc, color: 'text-gold' },
    { label: 'Open Tickets', value: stats.open_tickets, color: 'text-brick' },
    { label: 'Total Volume (USD)', value: `$${Number(stats.total_volume_usd).toLocaleString()}`, color: 'text-emerald' },
  ] : []

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Admin Dashboard</h1>
        <p className="text-sm text-muted mt-0.5">Platform overview</p>
      </div>
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
        {isLoading ? Array.from({ length: 6 }).map((_, i) => <CardSkeleton key={i} />) :
        CARDS.map((c) => (
          <div key={c.label} className="bg-white border border-paper2 rounded-lg p-5">
            <p className="text-muted text-xs tracking-[0.1em] uppercase mb-3">{c.label}</p>
            <p className={`font-mono font-tab text-3xl font-medium ${c.color}`}>{c.value}</p>
          </div>
        ))}
      </div>
    </>
  )
}
