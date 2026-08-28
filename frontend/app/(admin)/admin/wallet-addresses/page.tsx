'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { createPortal } from 'react-dom'
import { AdminWalletAddressApi, AdminCurrencyApi } from '@/lib/api/admin'

type ExtraField = { key: string; label: string; type: 'text' | 'number' | 'email' | 'tel'; required: boolean }

type WalletAddr = {
  id: number; currency_id: number; address: string; label?: string
  extra_fields?: Record<string, string>; qr_code?: string; is_active: boolean
  currency?: { id: number; code: string; name: string; symbol: string; type: string }
}
type Currency = { id: number; code: string; name: string; type: string }

function Row({ label, value }: { label: string; value?: string | null }) {
  return (
    <div className="flex gap-3 py-2 border-b border-paper2 last:border-0">
      <span className="text-xs text-muted w-28 shrink-0">{label}</span>
      <span className="text-xs font-mono break-all">{value ?? '—'}</span>
    </div>
  )
}

// Convert extra_fields object back to field rows for editing
function objectToFields(obj?: Record<string, string>): ExtraField[] {
  if (!obj || !Object.keys(obj).length) return []
  return Object.entries(obj).map(([key, label]) => ({
    key,
    label: typeof label === 'string' ? label : key,
    type: 'text',
    required: false,
  }))
}

// Convert field rows to the { key: label } object stored in DB
function fieldsToObject(fields: ExtraField[]): Record<string, string> | undefined {
  if (!fields.length) return undefined
  const obj: Record<string, string> = {}
  fields.forEach((f) => {
    const key = f.key.trim() || f.label.toLowerCase().replace(/\s+/g, '_')
    if (key) obj[key] = f.label
  })
  return Object.keys(obj).length ? obj : undefined
}

const EMPTY_FIELD: ExtraField = { key: '', label: '', type: 'text', required: false }

const EMPTY_FORM = {
  currency_id: '',
  address: '',
  label: '',
  extra_fields: [] as ExtraField[],
  qr_code: '',
  is_active: true,
}

