'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminPaymentMethodApi } from '@/lib/api/admin'
import StatusStamp from '@/components/shared/StatusStamp'
import { CardSkeleton } from '@/components/shared/Skeleton'
import type { PaymentMethod } from '@/lib/types'
import { createPortal } from 'react-dom'

const EMPTY = { name: '', currency: '', account: '', instructions: '', status: 'Active' }

export default function AdminPaymentsPage() {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery({
    queryKey: ['admin-payment-methods'],
    queryFn: () => AdminPaymentMethodApi.list().then((r) => r.data.data ?? r.data),
  })

  const [form, setForm] = useState<Record<string, string>>(EMPTY)
  const [editId, setEditId] = useState<string | null>(null)
  const [showForm, setShowForm] = useState(false)

  const methods: PaymentMethod[] = Array.isArray(data) ? data : []

  const save = useMutation({
    mutationFn: () => editId ? AdminPaymentMethodApi.update(editId, form) : AdminPaymentMethodApi.create(form),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-payment-methods'] })
      toast.success(editId ? 'Method updated' : 'Method created')
      closeModal()
    },
    onError: () => toast.error('Save failed'),
  })

  const destroy = useMutation({
    mutationFn: (id: string) => AdminPaymentMethodApi.destroy(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-payment-methods'] }); toast.success('Method deleted') },
    onError: () => toast.error('Delete failed'),
  })

  const toggleStatus = useMutation({
    mutationFn: (m: PaymentMethod) => AdminPaymentMethodApi.update(String(m.id), { ...m, status: m.status === 'Active' ? 'Disabled' : 'Active' }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-payment-methods'] }); toast.success('Status updated') },
    onError: () => toast.error('Update failed'),
  })

  const openEdit = (m: PaymentMethod) => {
    setForm({ name: m.name, currency: m.currency, account: m.account, instructions: m.instructions, status: m.status })
    setEditId(String(m.id))
    setShowForm(true)
  }

  const closeModal = () => {
    setShowForm(false)
    setEditId(null)
    setForm(EMPTY)
  }

  return (
    <>
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Payment Methods</h1>
          <p className="text-sm text-muted mt-0.5">Methods available to users during Buy / Sell.</p>
        </div>
        <button onClick={() => { setForm(EMPTY); setEditId(null); setShowForm(true) }}
          className="flex items-center gap-1.5 bg-ink text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors self-start">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M12 5v14M5 12h14"/></svg>
          Add Method
        </button>
      </div>

      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mt-4">
          {isLoading ? Array.from({ length: 4 }).map((_, i) => <CardSkeleton key={i} />) :
        methods.length === 0 ? <p className="text-sm text-muted">No payment methods configured.</p> :
        methods.map((m) => (
          <div key={m.id} className="bg-white border border-paper2 rounded-lg p-5">
            <div className="flex items-start justify-between mb-3">
              <div>
                <p className="font-display font-semibold">{m.name}</p>
                <p className="text-xs text-muted">{m.currency}</p>
              </div>
              <StatusStamp status={m.status} />
            </div>
            <p className="text-sm font-mono text-muted mb-2">{m.account}</p>
            <p className="text-xs text-muted mb-4">{m.instructions}</p>

            <div className="flex gap-2">
              <button onClick={() => openEdit(m)} className="flex-1 text-xs font-medium border border-ink/20 py-2 rounded-md hover:bg-paper transition-colors">Edit</button>
              <button onClick={() => toggleStatus.mutate(m)}
                className={`flex-1 text-xs font-medium border border-ink/20 py-2 rounded-md hover:bg-ink hover:text-white transition-colors`}>
                {m.status === 'Active' ? 'Disable' : 'Enable'}
              </button>
              <button onClick={() => { if (confirm(`Delete ${m.name}?`)) destroy.mutate(String(m.id)) }}
                className="flex-1 text-xs font-medium border border-brick/30 text-brick py-2 rounded-md hover:bg-brick hover:text-white transition-colors">Delete</button>
            </div>
          </div>
        ))}
      </div>

      {showForm && createPortal(
        <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
          <div className="bg-white rounded-lg w-full max-w-md max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between px-5 py-4 border-b border-paper2">
              <h3 className="font-display font-semibold">{editId ? 'Edit Payment Method' : 'Add Payment Method'}</h3>
              <button onClick={closeModal} className="w-8 h-8 rounded-md hover:bg-paper flex items-center justify-center">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M18 6L6 18M6 6l12 12"/></svg>
              </button>
            </div>
            <div className="p-5 space-y-3">
              <input type="text" placeholder="Method name" value={form.name} onChange={(e) => setForm(f => ({...f, name: e.target.value}))} className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
              <input type="text" placeholder="Currency (e.g. USD)" value={form.currency} onChange={(e) => setForm(f => ({...f, currency: e.target.value.toUpperCase()}))} className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono outline-none focus:border-gold uppercase" />
              <input type="text" placeholder="Account number / address" value={form.account} onChange={(e) => setForm(f => ({...f, account: e.target.value}))} className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono outline-none focus:border-gold" />
              <textarea rows={2} placeholder="Instructions for users" value={form.instructions} onChange={(e) => setForm(f => ({...f, instructions: e.target.value}))} className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold resize-none"></textarea>
            </div>
            <div className="px-5 pb-5 flex gap-2">
              <button onClick={closeModal} className="flex-1 border border-ink/20 text-sm font-medium py-2.5 rounded-md hover:bg-paper transition-colors">Cancel</button>
              <button onClick={() => save.mutate()} disabled={save.isPending} className="flex-1 bg-ink text-white text-sm font-medium py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
                {save.isPending ? 'Saving...' : 'Save Method'}
              </button>
            </div>
          </div>
        </div>,
        document.body
      )}
    </>
  )
}
