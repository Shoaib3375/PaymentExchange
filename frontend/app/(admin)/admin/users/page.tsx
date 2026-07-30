'use client'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminUserApi } from '@/lib/api/admin'
import StatusStamp from '@/components/shared/StatusStamp'
import { TableRowSkeleton } from '@/components/shared/Skeleton'
import type { AdminUser } from '@/lib/types'

export default function AdminUsersPage() {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery({
    queryKey: ['admin-users'],
    queryFn: () => AdminUserApi.list().then((r) => r.data),
  })

  const action = (fn: (id: string) => Promise<unknown>, label: string) =>
    useMutation({
      mutationFn: fn,
      onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-users'] }); toast.success(`User ${label}`) },
      onError: () => toast.error(`Failed to ${label} user`),
    })

  // eslint-disable-next-line react-hooks/rules-of-hooks
  const suspend = action(AdminUserApi.suspend, 'suspended')
  // eslint-disable-next-line react-hooks/rules-of-hooks
  const ban = action(AdminUserApi.ban, 'banned')
  // eslint-disable-next-line react-hooks/rules-of-hooks
  const activate = action(AdminUserApi.activate, 'activated')

  const users: AdminUser[] = data?.data ?? data ?? []

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Users</h1>
        <p className="text-sm text-muted mt-0.5">{data?.meta?.total ?? users.length} total users</p>
      </div>

      <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
                <th className="font-medium px-5 py-3">User</th>
                <th className="font-medium px-5 py-3">Country</th>
                <th className="font-medium px-5 py-3">KYC</th>
                <th className="font-medium px-5 py-3">Status</th>
                <th className="font-medium px-5 py-3">Exchanges</th>
                <th className="font-medium px-5 py-3">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading ? Array.from({ length: 5 }).map((_, i) => <TableRowSkeleton key={i} cols={6} />) :
              users.length === 0 ? <tr><td colSpan={6} className="px-5 py-10 text-center text-sm text-muted">No users match.</td></tr> :
              users.map((u) => (
                <tr key={u.id} className="hover:bg-paper/50">
                  <td className="px-5 py-3">
                    <p className="font-medium">{u.name}</p>
                    <p className="text-xs text-muted font-mono">{u.email}</p>
                  </td>
                  <td className="px-5 py-3 text-muted">{u.country}</td>
                  <td className="px-5 py-3"><StatusStamp status={u.kyc_status} /></td>
                  <td className="px-5 py-3"><StatusStamp status={u.status} /></td>
                  <td className="px-5 py-3 font-mono">{u.exchange_count}</td>
                  <td className="px-5 py-3">
                    <div className="flex gap-2">
                      {u.status !== 'Active' && (
                        <button onClick={() => activate.mutate(String(u.id))} className="text-xs font-medium text-emerald hover:underline">Activate</button>
                      )}
                      {u.status === 'Active' && (
                        <button onClick={() => suspend.mutate(String(u.id))} className="text-xs font-medium text-gold hover:underline">Suspend</button>
                      )}
                      {u.status !== 'Banned' && (
                        <button onClick={() => ban.mutate(String(u.id))} className="text-xs font-medium text-brick hover:underline">Ban</button>
                      )}
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </>
  )
}
