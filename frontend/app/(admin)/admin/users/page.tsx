'use client'
import { useState, useMemo } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminUserApi } from '@/lib/api/admin'
import StatusStamp from '@/components/shared/StatusStamp'
import { TableRowSkeleton } from '@/components/shared/Skeleton'
import type { AdminUser } from '@/lib/types'

export default function AdminUsersPage() {
  const qc = useQueryClient()
  const [search, setSearch] = useState('')
  const [statusFilter, setStatusFilter] = useState('')
  const [drawer, setDrawer] = useState<AdminUser | null>(null)

  const { data, isLoading } = useQuery({
    queryKey: ['admin-users'],
    queryFn: () => AdminUserApi.list().then((r) => r.data),
  })

  const suspend = useMutation({ mutationFn: (id: string) => AdminUserApi.suspend(id), onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-users'] }); toast.success('User suspended') }, onError: () => toast.error('Failed') })
  const ban = useMutation({ mutationFn: (id: string) => AdminUserApi.ban(id), onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-users'] }); toast.success('User banned') }, onError: () => toast.error('Failed') })
  const activate = useMutation({ mutationFn: (id: string) => AdminUserApi.activate(id), onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-users'] }); toast.success('User activated') }, onError: () => toast.error('Failed') })

  const allUsers: AdminUser[] = data?.data ?? data ?? []
  const users = useMemo(() => allUsers.filter((u) => {
    const q = search.toLowerCase()
    return (!q || u.name.toLowerCase().includes(q) || u.email.toLowerCase().includes(q)) &&
      (!statusFilter || u.status === statusFilter)
  }), [allUsers, search, statusFilter])

  return (
    <>
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Users</h1>
          <p className="text-sm text-muted mt-0.5">{users.length} of {allUsers.length} users</p>
        </div>
      </div>

      <div className="bg-white border border-paper2 rounded-lg p-4 flex flex-col sm:flex-row gap-3">
        <div className="flex items-center gap-2 bg-paper rounded-md px-3 h-10 border border-paper2 focus-within:border-gold flex-1">
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="1.8"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
          <input value={search} onChange={(e) => setSearch(e.target.value)} type="text" placeholder="Search by name or email…" className="bg-transparent outline-none text-sm w-full placeholder:text-muted" />
        </div>
        <select value={statusFilter} onChange={(e) => setStatusFilter(e.target.value)} className="border border-paper2 rounded-md px-3 h-10 text-sm outline-none focus:border-gold bg-white">
          <option value="">All statuses</option>
          <option>Active</option><option>Suspended</option><option>Banned</option>
        </select>
      </div>

      <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm min-w-[820px]">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
                <th className="font-medium px-5 py-3">Name</th>
                <th className="font-medium px-5 py-3">Email</th>
                <th className="font-medium px-5 py-3">Country</th>
                <th className="font-medium px-5 py-3">KYC</th>
                <th className="font-medium px-5 py-3">Status</th>
                <th className="font-medium px-5 py-3">Exchanges</th>
                <th className="font-medium px-5 py-3 text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading ? Array.from({ length: 5 }).map((_, i) => <TableRowSkeleton key={i} cols={7} />) :
              users.length === 0 ? <tr><td colSpan={7} className="px-5 py-10 text-center text-sm text-muted">No users match.</td></tr> :
              users.map((u) => (
                <tr key={u.id} className="hover:bg-paper/50">
                  <td className="px-5 py-3 font-medium">{u.name}</td>
                  <td className="px-5 py-3 text-muted font-mono text-xs">{u.email}</td>
                  <td className="px-5 py-3 text-muted">{u.country}</td>
                  <td className="px-5 py-3"><StatusStamp status={u.kyc_status} /></td>
                  <td className="px-5 py-3"><StatusStamp status={u.status} /></td>
                  <td className="px-5 py-3 font-mono">{u.exchange_count}</td>
                  <td className="px-5 py-3 text-right whitespace-nowrap">
                    <button onClick={() => setDrawer(u)} className="text-xs font-medium text-ink hover:text-gold underline mr-2">View</button>
                    {u.status !== 'Banned' && u.status === 'Active' && (
                      <button onClick={() => suspend.mutate(String(u.id))} className="text-xs font-medium text-gold hover:underline mr-2">Suspend</button>
                    )}
                    {u.status !== 'Banned' && u.status !== 'Active' && (
                      <button onClick={() => activate.mutate(String(u.id))} className="text-xs font-medium text-emerald hover:underline mr-2">Activate</button>
                    )}
                    {u.status !== 'Banned' && (
                      <button onClick={() => ban.mutate(String(u.id))} className="text-xs font-medium text-brick hover:underline">Ban</button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>

      {/* Drawer */}
      {drawer && (
        <>
          <div className="fixed inset-0 bg-black/40 z-40" onClick={() => setDrawer(null)} />
          <aside className="fixed top-0 right-0 z-50 h-full w-full sm:w-[400px] bg-white overflow-y-auto">
            <div className="sticky top-0 bg-white border-b border-paper2 px-5 py-4 flex items-center justify-between">
              <p className="font-display font-semibold">User Details</p>
              <button onClick={() => setDrawer(null)} className="w-8 h-8 rounded-md hover:bg-paper flex items-center justify-center">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M18 6L6 18M6 6l12 12"/></svg>
              </button>
            </div>
            <div className="p-5 space-y-5">
              <div className="flex items-center gap-3">
                <div className="w-14 h-14 rounded-full bg-emerald text-white flex items-center justify-center font-display text-xl font-semibold">{drawer.name[0]}</div>
                <div><p className="font-display font-semibold">{drawer.name}</p><p className="text-xs text-muted">{drawer.email}</p></div>
              </div>
              <div className="grid grid-cols-2 gap-3 text-sm">
                <div className="bg-paper rounded-md p-3"><p className="text-[10px] text-muted uppercase tracking-wide">Country</p><p className="font-medium mt-0.5">{drawer.country}</p></div>
                <div className="bg-paper rounded-md p-3"><p className="text-[10px] text-muted uppercase tracking-wide">Exchanges</p><p className="font-mono mt-0.5">{drawer.exchange_count}</p></div>
                <div className="bg-paper rounded-md p-3"><p className="text-[10px] text-muted uppercase tracking-wide">KYC</p><div className="mt-0.5"><StatusStamp status={drawer.kyc_status} /></div></div>
                <div className="bg-paper rounded-md p-3"><p className="text-[10px] text-muted uppercase tracking-wide">Status</p><div className="mt-0.5"><StatusStamp status={drawer.status} /></div></div>
              </div>
              <div className="bg-ink rounded-md p-4">
                <p className="text-paper/50 text-[10px] uppercase tracking-wide mb-1">Balance (USD equiv.)</p>
                <p className="font-mono text-xl text-paper">${Number(drawer.total_balance_usd ?? 0).toLocaleString()}</p>
              </div>
              <div className="flex gap-2">
                {drawer.status !== 'Banned' && drawer.status === 'Active' && (
                  <button onClick={() => { suspend.mutate(String(drawer.id)); setDrawer(null) }} className="flex-1 border border-ink/20 text-sm font-medium py-2.5 rounded-md hover:bg-ink hover:text-white transition-colors">Suspend</button>
                )}
                {drawer.status !== 'Banned' && drawer.status !== 'Active' && (
                  <button onClick={() => { activate.mutate(String(drawer.id)); setDrawer(null) }} className="flex-1 border border-ink/20 text-sm font-medium py-2.5 rounded-md hover:bg-ink hover:text-white transition-colors">Activate</button>
                )}
                {drawer.status !== 'Banned' && (
                  <button onClick={() => { ban.mutate(String(drawer.id)); setDrawer(null) }} className="flex-1 border border-brick/40 text-brick text-sm font-medium py-2.5 rounded-md hover:bg-brick hover:text-white transition-colors">Ban</button>
                )}
              </div>
            </div>
          </aside>
        </>
      )}
    </>
  )
}
