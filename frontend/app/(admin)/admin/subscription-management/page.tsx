'use client'
import { useState, useEffect } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminSubscriptionPaymentMethodApi } from '@/lib/api/admin'
import { AdminSettingApi } from '@/lib/api/admin'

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

interface SubscriptionSettings {
  usd_to_bdt_rate: number
}

export default function SubscriptionManagementPage() {
  const qc = useQueryClient()
  const [tab, setTab] = useState<'overview' | 'payment-methods' | 'conversion-rate'>('overview')

  // Payment Methods
  const { data: paymentMethodsData, isLoading: methodsLoading, refetch: refetchMethods } = useQuery({
    queryKey: ['admin-subscription-payment-methods'],
    queryFn: () => AdminSubscriptionPaymentMethodApi.list().then((r) => r.data.data ?? r.data),
  })

  // Settings
  const { data: settingsData, isLoading: settingsLoading } = useQuery({
    queryKey: ['admin-settings'],
    queryFn: () => AdminSettingApi.list().then((r) => r.data.data ?? r.data),
  })

  const paymentMethods = Array.isArray(paymentMethodsData) ? paymentMethodsData : []
  const settings = (settingsData as any) || {}

  // Modals
  const [showPaymentMethodModal, setShowPaymentMethodModal] = useState(false)
  const [editPaymentMethodId, setEditPaymentMethodId] = useState<number | null>(null)
  const [paymentMethodForm, setPaymentMethodForm] = useState<{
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

  const [conversionRateForm, setConversionRateForm] = useState({
    usd_to_bdt_rate: settings?.usd_to_bdt_rate,
  })

  useEffect(() => {
    setConversionRateForm({
      usd_to_bdt_rate: settings?.usd_to_bdt_rate,
    })
  }, [settings])

  // Payment Method Mutations
  const savePaymentMethod = useMutation({
    mutationFn: async () => {
      const payload = {
        ...paymentMethodForm,
        account_label: paymentMethodForm.account_label || undefined,
      }
      if (editPaymentMethodId) {
        const { method_type, ...updatePayload } = payload
        return AdminSubscriptionPaymentMethodApi.update(String(editPaymentMethodId), updatePayload)
      } else {
        return AdminSubscriptionPaymentMethodApi.create(payload)
      }
    },
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-subscription-payment-methods'] })
      toast.success(editPaymentMethodId ? 'Payment method updated' : 'Payment method created')
      closePaymentMethodModal()
    },
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Save failed'),
  })

  const deletePaymentMethod = useMutation({
    mutationFn: (id: number) => AdminSubscriptionPaymentMethodApi.destroy(String(id)),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-subscription-payment-methods'] })
      toast.success('Payment method deleted')
    },
    onError: () => toast.error('Delete failed'),
  })

  const togglePaymentMethodStatus = useMutation({
    mutationFn: (method: SubscriptionPaymentMethod) =>
      AdminSubscriptionPaymentMethodApi.update(String(method.id), { is_active: !method.is_active }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-subscription-payment-methods'] })
      toast.success('Status updated')
    },
  })

  // Conversion Rate Mutation
  const saveConversionRate = useMutation({
    mutationFn: () => AdminSettingApi.update(conversionRateForm),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-settings'] })
      toast.success('Conversion rate updated')
    },
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Update failed'),
  })

  // Payment Method Modal Functions
  const resetPaymentMethodForm = () => {
    setPaymentMethodForm({
      method_type: 'bkash',
      method_name: '',
      account_number: '',
      account_label: '',
      is_active: true,
    })
    setEditPaymentMethodId(null)
  }

  const openPaymentMethodModal = (method?: SubscriptionPaymentMethod) => {
    if (method) {
      setEditPaymentMethodId(method.id)
      setPaymentMethodForm({
        method_type: method.method_type,
        method_name: method.method_name,
        account_number: method.account_number,
        account_label: method.account_label || '',
        is_active: method.is_active,
      })
    } else {
      resetPaymentMethodForm()
    }
    setShowPaymentMethodModal(true)
  }

  const closePaymentMethodModal = () => {
    setShowPaymentMethodModal(false)
    resetPaymentMethodForm()
  }

  return (
    <>
      <div className="flex items-center justify-between mb-6">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Subscription Management</h1>
          <p className="text-sm text-muted mt-0.5">Manage payment methods, conversion rates, and subscription settings.</p>
        </div>
      </div>

      {/* Tabs */}
      <div className="flex gap-1 bg-white border border-paper2 rounded-md p-1 mb-6 w-fit">
        <button
          onClick={() => setTab('overview')}
          className={`px-4 py-1.5 rounded text-sm font-medium transition-colors ${
            tab === 'overview' ? 'bg-ink text-white' : 'text-muted hover:text-ink'
          }`}
        >
          Overview
        </button>
        <button
          onClick={() => setTab('payment-methods')}
          className={`px-4 py-1.5 rounded text-sm font-medium transition-colors ${
            tab === 'payment-methods' ? 'bg-ink text-white' : 'text-muted hover:text-ink'
          }`}
        >
          Payment Methods
        </button>
        <button
          onClick={() => setTab('conversion-rate')}
          className={`px-4 py-1.5 rounded text-sm font-medium transition-colors ${
            tab === 'conversion-rate' ? 'bg-ink text-white' : 'text-muted hover:text-ink'
          }`}
        >
          Conversion Rate
        </button>
      </div>

      {/* Overview Tab */}
      {tab === 'overview' && (
        <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
          {/* Payment Methods Card */}
          <div className="bg-white border border-paper2 rounded-lg p-6">
            <div className="flex items-center gap-3 mb-4">
              <div className="w-10 h-10 rounded-lg bg-emerald/15 flex items-center justify-center">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#059669" strokeWidth="2">
                  <rect x="2" y="5" width="20" height="14" rx="2" />
                  <line x1="2" y1="10" x2="22" y2="10" />
                </svg>
              </div>
              <div>
                <h3 className="font-semibold">Payment Methods</h3>
                <p className="text-xs text-muted">Manage payment channels</p>
              </div>
            </div>
            <div className="space-y-2">
              {paymentMethods.map((m: SubscriptionPaymentMethod) => (
                <div key={m.id} className="flex items-center justify-between p-2 bg-paper rounded">
                  <div>
                    <p className="text-sm font-medium capitalize">{m.method_type}</p>
                    <p className="text-xs text-muted">{m.method_name}</p>
                  </div>
                  <span className={`text-xs font-medium px-2 py-1 rounded ${m.is_active ? 'bg-emerald/15 text-emerald' : 'bg-muted/15 text-muted'}`}>
                    {m.is_active ? 'Active' : 'Inactive'}
                  </span>
                </div>
              ))}
            </div>
            <button
              onClick={() => setTab('payment-methods')}
              className="mt-4 w-full text-sm font-medium text-emerald hover:underline"
            >
              Manage All →
            </button>
          </div>

          {/* Conversion Rate Card */}
          <div className="bg-white border border-paper2 rounded-lg p-6">
            <div className="flex items-center gap-3 mb-4">
              <div className="w-10 h-10 rounded-lg bg-gold/15 flex items-center justify-center">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#D97706" strokeWidth="2">
                  <path d="M8 7h12M8 7a2 2 0 100-4 2 2 0 000 4zM8 7v10a2 2 0 002 2h8a2 2 0 002-2V7M4 21h16" />
                </svg>
              </div>
              <div>
                <h3 className="font-semibold">USD to BDT Rate</h3>
                <p className="text-xs text-muted">For subscription conversions</p>
              </div>
            </div>
            <div className="bg-paper rounded-lg p-4 mb-4">
              <p className="text-xs text-muted mb-1">Current Rate</p>
              <p className="text-2xl font-mono font-bold">
                1 USD = <span className="text-gold">৳{(settings?.usd_to_bdt_rate || 0).toFixed(2)}</span>
              </p>
            </div>
            <button
              onClick={() => setTab('conversion-rate')}
              className="w-full text-sm font-medium text-gold hover:underline"
            >
              Update Rate →
            </button>
          </div>
        </div>
      )}

      {/* Payment Methods Tab */}
      {tab === 'payment-methods' && (
        <div>
          <div className="mb-6 flex items-center justify-between">
            <div>
              <h2 className="font-display font-semibold">Payment Methods</h2>
              <p className="text-sm text-muted mt-0.5">Configure payment channels for subscription orders</p>
            </div>
            <button
              onClick={() => openPaymentMethodModal()}
              className="bg-emerald text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-emerald/90 transition-colors flex items-center gap-2"
            >
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                <path d="M12 5v14M5 12h14" />
              </svg>
              Add Payment Method
            </button>
          </div>

          <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
            {methodsLoading ? (
              <div className="p-8 text-center text-sm text-muted">Loading payment methods…</div>
            ) : !paymentMethods.length ? (
              <div className="p-8 text-center">
                <p className="text-sm text-muted">No payment methods configured.</p>
                <button
                  onClick={() => openPaymentMethodModal()}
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
                  {paymentMethods.map((m: SubscriptionPaymentMethod) => (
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
                          onClick={() => togglePaymentMethodStatus.mutate(m)}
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
                            onClick={() => openPaymentMethodModal(m)}
                            className="text-xs font-medium text-ink hover:underline"
                          >
                            Edit
                          </button>
                          <button
                            onClick={() => {
                              if (confirm('Delete this payment method?')) {
                                deletePaymentMethod.mutate(m.id)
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
        </div>
      )}

      {/* Conversion Rate Tab */}
      {tab === 'conversion-rate' && (
        <div>
          <h2 className="font-display font-semibold mb-4">USD to BDT Conversion Rate</h2>
          <div className="bg-white border border-paper2 rounded-lg p-6 max-w-md">
            <div className="mb-4 p-4 bg-paper rounded-lg">
              <p className="text-xs text-muted uppercase tracking-wide mb-1">Current Rate</p>
              <p className="text-3xl font-mono font-bold">
                ৳{conversionRateForm.usd_to_bdt_rate.toFixed(2)}
              </p>
              <p className="text-xs text-muted mt-2">per 1 USD</p>
            </div>

            <div className="mb-4">
              <label className="block text-xs font-semibold mb-2">New Rate</label>
              <div className="flex gap-2">
                <div className="flex-1 flex items-center gap-2">
                  <span className="text-sm font-medium">1 USD =</span>
                  <input
                    type="number"
                    step="0.01"
                    min="0"
                    value={conversionRateForm.usd_to_bdt_rate}
                    onChange={(e) =>
                      setConversionRateForm({
                        ...conversionRateForm,
                        usd_to_bdt_rate: parseFloat(e.target.value) || 0,
                      })
                    }
                    className="flex-1 border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold font-mono"
                  />
                  <span className="text-sm font-medium">৳</span>
                </div>
              </div>
              <p className="text-xs text-muted mt-2">
                This rate will be used to convert subscription prices from USD to BDT.
              </p>
            </div>

            <div className="p-3 bg-gold/10 border border-gold/30 rounded-lg mb-6">
              <p className="text-xs font-medium text-gold">
                <strong>Example:</strong> If a subscription costs $10 USD, users will see ৳
                {(10 * conversionRateForm.usd_to_bdt_rate).toLocaleString(undefined, { maximumFractionDigits: 0 })}
              </p>
            </div>

            <div className="flex gap-2">
              <button
                onClick={() =>
                  setConversionRateForm({
                    usd_to_bdt_rate: settings?.usd_to_bdt_rate,
                  })
                }
                className="flex-1 border border-ink/20 text-sm font-medium px-4 py-2.5 rounded-md hover:bg-paper transition-colors"
              >
                Cancel
              </button>
              <button
                onClick={() => saveConversionRate.mutate()}
                disabled={saveConversionRate.isPending}
                className="flex-1 bg-gold text-ink text-sm font-medium px-4 py-2.5 rounded-md hover:bg-gold/90 transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
              >
                {saveConversionRate.isPending ? 'Saving…' : 'Save Rate'}
              </button>
            </div>
          </div>
        </div>
      )}

      {/* Payment Method Modal */}
      {showPaymentMethodModal && (
        <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4" onClick={(e) => e.target === e.currentTarget && closePaymentMethodModal()}>
          <div className="bg-white rounded-lg w-full max-w-md">
            <div className="flex items-center justify-between px-5 py-4 border-b border-paper2">
              <h2 className="font-display font-semibold">
                {editPaymentMethodId ? 'Edit Payment Method' : 'Add Payment Method'}
              </h2>
              <button onClick={closePaymentMethodModal} className="w-8 h-8 rounded-md hover:bg-paper flex items-center justify-center">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8">
                  <path d="M18 6L6 18M6 6l12 12" />
                </svg>
              </button>
            </div>

            <div className="p-5 space-y-4">
              <div>
                <label className="block text-xs font-semibold mb-1">Payment Method Type *</label>
                <select
                  value={paymentMethodForm.method_type}
                  onChange={(e) => setPaymentMethodForm({ ...paymentMethodForm, method_type: e.target.value as any })}
                  disabled={editPaymentMethodId !== null}
                  className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold disabled:opacity-50 bg-white"
                >
                  <option value="bkash">bKash</option>
                  <option value="nagad">Nagad</option>
                  <option value="bank">Bank Transfer</option>
                </select>
                {editPaymentMethodId && <p className="text-xs text-muted mt-1">Cannot change type after creation</p>}
              </div>

              <div>
                <label className="block text-xs font-semibold mb-1">Display Name *</label>
                <input
                  type="text"
                  value={paymentMethodForm.method_name}
                  onChange={(e) => setPaymentMethodForm({ ...paymentMethodForm, method_name: e.target.value })}
                  placeholder="e.g. bKash Merchant"
                  className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold"
                />
              </div>

              <div>
                <label className="block text-xs font-semibold mb-1">Account Number/Details *</label>
                <input
                  type="text"
                  value={paymentMethodForm.account_number}
                  onChange={(e) => setPaymentMethodForm({ ...paymentMethodForm, account_number: e.target.value })}
                  placeholder="e.g. 01890 000 214"
                  className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold"
                />
              </div>

              <div>
                <label className="block text-xs font-semibold mb-1">Account Label (Optional)</label>
                <input
                  type="text"
                  value={paymentMethodForm.account_label}
                  onChange={(e) => setPaymentMethodForm({ ...paymentMethodForm, account_label: e.target.value })}
                  placeholder="e.g. (Merchant)"
                  className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold"
                />
              </div>

              <div className="flex items-center gap-3 p-3 bg-paper rounded-md">
                <input
                  type="checkbox"
                  id="is_active"
                  checked={paymentMethodForm.is_active}
                  onChange={(e) => setPaymentMethodForm({ ...paymentMethodForm, is_active: e.target.checked })}
                  className="w-4 h-4 accent-emerald"
                />
                <label htmlFor="is_active" className="text-sm font-medium cursor-pointer">
                  Active (visible to users)
                </label>
              </div>
            </div>

            <div className="flex gap-2 px-5 py-4 border-t border-paper2">
              <button
                onClick={closePaymentMethodModal}
                className="flex-1 border border-ink/20 text-sm font-medium px-4 py-2.5 rounded-md hover:bg-paper transition-colors"
              >
                Cancel
              </button>
              <button
                onClick={() => savePaymentMethod.mutate()}
                disabled={savePaymentMethod.isPending || !paymentMethodForm.method_name || !paymentMethodForm.account_number}
                className="flex-1 bg-emerald text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-emerald/90 transition-colors disabled:opacity-50 disabled:cursor-not-allowed"
              >
                {savePaymentMethod.isPending ? 'Saving…' : editPaymentMethodId ? 'Update' : 'Create'}
              </button>
            </div>
          </div>
        </div>
      )}
    </>
  )
}
