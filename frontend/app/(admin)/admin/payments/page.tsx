'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminPaymentMethodApi } from '@/lib/api/admin'
import StatusStamp from '@/components/shared/StatusStamp'
import { CardSkeleton } from '@/components/shared/Skeleton'
import type { PaymentMethod } from '@/lib/types'

const EMPTY = { name: '', currency: '', account: '', instructions: '', status: 'Active' }

export default function AdminPaymentsPage() {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery({
    queryKey: ['admin-payment-methods'],
    queryFn: () => AdminPaymentMethodApi.list().then((r) => r.data),
  })

  const [form, setForm] = useState<Record<string, string>>(EMPTY)
  const [editId, setEditId] = useState<string | null>(null)
  const [showForm, setShowForm] = useState(false)

  const methods: PaymentMethod[] = data?.data ?? data ?? []

  const save = useMutation({
    mutationFn: () => editId ? AdminPaymentMethodApi.update(editId, form) : AdminPaymentMethodApi.create(form),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-payment-methods'] })
      toast.success(editId ? 'Updated' : 'Created')
      setShowForm(false); setEditId(null); setForm(EMPTY)
    },
    onError: () => toast.error('Save failed'),
  })

  const destroy = useMutation({
    mutationFn: (id: string) => AdminPaymentMethodApi.destroy(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-payment-methods'] }); toast.success('Deleted') },
    onError: () => toast.error('Delete failed'),
  })

  const openEdit = (m: PaymentMethod) => {
    setForm({ name: m.name, currency: m.currency, account: m.account, instructions: m.instructions, status: m.status })
    setEditId(String(m.id)); setShowForm(true)
  }

  return (
    <>
      <div className="flex items-center justify-between">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Payment Methods</h1>
        </div>
        <button onClick={() => { setForm(EMPTY); setEditId(null); setShowForm((s) => !s) }}
          className="bg-ink text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors">
          Add method
        </button>
      </div>

      {showForm && (
        <div className="bg-white border border-paper2 rounded-lg p-6 max-w-lg space-y-3">
          <h3 className="font-display font-semibold">{editId ? 'Edit' : 'New'} payment method</h3>
          {[['Name', 'name'], ['Currency', 'currency'], ['Account / Address', 'account']].map(([label, k]) => (
            <div key={k}>
              <label className="text-xs text-muted uppercase tracking-wide block mb-1">{label}</label>
              <input type="text" value={form[k]} onChange={(e) => setForm((f) => ({ ...f, [k]: e.target.value }))}
                className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
            </div>
          ))}
          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1">Instructions</label>
            <textarea value={form.instructions} onChange={(e) => setForm((f) => ({ ...f, instructions: e.target.value }))} rows={2}
              className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold resize-none" />
          </div>
          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1">Status</label>
            <select value={form.status} onChange={(e) => setForm((f) => ({ ...f, status: e.target.value }))}
              className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold bg-white">
              <option value="Active">Active</option><option value="Disabled">Disabled</option>
            </select>
          </div>
          <div className="flex gap-2 pt-1">
            <button onClick={() => setShowForm(false)} className="flex-1 border border-paper2 text-sm py-2.5 rounded-md hover:bg-paper transition-colors">Cancel</button>
            <button onClick={() => save.mutate()} disabled={save.isPending}
              className="flex-1 bg-ink text-white text-sm py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
              {save.isPending ? 'Saving…' : 'Save'}
            </button>
          </div>
        </div>
      )}

      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
        {isLoading ? Array.from({ length: 4 }).map((_, i) => <CardSkeleton key={i} />) :
        methods.length === 0 ? <p className="text-sm text-muted">No payment methods.</p> :
        methods.map((m) => (
          <div key={m.id} className="bg-white border border-paper2 rounded-lg p-5">
            <div className="flex items-center justify-between mb-3">
              <h3 className="font-display font-semibold">{m.name}</h3>
              <StatusStamp status={m.status} />
            </div>
            <p className="text-xs text-muted mb-0.5">Currency: <span className="font-mono text-ink">{m.currency}</span></p>
            <p className="text-xs text-muted mb-0.5">Account: <span className="font-mono text-ink">{m.account}</span></p>
            <p className="text-xs text-muted mt-2 leading-relaxed">{m.instructions}</p>
            <div className="flex gap-3 mt-4">
              <button onClick={() => openEdit(m)} className="text-xs font-medium text-gold hover:underline">Edit</button>
              <button onClick={() => { if (confirm(`Delete ${m.name}?`)) destroy.mutate(String(m.id)) }}
                className="text-xs font-medium text-brick hover:underline">Delete</button>
            </div>
          </div>
        ))}
      </div>
    </>
  )
}
