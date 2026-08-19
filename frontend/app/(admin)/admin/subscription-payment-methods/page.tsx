'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminSubscriptionPaymentMethodApi } from '@/lib/api/admin'

interface SubscriptionPaymentMethod {
  id: number
  method_type: 'bkash' | 'nagad' | 'bank'
  method_name: string
  account_number: string
  account_label: string | null
  is_active: boolean
  created_at: string
  updated_at: string
}

export default function SubscriptionPaymentMethodsPage() {
  const qc = useQueryClient()
  const { data, isLoading, refetch } = useQuery({
    queryKey: ['admin-subscription-payment-methods'],
    queryFn: () => AdminSubscriptionPaymentMethodApi.list().then((r) => r.data.data ?? r.data),
  })

  const [showModal, setShowModal] = useState(false)
  const [editId, setEditId] = useState<number | null>(null)
  const [form, setForm] = useState<{
    method_type: 'bkash' | 'nagad' | 'bank'
    method_name: string
    account_number: string
    account_label: string
    is_active: boolean
  }>({
    method_type: 'bkash',
    method_name: '',
    account_number: '',
    account_label: '',
    is_active: true,
  })

  const methods = Array.isArray(data) ? data : []

  const resetForm = () => {
    setForm({ method_type: 'bkash', method_name: '', account_number: '', account_label: '', is_active: true } as const)
    setEditId(null)
  }

  const openModal = (method?: SubscriptionPaymentMethod) => {
    if (method) {
      setEditId(method.id)
      setForm({
        method_type: method.method_type,
        method_name: method.method_name,
        account_number: method.account_number,
        account_label: method.account_label || '',
        is_active: method.is_active,
      })
    } else {
      resetForm()
    }
    setShowModal(true)
  }

  const closeModal = () => {
    setShowModal(false)
    resetForm()
  }

  const save = useMutation({
    mutationFn: async () => {
      const payload = {
        ...form,
        account_label: form.account_label || undefined,
      }
      if (editId) {
        const { method_type, ...updatePayload } = payload
        return AdminSubscriptionPaymentMethodApi.update(String(editId), updatePayload)
      } else {
        return AdminSubscriptionPaymentMethodApi.create(payload)
      }
    },
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-subscription-payment-methods'] })
      toast.success(editId ? 'Payment method updated' : 'Payment method created')
      closeModal()
    },
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Save failed'),
  })

  const destroy = useMutation({
    mutationFn: (id: number) => AdminSubscriptionPaymentMethodApi.destroy(String(id)),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-subscription-payment-methods'] })
      toast.success('Payment method deleted')
    },
    onError: () => toast.error('Delete failed'),
  })

  const toggleStatus = (method: SubscriptionPaymentMethod) => {
    const update = useMutation({
      mutationFn: () =>
        AdminSubscriptionPaymentMethodApi.update(String(method.id), { is_active: !method.is_active }),
      onSuccess: () => {
        qc.invalidateQueries({ queryKey: ['admin-subscription-payment-methods'] })
        toast.success('Status updated')
      },
    })
    update.mutate()
  }

  return (
    <>
      <div className="flex items-center justify-between">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Subscription Payment Methods</h1>
          <p className="text-sm text-muted mt-0.5">Manage payment account details for subscription orders.</p>
        </div>
        <button
          onClick={() => openModal()}
          className="bg-emerald text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-emerald/90 transition-colors flex items-center gap-2"
        >
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
            <path d="M12 5v14M5 12h14" />
          </svg>
          Add Payment Method
        </button>
      </div>

      <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
        {isLoading ? (
          <div className="p-8 text-center text-sm text-muted">Loading payment methods…</div>
        ) : !methods.length ? (
          <div className="p-8 text-center">
            <p className="text-sm text-muted">No payment methods configured.</p>
            <button
              onClick={() => openModal()}
              className="mt-3 text-sm font-medium text-emerald hover:underline"
            >
              Add the first payment method →
            </button>
          </div>
        ) : (
          <table className="w-full text-sm">
            <thead className="bg-paper border-b border-paper2">
              <tr>
                <th className="text-left px-5 py-3 text-xs text-muted uppercase tracking-wide font-medium">Type</th>
                <th className="text-left px-5 py-3 text-xs text-muted uppercase tracking-wide font-medium">Name</th>
                <th className="text-left px-5 py-3 text-xs text-muted uppercase tracking-wide font-medium">Account</th>
                <th className="text-left px-5 py-3 text-xs text-muted uppercase tracking-wide font-medium">Status</th>
                <th className="text-left px-5 py-3 text-xs text-muted uppercase tracking-wide font-medium">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {methods.map((m: SubscriptionPaymentMethod) => (
                <tr key={m.id} className="hover:bg-paper/50">
                  <td className="px-5 py-3">
                    <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-ink/10 text-ink capitalize">
                      {m.method_type}
                    </span>
                  </td>
                  <td className="px-5 py-3 font-medium">{m.method_name}</td>
                  <td className="px-5 py-3 font-mono text-sm">
                    {m.account_number}
                    {m.account_label && <span className="text-muted"> {m.account_label}</span>}
                  </td>
                  <td className="px-5 py-3">
                    <button
                      onClick={() => toggleStatus(m)}
                      className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium transition-colors ${
                        m.is_active ? 'bg-emerald/15 text-emerald' : 'bg-muted/15 text-muted'
                      }`}
                    >
                      {m.is_active ? 'Active' : 'Inactive'}
                    </button>
                  </td>
                  <td className="px-5 py-3">
                    <div className="flex items-center gap-2">
                      <button
                        onClick={() => openModal(m)}
                        className="text-xs font-medium text-ink hover:underline"
                      >
                        Edit
                      </button>
                      <button
                        onClick={() => {
                          if (confirm('Delete this payment method?')) {
                            destroy.mutate(m.id)
                          }
                        }}
                        className="text-xs font-medium text-brick hover:underline"
                      >
                        Delete
                      </button>
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
      </div>

      {showModal && (
        <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4" onClick={(e) => e.target === e.currentTarget && closeModal()}>
          <div className="bg-white rounded-lg w-full max-w-md">
            <div className="flex items-center justify-between px-5 py-4 border-b border-paper2">
              <h2 className="font-display font-semibold">
                {editId ? 'Edit Payment Method' : 'Add Payment Method'}
              </h2>
              <button onClick={closeModal} className="w-8 h-8 rounded-md hover:bg-paper flex items-center justify-center">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8">
                  <path d="M18 6L6 18M6 6l12 12" />
                </svg>
              </button>
            </div>

            <div className="p-5 space-y-4">
              <div>
                <label className="block text-xs font-semibold mb-1">Payment Method Type *</label>
                <select
                  value={form.method_type}
                  onChange={(e) => setForm({ ...form, method_type: e.target.value as any })}
                  disabled={editId !== null}
                  className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold disabled:opacity-50 bg-white"
                >
                  <option value="bkash">bKash</option>
                  <option value="nagad">Nagad</option>
                  <option value="bank">Bank Transfer</option>
                </select>
                {editId && <p className="text-xs text-muted mt-1">Cannot change type after creation</p>}
              </div>

              <div>
                <label className="block text-xs font-semibold mb-1">Display Name *</label>
                <input
                  type="text"
                  value={form.method_name}
                  onChange={(e) => setForm({ ...form, method_name: e.target.value })}
                  placeholder="e.g. bKash Merchant"
                  className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold"
                />
              </div>

              <div>
                <label className="block text-xs font-semibold mb-1">Account Number/Details *</label>
                <input
                  type="text"
                  value={form.account_number}
                  onChange={(e) => setForm({ ...form, account_number: e.target.value })}
                  placeholder="e.g. 01890 000 214"
                  className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold"
                />
              </div>

              <div>
                <label className="block text-xs font-semibold mb-1">Account Label (Optional)</label>
                <input
                  type="text"
                  value={form.account_label}
                  onChange={(e) => setForm({ ...form, account_label: e.target.value })}
                  placeholder="e.g. (Merchant)"
                  className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold"
                />
              </div>

              <div className="flex items-center gap-3 p-3 bg-paper rounded-md">
                <input
                  type="checkbox"
                  id="is_active"
                  checked={form.is_active}
                  onChange={(e) => setForm({ ...form, is_active: e.target.checked })}
                  className="w-4 h-4 accent-emerald"
                />
                <label htmlFor="is_active" className="text-sm font-medium cursor-pointer">
                  Active (visible to users)
                </label>
              </div>
            </div>

            <div className="flex gap-2 px-5 py-4 border-t border-paper2">
              <button
                onClick={closeModal}
                className="flex-1 border border-ink/20 text-sm font-medium px-4 py-2.5 rounded-md hover:bg-paper transition-colors"
              >
                Cancel
              </button>
              <button
                onClick={() => save.mutate()}
                disabled={save.isPending || !form.method_name || !form.account_number}
                className="flex-1 bg-emerald text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-emerald/90 transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
              >
                {save.isPending ? 'Saving…' : editId ? 'Update' : 'Create'}
              </button>
            </div>
          </div>
        </div>
      )}
    </>
  )
}
