'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminPaymentMethodApi } from '@/lib/api/admin'
import StatusStamp from '@/components/shared/StatusStamp'
import { CardSkeleton } from '@/components/shared/Skeleton'
import type { PaymentProvider } from '@/lib/types'
import { createPortal } from 'react-dom'

interface FormState {
  name: string
  code: string
  wallet_id: string
  rate_to_base: number
  instructions: string
  status: boolean
}

const EMPTY: FormState = { name: '', code: '', wallet_id: '', rate_to_base: 1, instructions: '', status: true }

export default function AdminProvidersPage() {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery({
    queryKey: ['admin-payment-methods'],
    queryFn: () => AdminPaymentMethodApi.list().then((r) => r.data.data ?? r.data),
  })

  const [form, setForm] = useState<FormState>(EMPTY)
  const [editId, setEditId] = useState<string | null>(null)
  const [showForm, setShowForm] = useState(false)

  const providers: PaymentProvider[] = Array.isArray(data) ? data : []

  const setField = (k: keyof FormState, v: string | number | boolean) => setForm(f => ({ ...f, [k]: v }))

  const save = useMutation({
    mutationFn: () => {
      const payload = {
        name: form.name,
        code: form.code,
        wallet_id: form.wallet_id,
        rate_to_base: form.rate_to_base,
        instructions: form.instructions,
        status: form.status,
      }
      return editId ? AdminPaymentMethodApi.update(editId, payload) : AdminPaymentMethodApi.create(payload)
    },
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-payment-methods'] })
      toast.success(editId ? 'Provider updated' : 'Provider created')
      closeModal()
    },
    onError: (err: any) => toast.error(err?.response?.data?.message ?? 'Save failed'),
  })

  const destroy = useMutation({
    mutationFn: (id: string) => AdminPaymentMethodApi.destroy(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-payment-methods'] }); toast.success('Provider disabled') },
    onError: () => toast.error('Delete failed'),
  })

  const toggleStatus = useMutation({
    mutationFn: (p: PaymentProvider) => AdminPaymentMethodApi.update(String(p.id), { status: !p.status }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-payment-methods'] }); toast.success('Status updated') },
    onError: () => toast.error('Update failed'),
  })

  const openEdit = (p: PaymentProvider) => {
    setForm({
      name: p.name,
      code: p.code,
      wallet_id: p.wallet_id,
      rate_to_base: p.rate_to_base,
      instructions: p.instructions,
      status: p.status,
    })
    setEditId(String(p.id))
    setShowForm(true)
  }

  const closeModal = () => {
    setShowForm(false)
    setForm(EMPTY)
    setEditId(null)
  }

  const inputCls = 'w-full bg-ink/20 border border-ink/40 rounded px-3 py-2 text-sm text-paper outline-none focus:border-gold focus:ring-1 focus:ring-gold/20 placeholder:text-paper/30'

  return (
    <>
      <div className="flex items-center justify-between mb-6">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Payment Providers</h1>
          <p className="text-sm text-muted mt-0.5">Manage payment providers and their conversion rates</p>
        </div>
        <button onClick={() => setShowForm(true)} className="bg-gold hover:bg-goldDark text-ink font-semibold text-sm px-4 py-2.5 rounded transition-colors">
          Add Provider
        </button>
      </div>

      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mb-8">
        {isLoading ? Array.from({ length: 3 }).map((_, i) => <CardSkeleton key={i} />) : (
          providers?.length === 0 ? <p className="text-sm text-muted">No payment providers configured yet.</p> :
          providers?.map((p: PaymentProvider) => (
            <div key={p.id} className="bg-white border border-paper2 rounded-lg p-5 hover:shadow-md transition-shadow">
              <div className="flex items-start justify-between mb-3">
                <div className="flex-1">
                  <h3 className="font-display font-semibold">{p.name}</h3>
                  <p className="text-xs text-muted font-mono mt-0.5">{p.code}</p>
                </div>
                <StatusStamp status={p.status ? 'active' : 'disabled'} />
              </div>

              <div className="space-y-2 mb-3 text-sm">
                <div>
                  <p className="text-xs text-muted uppercase tracking-wide">Rate to BDT</p>
                  <p className="font-mono font-semibold">1 USD = {p.rate_to_base} BDT</p>
                </div>
                <div>
                  <p className="text-xs text-muted uppercase tracking-wide">Wallet ID</p>
                  <p className="font-mono text-xs break-all">{p.wallet_id}</p>
                </div>
              </div>

              {p.instructions && (
                <p className="text-xs text-muted mb-3 leading-relaxed">{p.instructions}</p>
              )}

              <div className="flex gap-2 pt-3 border-t border-paper2">
                <button
                  onClick={() => openEdit(p)}
                  className="flex-1 text-xs font-medium text-gold hover:bg-gold/10 px-3 py-1.5 rounded transition-colors"
                >
                  Edit
                </button>
                <button
                  onClick={() => toggleStatus.mutate(p)}
                  disabled={toggleStatus.isPending}
                  className="flex-1 text-xs font-medium text-paper/60 hover:bg-ink/10 px-3 py-1.5 rounded transition-colors disabled:opacity-50"
                >
                  {p.status ? 'Disable' : 'Enable'}
                </button>
                <button
                  onClick={() => { if (confirm('Disable this provider?')) destroy.mutate(String(p.id)) }}
                  disabled={destroy.isPending}
                  className="flex-1 text-xs font-medium text-brick hover:bg-brick/10 px-3 py-1.5 rounded transition-colors disabled:opacity-50"
                >
                  Delete
                </button>
              </div>
            </div>
          ))
        )}
      </div>

      {showForm && createPortal(
        <div className="fixed inset-0 z-50 flex items-end sm:items-center justify-center bg-black/50 animate-[fadeIn_0.2s]">
          <div className="w-full sm:max-w-md bg-white rounded-t-lg sm:rounded-lg p-6 animate-[slideUp_0.3s_ease]">
            <div className="flex items-center justify-between mb-4">
              <h2 className="font-display text-lg font-semibold">{editId ? 'Edit Provider' : 'New Provider'}</h2>
              <button onClick={closeModal} className="text-paper/40 hover:text-paper transition-colors w-6 h-6 flex items-center justify-center">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M18 6L6 18M6 6l12 12" /></svg>
              </button>
            </div>

            <div className="space-y-3 mb-6 max-h-[60vh] overflow-y-auto">
              <div>
                <label className="text-xs font-semibold text-paper/60 uppercase tracking-wide">Provider Name</label>
                <input type="text" value={form.name} onChange={(e) => setField('name', e.target.value)} placeholder="e.g. PayPal" className={inputCls} />
              </div>

              <div>
                <label className="text-xs font-semibold text-paper/60 uppercase tracking-wide">Provider Code</label>
                <input type="text" value={form.code} onChange={(e) => setField('code', e.target.value)} placeholder="e.g. paypal" className={inputCls} disabled={!!editId} />
              </div>

              <div>
                <label className="text-xs font-semibold text-paper/60 uppercase tracking-wide">Wallet ID</label>
                <input type="text" value={form.wallet_id} onChange={(e) => setField('wallet_id', e.target.value)} placeholder="e.g. paypal-wallet-123" className={inputCls} />
              </div>

              <div>
                <label className="text-xs font-semibold text-paper/60 uppercase tracking-wide">Conversion Rate to BDT</label>
                <input type="number" step="0.01" value={form.rate_to_base} onChange={(e) => setField('rate_to_base', parseFloat(e.target.value))} placeholder="e.g. 98" className={inputCls} />
              </div>

              <div>
                <label className="text-xs font-semibold text-paper/60 uppercase tracking-wide">Instructions (optional)</label>
                <textarea value={form.instructions} onChange={(e) => setField('instructions', e.target.value)} placeholder="Payment instructions for users" className={`${inputCls} resize-none h-20`} />
              </div>

              <div className="flex items-center gap-3 pt-2">
                <input
                  type="checkbox"
                  checked={form.status}
                  onChange={(e) => setField('status', e.target.checked)}
                  id="status-check"
                  className="w-4 h-4 accent-gold cursor-pointer"
                />
                <label htmlFor="status-check" className="text-sm text-paper cursor-pointer">Active</label>
              </div>
            </div>

            <div className="flex gap-3 pt-4 border-t border-paper2">
              <button onClick={closeModal} className="flex-1 text-paper/60 font-medium text-sm px-4 py-2.5 rounded border border-paper2 hover:bg-ink/5 transition-colors">
                Cancel
              </button>
              <button
                onClick={() => save.mutate()}
                disabled={save.isPending || !form.name || !form.code || !form.wallet_id}
                className="flex-1 bg-gold text-ink font-semibold text-sm px-4 py-2.5 rounded hover:bg-goldDark transition-colors disabled:opacity-50 disabled:cursor-not-allowed flex items-center justify-center gap-2"
              >
                {save.isPending && <span className="animate-spin">⏳</span>}
                {editId ? 'Update' : 'Create'} Provider
              </button>
            </div>
          </div>
        </div>,
        document.body
      )}

      <style jsx>{`
        @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
        @keyframes slideUp { from { transform: translateY(100%); } to { transform: translateY(0); } }
      `}</style>
    </>
  )
}
