'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminRoleApi } from '@/lib/api/admin'
import type { Role, AdminMember } from '@/lib/types'

export default function AdminRolesPage() {
  const qc = useQueryClient()
  const { data: roles } = useQuery({ queryKey: ['admin-roles'], queryFn: () => AdminRoleApi.roles().then((r) => r.data.data ?? r.data) })
  const { data: admins, isLoading } = useQuery({ queryKey: ['admin-admins'], queryFn: () => AdminRoleApi.admins().then((r) => r.data.data ?? r.data) })

  const [showForm, setShowForm] = useState(false)
  const [name, setName] = useState('')
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [role, setRole] = useState('')

  const addAdmin = useMutation({
    mutationFn: () => AdminRoleApi.storeAdmin({ name, email, password, role }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-admins'] })
      toast.success('Admin added')
      setShowForm(false); setName(''); setEmail(''); setPassword(''); setRole('')
    },
    onError: () => toast.error('Failed to add admin'),
  })

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Roles & Admins</h1>
        <p className="text-sm text-muted mt-0.5">Manage admin access and permissions</p>
      </div>

      {/* Roles */}
      <div>
        <h2 className="font-display font-semibold mb-3">Roles</h2>
        <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
          {(roles as Role[] ?? []).map((r) => (
            <div key={r.name} className="bg-white border border-paper2 rounded-lg p-4">
              <p className="font-display font-semibold text-sm">{r.name}</p>
              <p className="text-xs text-muted mt-1">{r.permissions}</p>
            </div>
          ))}
        </div>
      </div>

      {/* Admins */}
      <div>
        <div className="flex items-center justify-between mb-3">
          <h2 className="font-display font-semibold">Admin members</h2>
          <button onClick={() => setShowForm((s) => !s)}
            className="bg-ink text-white text-sm font-medium px-4 py-2 rounded-md hover:bg-ink2 transition-colors">
            Add admin
          </button>
        </div>

        {showForm && (
          <div className="bg-white border border-paper2 rounded-lg p-5 max-w-md space-y-3 mb-4">
            {[['Full name', name, setName, 'text'], ['Email', email, setEmail, 'email'], ['Password', password, setPassword, 'password']].map(([label, val, setter, type]) => (
              <div key={label as string}>
                <label className="text-xs text-muted uppercase tracking-wide block mb-1">{label as string}</label>
                <input type={type as string} value={val as string} onChange={(e) => (setter as (v: string) => void)(e.target.value)}
                  className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
              </div>
            ))}
            <div>
              <label className="text-xs text-muted uppercase tracking-wide block mb-1">Role</label>
              <select value={role} onChange={(e) => setRole(e.target.value)}
                className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold bg-white">
                <option value="">Select role…</option>
                {(roles as Role[] ?? []).map((r) => <option key={r.name} value={r.name}>{r.name}</option>)}
              </select>
            </div>
            <div className="flex gap-2 pt-1">
              <button onClick={() => setShowForm(false)} className="flex-1 border border-paper2 text-sm py-2.5 rounded-md hover:bg-paper transition-colors">Cancel</button>
              <button onClick={() => addAdmin.mutate()} disabled={addAdmin.isPending}
                className="flex-1 bg-ink text-white text-sm py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
                {addAdmin.isPending ? 'Adding…' : 'Add admin'}
              </button>
            </div>
          </div>
        )}

        <div className="bg-white border border-paper2 rounded-lg divide-y divide-paper2">
          {isLoading ? <p className="p-6 text-sm text-muted">Loading…</p> :
          (admins as AdminMember[] ?? []).length === 0 ? <p className="p-6 text-sm text-muted">No admins.</p> :
          (admins as AdminMember[]).map((a) => (
            <div key={a.email} className="flex items-center justify-between p-4">
              <div>
                <p className="font-medium text-sm">{a.name}</p>
                <p className="text-xs text-muted font-mono">{a.email}</p>
              </div>
              <span className="stamp text-gold">{a.role}</span>
            </div>
          ))}
        </div>
      </div>
    </>
  )
}
