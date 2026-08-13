'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminPaymentMethodApi } from '@/lib/api/admin'
import StatusStamp from '@/components/shared/StatusStamp'
import { CardSkeleton } from '@/components/shared/Skeleton'
import type { PaymentMethod, PaymentMethodType } from '@/lib/types'
import { createPortal } from 'react-dom'

const TYPE_OPTIONS: { value: PaymentMethodType; label: string }[] = [
  { value: 'bank', label: 'Bank Transfer' },
  { value: 'card_gateway', label: 'Card Gateway' },
  { value: 'mobile_wallet', label: 'Mobile Wallet' },
  { value: 'crypto', label: 'Crypto' },
]

// Fields shown per type — label + key stored in account_details
const TYPE_FIELDS: Record<PaymentMethodType, { key: string; label: string; placeholder: string }[]> = {
  bank: [
    { key: 'bank_name',       label: 'Bank name',        placeholder: 'e.g. HSBC' },
    { key: 'account_name',    label: 'Account name',     placeholder: 'e.g. AGIO Exchange Ltd' },
    { key: 'account_number',  label: 'Account number',   placeholder: 'e.g. 1234567890' },
    { key: 'routing_number',  label: 'Routing / SWIFT',  placeholder: 'e.g. HBUKGB4B' },
    { key: 'iban',            label: 'IBAN (optional)',   placeholder: 'e.g. GB29 NWBK 6016 1331 9268 19' },
  ],
  card_gateway: [
    { key: 'gateway_name',    label: 'Gateway name',     placeholder: 'e.g. Stripe' },
    { key: 'public_key',      label: 'Public / API key', placeholder: 'pk_live_...' },
    { key: 'merchant_id',     label: 'Merchant ID',      placeholder: 'e.g. acct_1234' },
  ],
  mobile_wallet: [
    { key: 'provider',        label: 'Provider',         placeholder: 'e.g. bKash, Nagad' },
    { key: 'account_number',  label: 'Wallet number',    placeholder: 'e.g. 01700000000' },
    { key: 'account_name',    label: 'Account name',     placeholder: 'e.g. AGIO Exchange' },
  ],
  crypto: [
    { key: 'network',         label: 'Network',          placeholder: 'e.g. Ethereum (ERC-20)' },
    { key: 'wallet_address',  label: 'Wallet address',   placeholder: '0x...' },
    { key: 'memo',            label: 'Memo / tag (optional)', placeholder: 'e.g. 123456' },
  ],
}

interface FormState {
  name: string
  type: PaymentMethodType
  details: Record<string, string>
  instructions: string
  status: 'active' | 'disabled'
}

const emptyDetails = (type: PaymentMethodType) =>
  Object.fromEntries(TYPE_FIELDS[type].map(f => [f.key, '']))

const EMPTY: FormState = { name: '', type: 'bank', details: emptyDetails('bank'), instructions: '', status: 'active' }