export default function AdminWalletAddressesPage() {
  const qc = useQueryClient()

  const [filterCurrency, setFilterCurrency] = useState('')
  const [filterActive, setFilterActive] = useState('')
  const [drawerOpen, setDrawerOpen] = useState(false)
  const [editItem, setEditItem] = useState<WalletAddr | null>(null)
  const [form, setForm] = useState(EMPTY_FORM)
  const [confirmDelete, setConfirmDelete] = useState<WalletAddr | null>(null)

  const { data: currencies } = useQuery({
    queryKey: ['admin-currencies-list'],
    queryFn: () => AdminCurrencyApi.list().then((r) => r.data.data ?? r.data),
  })
  const currList: Currency[] = Array.isArray(currencies) ? currencies : []

  const { data, isLoading } = useQuery({
    queryKey: ['admin-wallet-addresses', filterCurrency, filterActive],
    queryFn: () => AdminWalletAddressApi.list({
      currency_id: filterCurrency || undefined,
      active: filterActive !== '' ? filterActive : undefined,
    }).then((r) => r.data.addresses ?? r.data.data ?? r.data),
  })
  const addresses: WalletAddr[] = Array.isArray(data) ? data : []

  const create = useMutation({
    mutationFn: (p: unknown) => AdminWalletAddressApi.create(p),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-wallet-addresses'] }); toast.success('Address created'); closeDrawer() },
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Failed to create'),
  })

  const update = useMutation({
    mutationFn: ({ id, p }: { id: number; p: unknown }) => AdminWalletAddressApi.update(id, p),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-wallet-addresses'] }); toast.success('Address updated'); closeDrawer() },
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Failed to update'),
  })

  const toggle = useMutation({
    mutationFn: (id: number) => AdminWalletAddressApi.toggleActive(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-wallet-addresses'] }); toast.success('Status toggled') },
    onError: () => toast.error('Failed to toggle'),
  })

  const destroy = useMutation({
    mutationFn: (id: number) => AdminWalletAddressApi.destroy(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-wallet-addresses'] }); toast.success('Address removed'); setConfirmDelete(null) },
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Failed'),
  })

  function openCreate() {
    setEditItem(null)
    setForm(EMPTY_FORM)
    setDrawerOpen(true)
  }

  function openEdit(a: WalletAddr) {
    setEditItem(a)
    setForm({
      currency_id: String(a.currency_id),
      address: a.address,
      label: a.label ?? '',
      extra_fields: objectToFields(a.extra_fields),
      qr_code: a.qr_code ?? '',
      is_active: a.is_active,
    })
    setDrawerOpen(true)
  }

  function closeDrawer() { setDrawerOpen(false); setEditItem(null); setForm(EMPTY_FORM) }

  // ── Field builder helpers ─────────────────────────────────────────────────
  function addField() {
    setForm(p => ({ ...p, extra_fields: [...p.extra_fields, { ...EMPTY_FIELD }] }))
  }

  function removeField(idx: number) {
    setForm(p => ({ ...p, extra_fields: p.extra_fields.filter((_, i) => i !== idx) }))
  }

  function updateField(idx: number, patch: Partial<ExtraField>) {
    setForm(p => {
      const fields = [...p.extra_fields]
      fields[idx] = { ...fields[idx], ...patch }
      // Auto-derive key from label when user hasn't manually set it
      if (patch.label !== undefined && !fields[idx].key) {
        fields[idx].key = patch.label.toLowerCase().replace(/\s+/g, '_')
      }
      return { ...p, extra_fields: fields }
    })
  }

  function handleSubmit(e: React.FormEvent) {
    e.preventDefault()
    const payload = {
      currency_id: Number(form.currency_id),
      address: form.address,
      label: form.label || undefined,
      extra_fields: fieldsToObject(form.extra_fields),
      qr_code: form.qr_code || undefined,
      is_active: form.is_active,
    }
    if (editItem) {
      update.mutate({ id: editItem.id, p: payload })
    } else {
      create.mutate(payload)
    }
  }

  const isPending = create.isPending || update.isPending

  return (
    <>
      <div className="flex items-center justify-between">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Wallet Addresses</h1>
          <p className="text-sm text-muted mt-0.5">Manage deposit addresses users send funds to</p>
        </div>
        <button onClick={openCreate}
          className="bg-ink text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink/90 transition-colors flex items-center gap-2">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M12 5v14M5 12h14"/></svg>
          Add Address
        </button>
      </div>

      {/* Filters */}
      <div className="flex flex-wrap gap-3">
        <select value={filterCurrency} onChange={(e) => setFilterCurrency(e.target.value)}
          className="border border-paper2 rounded-md px-3 py-2 text-sm outline-none focus:border-gold bg-white">
          <option value="">All currencies</option>
          {currList.map((c) => <option key={c.id} value={c.id}>{c.code} — {c.name}</option>)}
        </select>
        <select value={filterActive} onChange={(e) => setFilterActive(e.target.value)}
          className="border border-paper2 rounded-md px-3 py-2 text-sm outline-none focus:border-gold bg-white">
          <option value="">All statuses</option>
          <option value="1">Active only</option>
          <option value="0">Inactive only</option>
        </select>
      </div>

      {/* Table */}
      <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide bg-paper border-b border-paper2">
                <th className="font-medium px-5 py-2.5">Currency</th>
                <th className="font-medium px-5 py-2.5">Address</th>
                <th className="font-medium px-5 py-2.5">Label</th>
                <th className="font-medium px-5 py-2.5">Extra Fields</th>
                <th className="font-medium px-5 py-2.5">Status</th>
                <th className="font-medium px-5 py-2.5">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading ? (
                <tr><td colSpan={6} className="px-5 py-8 text-center text-sm text-muted">Loading…</td></tr>
              ) : !addresses.length ? (
                <tr><td colSpan={6} className="px-5 py-8 text-center text-sm text-muted">No wallet addresses found. Add one above.</td></tr>
              ) : addresses.map((a) => (
                <tr key={a.id} className="hover:bg-paper/50 transition-colors">
                  <td className="px-5 py-3">
                    <div className="flex items-center gap-2">
                      <div className="w-7 h-7 rounded-full bg-ink text-gold flex items-center justify-center text-[10px] font-semibold shrink-0">
                        {a.currency?.code?.slice(0, 2) ?? '??'}
                      </div>
                      <div>
                        <p className="font-mono font-semibold text-xs">{a.currency?.code ?? `#${a.currency_id}`}</p>
                        <p className="text-xs text-muted capitalize">{a.currency?.type}</p>
                      </div>
                    </div>
                  </td>
                  <td className="px-5 py-3 font-mono text-xs max-w-[200px] truncate" title={a.address}>{a.address}</td>
                  <td className="px-5 py-3 text-xs text-muted">{a.label ?? '—'}</td>
                  <td className="px-5 py-3 text-xs text-muted">
                    {a.extra_fields && Object.keys(a.extra_fields).length > 0 ? (
                      <div className="flex flex-wrap gap-1">
                        {Object.keys(a.extra_fields).map((k) => (
                          <span key={k} className="bg-paper2 px-1.5 py-0.5 rounded text-[11px] font-mono">{k}</span>
                        ))}
                      </div>
                    ) : '—'}
                  </td>
                  <td className="px-5 py-3">
                    <span className={`text-[11px] font-semibold px-2 py-0.5 rounded-full ${a.is_active ? 'bg-emerald/20 text-emerald' : 'bg-paper2 text-muted'}`}>
                      {a.is_active ? 'Active' : 'Inactive'}
                    </span>
                  </td>
                  <td className="px-5 py-3">
                    <div className="flex items-center gap-2">
                      <button onClick={() => openEdit(a)} className="text-xs border border-ink/20 px-2.5 py-1 rounded-md hover:bg-paper transition-colors">Edit</button>
                      <button onClick={() => toggle.mutate(a.id)} disabled={toggle.isPending}
                        className={`text-xs px-2.5 py-1 rounded-md transition-colors ${a.is_active ? 'border border-amber-300 text-amber-700 hover:bg-amber-50' : 'border border-emerald/30 text-emerald hover:bg-emerald/10'}`}>
                        {a.is_active ? 'Deactivate' : 'Activate'}
                      </button>
                      <button onClick={() => setConfirmDelete(a)} className="text-xs border border-brick/30 text-brick px-2.5 py-1 rounded-md hover:bg-brick/10 transition-colors">
                        Delete
                      </button>
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>

      {/* Create / Edit Drawer */}
      {drawerOpen && createPortal(
        <>
          <div className="fixed inset-0 bg-black/40 z-40" onClick={closeDrawer} />
          <aside className="fixed top-0 right-0 z-50 h-full w-full sm:w-[460px] bg-white overflow-y-auto">
            <div className="sticky top-0 bg-white border-b border-paper2 px-5 py-4 flex items-center justify-between z-10">
              <p className="font-display font-semibold">{editItem ? 'Edit Address' : 'New Wallet Address'}</p>
              <button onClick={closeDrawer} className="w-8 h-8 rounded-md hover:bg-paper flex items-center justify-center">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M18 6L6 18M6 6l12 12"/></svg>
              </button>
            </div>

            <form onSubmit={handleSubmit} className="p-5 space-y-4">
              {/* Currency */}
              {!editItem && (
                <div>
                  <label className="text-xs font-medium text-muted uppercase tracking-wide">Currency <span className="text-brick">*</span></label>
                  <select required value={form.currency_id} onChange={(e) => setForm(p => ({ ...p, currency_id: e.target.value }))}
                    className="w-full mt-1 border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold bg-white">
                    <option value="">Select currency…</option>
                    {currList.map((c) => <option key={c.id} value={c.id}>{c.code} — {c.name}</option>)}
                  </select>
                </div>
              )}

              {/* Address */}
              <div>
                <label className="text-xs font-medium text-muted uppercase tracking-wide">Address <span className="text-brick">*</span></label>
                <input type="text" required value={form.address} onChange={(e) => setForm(p => ({ ...p, address: e.target.value }))}
                  placeholder="Wallet address / IBAN / account number"
                  className="w-full mt-1 border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold font-mono" />
              </div>

              {/* Label */}
              <div>
                <label className="text-xs font-medium text-muted uppercase tracking-wide">Label</label>
                <input type="text" value={form.label} onChange={(e) => setForm(p => ({ ...p, label: e.target.value }))}
                  placeholder="e.g. BEP-20, TRC-20, Main account"
                  className="w-full mt-1 border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
              </div>

              {/* ── Extra Input Fields builder ── */}
              <div className="border border-paper2 rounded-lg overflow-hidden">
                <div className="flex items-center justify-between px-4 py-3 bg-paper border-b border-paper2">
                  <p className="text-xs font-semibold uppercase tracking-wide text-muted">+ Wallet Input Fields</p>
                  <p className="text-xs text-muted">Fields shown to users when submitting a deposit</p>
                </div>

                {form.extra_fields.length === 0 ? (
                  <p className="px-4 py-3 text-xs text-muted">No extra fields. Add fields below.</p>
                ) : (
                  <div className="divide-y divide-paper2">
                    {form.extra_fields.map((field, idx) => (
                      <div key={idx} className="px-4 py-3 space-y-2">
                        <div className="grid grid-cols-2 gap-2">
                          {/* Label */}
                          <div>
                            <p className="text-[10px] text-muted uppercase tracking-wide mb-1">Label</p>
                            <input
                              type="text"
                              value={field.label}
                              onChange={(e) => updateField(idx, { label: e.target.value })}
                              placeholder="e.g. Account Number"
                              className="w-full border border-paper2 rounded px-2.5 py-1.5 text-sm outline-none focus:border-gold"
                            />
                          </div>
                          {/* Type */}
                          <div>
                            <p className="text-[10px] text-muted uppercase tracking-wide mb-1">Type</p>
                            <select
                              value={field.type}
                              onChange={(e) => updateField(idx, { type: e.target.value as ExtraField['type'] })}
                              className="w-full border border-paper2 rounded px-2.5 py-1.5 text-sm outline-none focus:border-gold bg-white"
                            >
                              <option value="text">Text</option>
                              <option value="number">Number</option>
                              <option value="email">Email</option>
                              <option value="tel">Phone</option>
                            </select>
                          </div>
                        </div>
                        <div className="flex items-center justify-between">
                          {/* Required toggle */}
                          <label className="flex items-center gap-2 cursor-pointer select-none">
                            <input
                              type="checkbox"
                              checked={field.required}
                              onChange={(e) => updateField(idx, { required: e.target.checked })}
                              className="w-4 h-4 rounded"
                            />
                            <span className="text-xs text-muted">Required</span>
                          </label>
                          {/* Remove */}
                          <button type="button" onClick={() => removeField(idx)}
                            className="text-xs font-medium text-brick hover:bg-brick/10 px-2 py-1 rounded transition-colors">
                            Remove
                          </button>
                        </div>
                      </div>
                    ))}
                  </div>
                )}

                {/* Add Field */}
                <button type="button" onClick={addField}
                  className="w-full text-sm font-medium text-emerald border-t border-paper2 px-4 py-2.5 hover:bg-emerald/5 transition-colors text-center">
                  + Add Field
                </button>
              </div>

              {/* QR Code */}
              <div>
                <label className="text-xs font-medium text-muted uppercase tracking-wide">QR Code <span className="text-muted font-normal normal-case">(base64 or URL)</span></label>
                <input type="text" value={form.qr_code} onChange={(e) => setForm(p => ({ ...p, qr_code: e.target.value }))}
                  placeholder="data:image/png;base64,…"
                  className="w-full mt-1 border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold font-mono" />
              </div>

              {/* Active */}
              <div className="flex items-center gap-3">
                <input type="checkbox" id="is_active" checked={form.is_active}
                  onChange={(e) => setForm(p => ({ ...p, is_active: e.target.checked }))} className="rounded" />
                <label htmlFor="is_active" className="text-sm">Active (visible to users)</label>
              </div>

              <div className="flex gap-3 pt-2 border-t border-paper2">
                <button type="button" onClick={closeDrawer}
                  className="flex-1 border border-paper2 text-sm font-medium py-2.5 rounded-md hover:bg-paper transition-colors">
                  Cancel
                </button>
                <button type="submit" disabled={isPending}
                  className="flex-1 bg-ink text-white text-sm font-medium py-2.5 rounded-md hover:bg-ink/90 disabled:opacity-60 transition-colors">
                  {isPending ? 'Saving…' : editItem ? 'Update Address' : 'Create Address'}
                </button>
              </div>
            </form>
          </aside>
        </>,
        document.body
      )}

      {/* Confirm delete */}
      {confirmDelete && createPortal(
        <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
          <div className="bg-white rounded-lg w-full max-w-sm p-6 space-y-4">
            <h3 className="font-display font-semibold">Delete wallet address?</h3>
            <div className="bg-paper rounded-md px-3">
              <Row label="Currency" value={confirmDelete.currency?.code} />
              <Row label="Address" value={confirmDelete.address} />
              <Row label="Label" value={confirmDelete.label} />
            </div>
            <p className="text-xs text-muted">If this address has associated deposits it will be deactivated instead of deleted.</p>
            <div className="flex gap-3">
              <button onClick={() => setConfirmDelete(null)} className="flex-1 border border-paper2 text-sm font-medium py-2.5 rounded-md hover:bg-paper">Cancel</button>
              <button onClick={() => destroy.mutate(confirmDelete.id)} disabled={destroy.isPending}
                className="flex-1 bg-brick text-white text-sm font-medium py-2.5 rounded-md hover:bg-brick/90 disabled:opacity-60">
                {destroy.isPending ? 'Deleting…' : 'Delete'}
              </button>
            </div>
          </div>
        </div>,
        document.body
      )}
    </>
  )
}
