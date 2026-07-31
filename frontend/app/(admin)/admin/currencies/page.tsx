'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminCurrencyApi } from '@/lib/api/admin'
import StatusStamp from '@/components/shared/StatusStamp'
import { TableRowSkeleton } from '@/components/shared/Skeleton'
import type { Currency } from '@/lib/types'
import { createPortal } from 'react-dom'

const EMPTY = { code: '', name: '', symbol: '', category: 'fiat', rate: '', reserve: '', min_buy: '', max_buy: '', buy_fee: '', sell_fee: '', status: 'Active' }

export default function AdminCurrenciesPage() {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery({
    queryKey: ['admin-currencies'],
    queryFn: () => AdminCurrencyApi.list().then((r) => r.data.data ?? r.data),
  })

  const [form, setForm] = useState<Record<string, string>>(EMPTY)
  const [editId, setEditId] = useState<string | null>(null)
  const [showForm, setShowForm] = useState(false)

  const currencies: Currency[] = Array.isArray(data) ? data : []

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

  const toggleStatus = useMutation({
    mutationFn: (c: Currency) => AdminCurrencyApi.update(c.code, { ...c, status: c.status === 'Active' ? 'Disabled' : 'Active' }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-currencies'] }); toast.success('Status updated') },
    onError: () => toast.error('Update failed'),
  })

  const openEdit = (c: Currency) => {
    setForm({ code: c.code, name: c.name, symbol: c.symbol, category: c.category, rate: String(c.rate), reserve: String(c.reserve), min_buy: String(c.min_buy), max_buy: String(c.max_buy), buy_fee: String(c.buy_fee), sell_fee: String(c.sell_fee), status: c.status })
    setEditId(c.code)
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
          <h1 className="font-display text-2xl font-semibold tracking-tight">Currencies</h1>
          <p className="text-sm text-muted mt-0.5">Rates, reserves, limits, and fees per currency.</p>
        </div>
        <button onClick={() => { setForm(EMPTY); setEditId(null); setShowForm(true) }}
          className="flex items-center gap-1.5 bg-ink text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors self-start">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M12 5v14M5 12h14"/></svg>
          Add Currency
        </button>
      </div>

      <div className="bg-white border border-paper2 rounded-lg overflow-hidden mt-4">
        <div className="overflow-x-auto">
          <table className="w-full text-sm min-w-[880px]">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
                <th className="font-medium px-5 py-3">Currency</th>
                <th className="font-medium px-5 py-3">Rate</th>
                <th className="font-medium px-5 py-3">Reserve</th>
                <th className="font-medium px-5 py-3">Buy limits</th>
                <th className="font-medium px-5 py-3">Buy fee</th>
                <th className="font-medium px-5 py-3">Sell fee</th>
                <th className="font-medium px-5 py-3">Status</th>
                <th className="font-medium px-5 py-3 text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading
                ? Array.from({ length: 5 }).map((_, i) => <TableRowSkeleton key={i} cols={8} />)
                : currencies.length === 0
                  ? <tr><td colSpan={8} className="px-5 py-10 text-center text-sm text-muted">No currencies configured.</td></tr>
                  : currencies.map((c) => (
                    <tr key={c.code} className="hover:bg-paper/50">
                      <td className="px-5 py-3 font-medium font-mono">
                        {c.code} <span className="text-muted font-normal">· {c.name}</span>
                      </td>
                      <td className="px-5 py-3 font-mono">{Number(c.rate).toLocaleString()}</td>
                      <td className="px-5 py-3 font-mono">{Number(c.reserve).toLocaleString()}</td>
                      <td className="px-5 py-3 font-mono text-muted">{c.min_buy} – {c.max_buy}</td>
                      <td className="px-5 py-3 font-mono">{c.buy_fee}%</td>
                      <td className="px-5 py-3 font-mono">{c.sell_fee}%</td>
                      <td className="px-5 py-3">
                        <StatusStamp status={c.status} />
                      </td>
                      <td className="px-5 py-3 text-right whitespace-nowrap">
                        <button onClick={() => openEdit(c)} className="text-xs font-medium text-ink hover:text-gold underline mr-2">Edit</button>
                        <button onClick={() => toggleStatus.mutate(c)}
                          className={`text-xs font-medium ${c.status === 'Active' ? 'text-brick' : 'text-emerald'} hover:underline mr-2`}>
                          {c.status === 'Active' ? 'Disable' : 'Enable'}
                        </button>
                        <button onClick={() => { if (confirm(`Delete ${c.code}? This cannot be undone.`)) destroy.mutate(c.code) }}
                          className="text-xs font-medium text-brick hover:underline">Delete</button>
                      </td>
                    </tr>
                  ))
              }
            </tbody>
          </table>
        </div>
      </div>

      {showForm && createPortal(
        <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
          <div className="bg-white rounded-lg w-full max-w-lg max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between px-5 py-4 border-b border-paper2">
              <h3 className="font-display font-semibold">{editId ? 'Edit Currency' : 'Add Currency'}</h3>
              <button onClick={closeModal} className="w-8 h-8 rounded-md hover:bg-paper flex items-center justify-center">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M18 6L6 18M6 6l12 12"/></svg>
              </button>
            </div>
            <div className="p-5 grid grid-cols-2 gap-3">
              <input type="text" placeholder="Code (e.g. USD)" disabled={!!editId} value={form.code} onChange={(e) => setForm(f => ({...f, code: e.target.value.toUpperCase()}))} className="col-span-1 border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono outline-none focus:border-gold uppercase disabled:opacity-50 disabled:bg-paper" />
              <input type="text" placeholder="Name" value={form.name} onChange={(e) => setForm(f => ({...f, name: e.target.value}))} className="col-span-1 border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
              <input type="text" placeholder="Exchange rate" value={form.rate} onChange={(e) => setForm(f => ({...f, rate: e.target.value}))} className="border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono outline-none focus:border-gold" />
              <input type="text" placeholder="Reserve" value={form.reserve} onChange={(e) => setForm(f => ({...f, reserve: e.target.value}))} className="border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono outline-none focus:border-gold" />
              <input type="text" placeholder="Min buy" value={form.min_buy} onChange={(e) => setForm(f => ({...f, min_buy: e.target.value}))} className="border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono outline-none focus:border-gold" />
              <input type="text" placeholder="Max buy" value={form.max_buy} onChange={(e) => setForm(f => ({...f, max_buy: e.target.value}))} className="border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono outline-none focus:border-gold" />
              <input type="text" placeholder="Buy fee %" value={form.buy_fee} onChange={(e) => setForm(f => ({...f, buy_fee: e.target.value}))} className="border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono outline-none focus:border-gold" />
              <input type="text" placeholder="Sell fee %" value={form.sell_fee} onChange={(e) => setForm(f => ({...f, sell_fee: e.target.value}))} className="border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono outline-none focus:border-gold" />
            </div>
            <div className="px-5 pb-5 flex gap-2">
              <button onClick={closeModal} className="flex-1 border border-ink/20 text-sm font-medium py-2.5 rounded-md hover:bg-paper transition-colors">Cancel</button>
              <button onClick={() => save.mutate()} disabled={save.isPending} className="flex-1 bg-ink text-white text-sm font-medium py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
                {save.isPending ? 'Saving...' : 'Save Currency'}
              </button>
            </div>
          </div>
        </div>,
        document.body
      )}
    </>
  )
}