export default function AdminPaymentsPage() {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery({
    queryKey: ['admin-payment-methods'],
    queryFn: () => AdminPaymentMethodApi.list().then((r) => r.data.data ?? r.data),
  })

  const [form, setForm] = useState<FormState>(EMPTY)
  const [editId, setEditId] = useState<string | null>(null)
  const [showForm, setShowForm] = useState(false)

  const methods: PaymentMethod[] = Array.isArray(data) ? data : []

  const setField = (k: keyof Omit<FormState, 'details'>, v: string) => setForm(f => ({ ...f, [k]: v }))
  const setDetail = (k: string, v: string) => setForm(f => ({ ...f, details: { ...f.details, [k]: v } }))
  const changeType = (t: PaymentMethodType) => setForm(f => ({ ...f, type: t, details: emptyDetails(t) }))

  const save = useMutation({
    mutationFn: () => {
      const payload = {
        name: form.name,
        type: form.type,
        account_details: form.details,
        instructions: form.instructions,
        status: form.status,
      }
      return editId ? AdminPaymentMethodApi.update(editId, payload) : AdminPaymentMethodApi.create(payload)
    },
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
    mutationFn: (m: PaymentMethod) => AdminPaymentMethodApi.update(String(m.id), {
      status: m.status === 'active' ? 'disabled' : 'active',
    }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-payment-methods'] }); toast.success('Status updated') },
    onError: () => toast.error('Update failed'),
  })

  const openEdit = (m: PaymentMethod) => {
    setForm({
      name: m.name,
      type: m.type,
      details: { ...emptyDetails(m.type), ...(m.account_details ?? {}) },
      instructions: m.instructions ?? '',
      status: m.status,
    })
    setEditId(String(m.id))
    setShowForm(true)
  }

  const closeModal = () => { setShowForm(false); setEditId(null); setForm(EMPTY) }

  const inputCls = 'w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold'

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
                <p className="text-xs text-muted font-mono">{m.type} · {m.currency?.code ?? '—'}</p>
              </div>
              <StatusStamp status={m.status} />
            </div>
            <dl className="space-y-1 mb-3">
              {Object.entries(m.account_details ?? {}).map(([k, v]) => v ? (
                <div key={k} className="flex gap-2 text-xs">
                  <dt className="text-muted capitalize shrink-0">{k.replace(/_/g, ' ')}:</dt>
                  <dd className="font-mono text-ink truncate">{v}</dd>
                </div>
              ) : null)}
            </dl>
            {m.instructions && <p className="text-xs text-muted mb-4">{m.instructions}</p>}
            <div className="flex gap-2">
              <button onClick={() => openEdit(m)} className="flex-1 text-xs font-medium border border-ink/20 py-2 rounded-md hover:bg-paper transition-colors">Edit</button>
              <button onClick={() => toggleStatus.mutate(m)}
                className="flex-1 text-xs font-medium border border-ink/20 py-2 rounded-md hover:bg-ink hover:text-white transition-colors">
                {m.status === 'active' ? 'Disable' : 'Enable'}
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
              <input type="text" placeholder="Method name" value={form.name}
                onChange={(e) => setField('name', e.target.value)} className={inputCls} />

              <select value={form.type} onChange={(e) => changeType(e.target.value as PaymentMethodType)}
                className={`${inputCls} bg-white`}>
                {TYPE_OPTIONS.map(o => <option key={o.value} value={o.value}>{o.label}</option>)}
              </select>

              {/* Type-specific account detail fields */}
              <div className="border border-paper2 rounded-md p-3 space-y-3">
                <p className="text-xs font-medium text-muted uppercase tracking-wide">Account details</p>
                {TYPE_FIELDS[form.type].map(f => (
                  <div key={f.key}>
                    <label className="text-xs text-muted block mb-1">{f.label}</label>
                    <input type="text" placeholder={f.placeholder} value={form.details[f.key] ?? ''}
                      onChange={(e) => setDetail(f.key, e.target.value)}
                      className={`${inputCls} font-mono`} />
                  </div>
                ))}
              </div>

              <textarea rows={2} placeholder="Instructions for users (optional)" value={form.instructions}
                onChange={(e) => setField('instructions', e.target.value)}
                className={`${inputCls} resize-none`} />

              <select value={form.status} onChange={(e) => setField('status', e.target.value)}
                className={`${inputCls} bg-white`}>
                <option value="active">Active</option>
                <option value="disabled">Disabled</option>
              </select>
            </div>

            <div className="px-5 pb-5 flex gap-2">
              <button onClick={closeModal} className="flex-1 border border-ink/20 text-sm font-medium py-2.5 rounded-md hover:bg-paper transition-colors">Cancel</button>
              <button onClick={() => save.mutate()} disabled={save.isPending || !form.name}
                className="flex-1 bg-ink text-white text-sm font-medium py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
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
