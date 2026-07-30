'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminCurrencyApi } from '@/lib/api/admin'
import StatusStamp from '@/components/shared/StatusStamp'
import { TableRowSkeleton } from '@/components/shared/Skeleton'
import type { Currency } from '@/lib/types'

const EMPTY = { code: '', name: '', symbol: '', category: 'fiat', rate: '', reserve: '', min_buy: '', max_buy: '', buy_fee: '', sell_fee: '', status: 'Active' }

export default function AdminCurrenciesPage() {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery({
    queryKey: ['admin-currencies'],
    queryFn: () => AdminCurrencyApi.list().then((r) => r.data),
  })

  const [form, setForm] = useState<Record<string, string>>(EMPTY)
  const [editId, setEditId] = useState<string | null>(null)
  const [showForm, setShowForm] = useState(false)

  const currencies: Currency[] = data?.data ?? data ?? []

  const save = useMutation({
    mutationFn: () => editId ? AdminCurrencyApi.update(editId, form) : AdminCurrencyApi.create(form),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-currencies'] })
      toast.success(editId ? 'Currency updated' : 'Currency created')
      setShowForm(false)
      setEditId(null)
      setForm(EMPTY)
    },
    onError: () => toast.error('Save failed'),
  })

  const destroy = useMutation({
    mutationFn: (id: string) => AdminCurrencyApi.destroy(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-currencies'] }); toast.success('Currency deleted') },
    onError: () => toast.error('Delete failed'),
  })

  const openEdit = (c: Currency) => {
    setForm({ code: c.code, name: c.name, symbol: c.symbol, category: c.category, rate: String(c.rate), reserve: String(c.reserve), min_buy: String(c.min_buy), max_buy: String(c.max_buy), buy_fee: String(c.buy_fee), sell_fee: String(c.sell_fee), status: c.status })
    setEditId(c.code)
    setShowForm(true)
  }

  const F = ({ label, k, type = 'text' }: { label: string; k: string; type?: string }) => (
    <div>
      <label className="text-xs text-muted uppercase tracking-wide block mb-1">{label}</label>
      <input type={type} value={form[k]} onChange={(e) => setForm((f) => ({ ...f, [k]: e.target.value }))}
        className="w-full border border-paper2 rounded-md px-3 py-2 text-sm outline-none focus:border-gold" />
    </div>
  )

  return (
    <>
      <div className="flex items-center justify-between">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Currencies</h1>
          <p className="text-sm text-muted mt-0.5">{currencies.length} configured</p>
        </div>
        <button onClick={() => { setForm(EMPTY); setEditId(null); setShowForm((s) => !s) }}
          className="bg-ink text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors">
          Add currency
        </button>
      </div>

      {showForm && (
        <div className="bg-white border border-paper2 rounded-lg p-6 max-w-2xl">
          <h3 className="font-display font-semibold mb-4">{editId ? 'Edit currency' : 'New currency'}</h3>
          <div className="grid grid-cols-2 gap-3">
            <F label="Code" k="code" /><F label="Name" k="name" />
            <F label="Symbol" k="symbol" /><div>
              <label className="text-xs text-muted uppercase tracking-wide block mb-1">Category</label>
              <select value={form.category} onChange={(e) => setForm((f) => ({ ...f, category: e.target.value }))}
                className="w-full border border-paper2 rounded-md px-3 py-2 text-sm outline-none focus:border-gold bg-white">
                {['fiat','stable','coin'].map((c) => <option key={c} value={c}>{c}</option>)}
              </select>
            </div>
            <F label="Rate (vs USD)" k="rate" type="number" /><F label="Reserve" k="reserve" type="number" />
            <F label="Min buy" k="min_buy" type="number" /><F label="Max buy" k="max_buy" type="number" />
            <F label="Buy fee %" k="buy_fee" type="number" /><F label="Sell fee %" k="sell_fee" type="number" />
            <div>
              <label className="text-xs text-muted uppercase tracking-wide block mb-1">Status</label>
              <select value={form.status} onChange={(e) => setForm((f) => ({ ...f, status: e.target.value }))}
                className="w-full border border-paper2 rounded-md px-3 py-2 text-sm outline-none focus:border-gold bg-white">
                <option value="Active">Active</option><option value="Disabled">Disabled</option>
              </select>
            </div>
          </div>
          <div className="flex gap-2 mt-4">
            <button onClick={() => setShowForm(false)} className="flex-1 border border-paper2 text-sm py-2.5 rounded-md hover:bg-paper transition-colors">Cancel</button>
            <button onClick={() => save.mutate()} disabled={save.isPending}
              className="flex-1 bg-ink text-white text-sm py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
              {save.isPending ? 'Saving…' : 'Save'}
            </button>
          </div>
        </div>
      )}

      <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
                <th className="font-medium px-5 py-3">Code</th>
                <th className="font-medium px-5 py-3">Name</th>
                <th className="font-medium px-5 py-3">Rate</th>
                <th className="font-medium px-5 py-3">Buy fee</th>
                <th className="font-medium px-5 py-3">Sell fee</th>
                <th className="font-medium px-5 py-3">Status</th>
                <th className="font-medium px-5 py-3">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading
                ? Array.from({ length: 5 }).map((_, i) => <TableRowSkeleton key={i} cols={7} />)
                : currencies.length === 0
                  ? <tr><td colSpan={7} className="px-5 py-10 text-center text-sm text-muted">No currencies.</td></tr>
                  : currencies.map((c) => (
                    <tr key={c.code} className="hover:bg-paper/50">
                      <td className="px-5 py-3 font-mono font-semibold">{c.code}</td>
                      <td className="px-5 py-3">{c.name}</td>
                      <td className="px-5 py-3 font-mono font-tab">{c.rate}</td>
                      <td className="px-5 py-3 font-mono">{c.buy_fee}%</td>
                      <td className="px-5 py-3 font-mono">{c.sell_fee}%</td>
                      <td className="px-5 py-3"><StatusStamp status={c.status} /></td>
                      <td className="px-5 py-3">
                        <div className="flex gap-3">
                          <button onClick={() => openEdit(c)} className="text-xs font-medium text-gold hover:underline">Edit</button>
                          <button onClick={() => { if (confirm(`Delete ${c.code}?`)) destroy.mutate(c.code) }}
                            className="text-xs font-medium text-brick hover:underline">Delete</button>
                        </div>
                      </td>
                    </tr>
                  ))
              }
            </tbody>
          </table>
        </div>
      </div>
    </>
  )
}
