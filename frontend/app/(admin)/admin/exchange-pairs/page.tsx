'use client'
import { useState, useMemo } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminExchangePairApi, AdminCurrencyApi } from '@/lib/api/admin'
import { TableRowSkeleton } from '@/components/shared/Skeleton'
import { getCurrencyImageUrl } from '@/lib/utils'
import type { AdminExchangePair, SuggestedPair, Currency } from '@/lib/types'

// ── Small reusable atoms ──────────────────────────────────────────────────────

function Badge({ children, color }: { children: React.ReactNode; color: string }) {
  return (
    <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium ${color}`}>
      {children}
    </span>
  )
}

function Toggle({
  checked,
  onChange,
  disabled = false,
}: {
  checked: boolean
  onChange: () => void
  disabled?: boolean
}) {
  return (
    <button
      type="button"
      role="switch"
      aria-checked={checked}
      disabled={disabled}
      onClick={onChange}
      className={`relative inline-flex h-5 w-9 shrink-0 cursor-pointer rounded-full border-2 border-transparent transition-colors focus:outline-none disabled:opacity-40 ${
        checked ? 'bg-emerald-500' : 'bg-gray-300'
      }`}
    >
      <span
        className={`pointer-events-none inline-block h-4 w-4 rounded-full bg-white shadow-sm transition-transform ${
          checked ? 'translate-x-4' : 'translate-x-0'
        }`}
      />
    </button>
  )
}

function CurrencyBadge({ currency }: { currency: AdminExchangePair['sell_currency'] }) {
  if (!currency) return <span className="text-muted text-xs">—</span>
  return (
    <div className="flex items-center gap-1.5">
      <img
        src={getCurrencyImageUrl(currency.id)}
        alt={currency.code}
        className="w-5 h-5 rounded-full object-cover bg-paper2"
        onError={(e) => { (e.target as HTMLImageElement).style.display = 'none' }}
      />
      <span className="font-mono text-xs font-semibold text-ink">{currency.code}</span>
      <span className="text-muted text-xs hidden sm:inline">{currency.name}</span>
    </div>
  )
}

// ── Filters bar ───────────────────────────────────────────────────────────────

interface Filters {
  available: string
  featured: string
  manual: string
  sell: string
  buy: string
}

function FiltersBar({ filters, onChange }: { filters: Filters; onChange: (f: Filters) => void }) {
  const sel = (key: keyof Filters, value: string) => onChange({ ...filters, [key]: value })
  return (
    <div className="flex flex-wrap gap-2 items-center">
      {/* Text search */}
      <input
        value={filters.sell}
        onChange={e => sel('sell', e.target.value)}
        placeholder="Sell asset…"
        className="border border-paper2 rounded-lg px-3 py-1.5 text-sm w-28 focus:outline-none focus:border-gold"
      />
      <input
        value={filters.buy}
        onChange={e => sel('buy', e.target.value)}
        placeholder="Buy asset…"
        className="border border-paper2 rounded-lg px-3 py-1.5 text-sm w-28 focus:outline-none focus:border-gold"
      />
      {/* Pill toggles */}
      {([
        ['available', 'Available'],
        ['featured', 'Featured'],
        ['manual', 'Manual'],
      ] as [keyof Filters, string][]).map(([key, label]) => (
        <div key={key} className="flex rounded-lg border border-paper2 overflow-hidden text-xs">
          {['', '1', '0'].map((v, i) => (
            <button
              key={v}
              onClick={() => sel(key, v)}
              className={`px-2.5 py-1.5 ${filters[key] === v ? 'bg-ink text-white' : 'bg-white text-muted hover:bg-paper'}`}
            >
              {i === 0 ? label : i === 1 ? 'Yes' : 'No'}
            </button>
          ))}
        </div>
      ))}
    </div>
  )
}

// ── Create / Edit form ────────────────────────────────────────────────────────

interface PairFormProps {
  currencies: Currency[]
  editing: AdminExchangePair | null
  onClose: () => void
  onSaved: () => void
}

function PairForm({ currencies, editing, onClose, onSaved }: PairFormProps) {
  const isEdit = !!editing

  const [form, setForm] = useState({
    sell_currency_id: editing?.sell_currency_id ?? '',
    buy_currency_id:  editing?.buy_currency_id  ?? '',
    is_available:     editing?.is_available  ?? true,
    is_featured:      editing?.is_featured   ?? false,
    admin_override:   editing?.admin_override ?? true,
    estimated_rate:   editing?.estimated_rate ?? '',
    notes:            editing?.notes          ?? '',
    providers_supporting: (editing?.providers_supporting ?? []).join(', '),
  })

  const f = (k: keyof typeof form, v: unknown) => setForm(s => ({ ...s, [k]: v }))

  const qc = useQueryClient()
  const save = useMutation({
    mutationFn: () => {
      const providers = form.providers_supporting
        .split(',').map(s => s.trim()).filter(Boolean)

      const payload: Record<string, unknown> = {
        is_available:   form.is_available,
        is_featured:    form.is_featured,
        admin_override: form.admin_override,
        estimated_rate: form.estimated_rate || null,
        notes:          form.notes || null,
        providers_supporting: providers.length ? providers : [],
      }

      if (!isEdit) {
        payload.sell_currency_id = Number(form.sell_currency_id)
        payload.buy_currency_id  = Number(form.buy_currency_id)
      }

      return isEdit
        ? AdminExchangePairApi.update(editing!.id, payload)
        : AdminExchangePairApi.create(payload)
    },
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-exchange-pairs'] })
      toast.success(isEdit ? 'Pair updated' : 'Pair created')
      onSaved()
    },
    onError: (e: any) => {
      const msg = e.response?.data?.message ?? 'Save failed'
      toast.error(msg)
    },
  })

  // Prevent same currency on both sides
  const buyCurrencies = currencies.filter(c => String(c.id) !== String(form.sell_currency_id))
  const sellCurrencies = currencies.filter(c => String(c.id) !== String(form.buy_currency_id))

  return (
    <div className="bg-paper border border-paper2 rounded-xl p-6 space-y-5">
      <h3 className="font-semibold text-ink">{isEdit ? 'Edit Pair' : 'Create Manual Pair'}</h3>

      {/* Currency selects — only on create */}
      {!isEdit && (
        <div className="grid grid-cols-2 gap-4">
          <div>
            <label className="text-xs text-muted mb-1 block">Sell Currency</label>
            <select
              value={form.sell_currency_id}
              onChange={e => f('sell_currency_id', e.target.value)}
              className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
            >
              <option value="">— select —</option>
              {sellCurrencies.map(c => (
                <option key={c.id} value={c.id}>{c.code} — {c.name}</option>
              ))}
            </select>
          </div>
          <div>
            <label className="text-xs text-muted mb-1 block">Buy Currency</label>
            <select
              value={form.buy_currency_id}
              onChange={e => f('buy_currency_id', e.target.value)}
              className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
            >
              <option value="">— select —</option>
              {buyCurrencies.map(c => (
                <option key={c.id} value={c.id}>{c.code} — {c.name}</option>
              ))}
            </select>
          </div>
        </div>
      )}

      {isEdit && (
        <div className="flex items-center gap-3 bg-white border border-paper2 rounded-lg px-4 py-3">
          <CurrencyBadge currency={editing!.sell_currency} />
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="2">
            <path d="M5 12h14M13 6l6 6-6 6" />
          </svg>
          <CurrencyBadge currency={editing!.buy_currency} />
          <span className="ml-2 text-xs text-muted">(direction is immutable)</span>
        </div>
      )}

      {/* Rate */}
      <div>
        <label className="text-xs text-muted mb-1 block">Estimated Rate (optional)</label>
        <input
          type="number"
          step="any"
          value={form.estimated_rate}
          onChange={e => f('estimated_rate', e.target.value)}
          placeholder="e.g. 0.000015"
          className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
        />
      </div>

      {/* Providers */}
      <div>
        <label className="text-xs text-muted mb-1 block">
          Providers Supporting <span className="text-muted/70">(comma-separated: changenow, changelly, simpleswap)</span>
        </label>
        <input
          value={form.providers_supporting}
          onChange={e => f('providers_supporting', e.target.value)}
          placeholder="changenow, simpleswap"
          className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
        />
      </div>

      {/* Notes */}
      <div>
        <label className="text-xs text-muted mb-1 block">Admin Notes</label>
        <textarea
          value={form.notes}
          onChange={e => f('notes', e.target.value)}
          rows={2}
          placeholder="Reason for override, etc."
          className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm resize-none focus:outline-none focus:border-gold"
        />
      </div>

      {/* Boolean flags */}
      <div className="grid grid-cols-3 gap-4">
        {([
          ['is_available',  'Available'],
          ['is_featured',   'Featured'],
          ['admin_override','Admin Override'],
        ] as [keyof typeof form, string][]).map(([key, label]) => (
          <div key={key} className="flex items-center justify-between bg-white border border-paper2 rounded-lg px-3 py-2.5">
            <span className="text-xs text-ink">{label}</span>
            <Toggle
              checked={!!form[key]}
              onChange={() => f(key, !form[key])}
            />
          </div>
        ))}
      </div>

      {form.admin_override && (
        <p className="text-xs text-amber-600 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
          Admin Override is ON — the sync job will not change availability for this pair.
        </p>
      )}

      <div className="flex gap-2 pt-1">
        <button
          onClick={() => save.mutate()}
          disabled={save.isPending || (!isEdit && (!form.sell_currency_id || !form.buy_currency_id))}
          className="px-4 py-2 bg-gold text-ink text-sm rounded-lg font-medium hover:bg-gold/90 disabled:opacity-40"
        >
          {save.isPending ? 'Saving…' : isEdit ? 'Update Pair' : 'Create Pair'}
        </button>
        <button
          onClick={onClose}
          className="px-4 py-2 bg-white border border-paper2 text-sm rounded-lg hover:bg-paper"
        >
          Cancel
        </button>
      </div>
    </div>
  )
}

// ── Suggested pairs panel ─────────────────────────────────────────────────────

function SuggestedPanel({ onCreated }: { onCreated: () => void }) {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery<SuggestedPair[]>({
    queryKey: ['admin-exchange-pairs-suggested'],
    queryFn: () => AdminExchangePairApi.suggested().then(r => r.data.data),
  })

  const create = useMutation({
    mutationFn: (s: SuggestedPair) =>
      AdminExchangePairApi.create({
        sell_currency_id: s.sell_currency!.id,
        buy_currency_id:  s.buy_currency!.id,
        is_available: true,
        is_featured:  false,
        admin_override: true,
        notes: `ChangeNOW confirmed pair. Ticker: ${s.changenow_ticker}`,
      }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-exchange-pairs'] })
      qc.invalidateQueries({ queryKey: ['admin-exchange-pairs-suggested'] })
      toast.success('Pair created')
      onCreated()
    },
    onError: (e: any) => toast.error(e.response?.data?.message ?? 'Failed'),
  })

  if (isLoading) return <div className="animate-pulse h-40 bg-paper2 rounded-xl" />

  const groups: Record<string, SuggestedPair[]> = {}
  ;(data ?? []).forEach(s => {
    const key = s.buy_code.startsWith('USDT') ? 'USDT (multi-chain)' :
                s.buy_code.startsWith('TRX')  ? 'TRX'               :
                s.buy_code.startsWith('ETH')  ? 'ETH'               : 'Other'
    ;(groups[key] = groups[key] ?? []).push(s)
  })

  return (
    <div className="bg-paper border border-paper2 rounded-xl p-5 space-y-5">
      <div>
        <h3 className="font-semibold text-ink">ChangeNOW Verified Pairs</h3>
        <p className="text-xs text-muted mt-0.5">
          These BTC→X pairs are confirmed to work with the ChangeNOW API. Click <strong>Add</strong> to create a
          manual pair instantly. Pairs already in the system are shown greyed out.
        </p>
      </div>

      {Object.entries(groups).map(([group, items]) => (
        <div key={group} className="space-y-2">
          <p className="text-[10px] tracking-widest uppercase text-muted font-semibold">{group}</p>
          <div className="grid gap-2">
            {items.map(s => (
              <div
                key={`${s.sell_code}-${s.buy_code}`}
                className={`flex items-center justify-between bg-white border border-paper2 rounded-lg px-3 py-2.5 ${s.pair_exists ? 'opacity-60' : ''}`}
              >
                <div className="space-y-0.5">
                  <p className="text-sm font-medium text-ink">{s.label}</p>
                  <p className="text-[11px] text-muted font-mono">{s.changenow_ticker}</p>
                </div>
                <div className="flex items-center gap-2 shrink-0">
                  {s.pair_exists ? (
                    <div className="flex items-center gap-1.5">
                      <span className={`px-2 py-0.5 rounded-full text-[10px] font-medium ${
                        s.pair_available ? 'bg-emerald-100 text-emerald-700' : 'bg-gray-100 text-gray-500'
                      }`}>
                        {s.pair_available ? 'Active' : 'Disabled'}
                      </span>
                      <span className="text-[11px] text-muted">Already added</span>
                    </div>
                  ) : !s.sell_currency || !s.buy_currency ? (
                    <span className="text-[11px] text-amber-600 bg-amber-50 border border-amber-200 px-2 py-1 rounded-lg">
                      Currency not in system
                    </span>
                  ) : (
                    <button
                      onClick={() => create.mutate(s)}
                      disabled={create.isPending}
                      className="px-3 py-1.5 bg-ink text-white text-xs rounded-lg hover:bg-ink/90 disabled:opacity-50 font-medium"
                    >
                      + Add
                    </button>
                  )}
                </div>
              </div>
            ))}
          </div>
        </div>
      ))}
    </div>
  )
}

// ── Pair row ──────────────────────────────────────────────────────────────────

function PairRow({
  pair,
  onEdit,
  onDelete,
}: {
  pair: AdminExchangePair
  onEdit: (p: AdminExchangePair) => void
  onDelete: (p: AdminExchangePair) => void
}) {
  const qc = useQueryClient()

  const toggleAvail = useMutation({
    mutationFn: () => AdminExchangePairApi.toggleAvailable(pair.id),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['admin-exchange-pairs'] }),
    onError: () => toast.error('Failed'),
  })
  const toggleFeat = useMutation({
    mutationFn: () => AdminExchangePairApi.toggleFeatured(pair.id),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['admin-exchange-pairs'] }),
    onError: () => toast.error('Failed'),
  })

  return (
    <tr className="hover:bg-paper/50 transition-colors group">
      {/* Sell → Buy */}
      <td className="px-4 py-3">
        <div className="flex items-center gap-2">
          <CurrencyBadge currency={pair.sell_currency} />
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="2">
            <path d="M5 12h14M13 6l6 6-6 6" />
          </svg>
          <CurrencyBadge currency={pair.buy_currency} />
        </div>
      </td>

      {/* Providers */}
      <td className="px-4 py-3">
        <div className="flex flex-wrap gap-1">
          {pair.providers_supporting.length > 0
            ? pair.providers_supporting.map(p => (
                <span key={p} className="px-1.5 py-0.5 bg-blue-50 text-blue-700 rounded text-[10px] font-mono">{p}</span>
              ))
            : <span className="text-muted text-xs">—</span>
          }
        </div>
      </td>

      {/* Rate */}
      <td className="px-4 py-3 text-sm text-muted font-mono">
        {pair.estimated_rate ? Number(pair.estimated_rate).toFixed(6) : '—'}
      </td>

      {/* Flags */}
      <td className="px-4 py-3">
        <div className="flex flex-wrap gap-1">
          {pair.is_manual    && <Badge color="bg-violet-100 text-violet-700">Manual</Badge>}
          {pair.admin_override && <Badge color="bg-amber-100 text-amber-700">Override</Badge>}
        </div>
      </td>

      {/* Available toggle */}
      <td className="px-4 py-3">
        <Toggle
          checked={pair.is_available}
          onChange={() => toggleAvail.mutate()}
          disabled={toggleAvail.isPending}
        />
      </td>

      {/* Featured toggle */}
      <td className="px-4 py-3">
        <Toggle
          checked={pair.is_featured}
          onChange={() => toggleFeat.mutate()}
          disabled={toggleFeat.isPending}
        />
      </td>

      {/* Popularity */}
      <td className="px-4 py-3 text-xs text-muted tabular-nums">{pair.popularity_score}</td>

      {/* Last checked */}
      <td className="px-4 py-3 text-xs text-muted whitespace-nowrap">
        {pair.last_checked_at
          ? new Date(pair.last_checked_at).toLocaleDateString()
          : '—'}
      </td>

      {/* Actions */}
      <td className="px-4 py-3">
        <div className="flex gap-1 opacity-0 group-hover:opacity-100 transition-opacity">
          <button
            onClick={() => onEdit(pair)}
            className="p-1.5 rounded hover:bg-paper border border-paper2 text-muted hover:text-ink"
            title="Edit"
          >
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
              <path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/>
              <path d="M18.5 2.5a2.12 2.12 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/>
            </svg>
          </button>
          <button
            onClick={() => onDelete(pair)}
            className="p-1.5 rounded hover:bg-red-50 border border-paper2 text-muted hover:text-red-600"
            title="Disable / Delete"
          >
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
              <polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 01-2 2H8a2 2 0 01-2-2L5 6"/>
              <path d="M10 11v6M14 11v6"/><path d="M9 6V4a1 1 0 011-1h4a1 1 0 011 1v2"/>
            </svg>
          </button>
        </div>
      </td>
    </tr>
  )
}

// ── Delete confirmation modal ─────────────────────────────────────────────────

function DeleteModal({
  pair,
  onClose,
  onDeleted,
}: {
  pair: AdminExchangePair
  onClose: () => void
  onDeleted: () => void
}) {
  const [hard, setHard] = useState(false)
  const qc = useQueryClient()

  const del = useMutation({
    mutationFn: () => AdminExchangePairApi.destroy(pair.id, hard),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-exchange-pairs'] })
      toast.success(hard ? 'Pair permanently deleted' : 'Pair disabled')
      onDeleted()
    },
    onError: (e: any) => toast.error(e.response?.data?.message ?? 'Failed'),
  })

  const sell = pair.sell_currency?.code ?? '?'
  const buy  = pair.buy_currency?.code  ?? '?'

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
      <div className="bg-white rounded-xl shadow-xl p-6 w-full max-w-sm space-y-4">
        <h3 className="font-semibold text-ink">Remove Pair</h3>
        <p className="text-sm text-muted">
          You are removing <strong className="text-ink font-mono">{sell} → {buy}</strong>.
        </p>

        <div className="flex items-center gap-3 bg-paper border border-paper2 rounded-lg px-4 py-3">
          <Toggle checked={hard} onChange={() => setHard(h => !h)} />
          <div>
            <p className="text-sm font-medium text-ink">Hard delete</p>
            <p className="text-xs text-muted">Permanently removes the row. Default is soft-disable (keeps order history intact).</p>
          </div>
        </div>

        {hard && (
          <p className="text-xs text-red-600 bg-red-50 border border-red-200 rounded-lg px-3 py-2">
            This cannot be undone. Only proceed if no orders reference this pair.
          </p>
        )}

        <div className="flex gap-2 pt-1">
          <button
            onClick={() => del.mutate()}
            disabled={del.isPending}
            className={`px-4 py-2 text-sm rounded-lg font-medium disabled:opacity-40 ${
              hard ? 'bg-red-600 text-white hover:bg-red-700' : 'bg-ink text-white hover:bg-ink/90'
            }`}
          >
            {del.isPending ? 'Working…' : hard ? 'Delete permanently' : 'Disable pair'}
          </button>
          <button
            onClick={onClose}
            className="px-4 py-2 bg-white border border-paper2 text-sm rounded-lg hover:bg-paper"
          >
            Cancel
          </button>
        </div>
      </div>
    </div>
  )
}

// ── Main page ─────────────────────────────────────────────────────────────────

type Panel = 'none' | 'create' | 'suggested'

export default function AdminExchangePairsPage() {
  const qc = useQueryClient()

  const [filters, setFilters] = useState<Filters>({ available: '', featured: '', manual: '', sell: '', buy: '' })
  const [panel, setPanel] = useState<Panel>('none')
  const [editing, setEditing] = useState<AdminExchangePair | null>(null)
  const [deleting, setDeleting] = useState<AdminExchangePair | null>(null)
  const [page, setPage] = useState(1)

  // Build query params from filters
  const queryParams = useMemo(() => {
    const p: Record<string, unknown> = { page, per_page: 50 }
    if (filters.available) p.available = filters.available
    if (filters.featured)  p.featured  = filters.featured
    if (filters.manual)    p.manual    = filters.manual
    if (filters.sell)      p.sell      = filters.sell
    if (filters.buy)       p.buy       = filters.buy
    return p
  }, [filters, page])

  const { data, isLoading } = useQuery({
    queryKey: ['admin-exchange-pairs', queryParams],
    queryFn: () => AdminExchangePairApi.list(queryParams).then(r => r.data),
  })

  const { data: currencies = [] } = useQuery<Currency[]>({
    queryKey: ['admin-currencies-light'],
    queryFn: () => AdminCurrencyApi.list().then(r => r.data.data ?? r.data),
  })

  const pairs: AdminExchangePair[] = data?.data ?? []
  const meta = data?.meta

  const syncMutation = useMutation({
    mutationFn: AdminExchangePairApi.triggerSync,
    onSuccess: () => toast.success('Sync job dispatched — pairs will update shortly'),
    onError:   () => toast.error('Failed to dispatch sync'),
  })

  const resetFilters = () => {
    setFilters({ available: '', featured: '', manual: '', sell: '', buy: '' })
    setPage(1)
  }

  const openCreate = () => { setEditing(null); setPanel(p => p === 'create' ? 'none' : 'create') }
  const openSuggested = () => setPanel(p => p === 'suggested' ? 'none' : 'suggested')
  const closePanel = () => { setPanel('none'); setEditing(null) }

  const handleEdit = (p: AdminExchangePair) => {
    setEditing(p)
    setPanel('create')
    window.scrollTo({ top: 0, behavior: 'smooth' })
  }

  return (
    <div className="space-y-6">

      {/* ── Header ── */}
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-ink">Exchange Pairs</h1>
          <p className="text-sm text-muted mt-0.5">
            Manage tradeable pairs, admin overrides, and featured listings
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          <button
            onClick={openSuggested}
            className={`px-3 py-2 text-sm rounded-lg border font-medium transition-colors ${
              panel === 'suggested'
                ? 'bg-ink text-white border-ink'
                : 'bg-white border-paper2 text-ink hover:bg-paper'
            }`}
          >
            ⚡ ChangeNOW Pairs
          </button>
          <button
            onClick={openCreate}
            className={`px-3 py-2 text-sm rounded-lg border font-medium transition-colors ${
              panel === 'create' && !editing
                ? 'bg-ink text-white border-ink'
                : 'bg-white border-paper2 text-ink hover:bg-paper'
            }`}
          >
            + Create Pair
          </button>
          <button
            onClick={() => syncMutation.mutate()}
            disabled={syncMutation.isPending}
            className="px-3 py-2 text-sm rounded-lg bg-white border border-paper2 text-muted hover:bg-paper disabled:opacity-50"
            title="Trigger background sync"
          >
            {syncMutation.isPending ? (
              <span className="flex items-center gap-1.5">
                <span className="w-3 h-3 rounded-full border-2 border-paper2 border-t-gold animate-spin" />
                Syncing…
              </span>
            ) : (
              <span className="flex items-center gap-1.5">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                  <path d="M23 4v6h-6"/><path d="M1 20v-6h6"/>
                  <path d="M3.51 9a9 9 0 0114.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0020.49 15"/>
                </svg>
                Sync Now
              </span>
            )}
          </button>
        </div>
      </div>

      {/* ── Stats row ── */}
      {meta && (
        <div className="flex flex-wrap gap-3">
          {[
            ['Total', meta.total],
            ['Available', pairs.filter(p => p.is_available).length + (page > 1 ? '+' : '')],
            ['Featured', pairs.filter(p => p.is_featured).length + (page > 1 ? '+' : '')],
            ['Manual', pairs.filter(p => p.is_manual).length + (page > 1 ? '+' : '')],
          ].map(([label, val]) => (
            <div key={label} className="bg-white border border-paper2 rounded-lg px-4 py-2.5 text-center min-w-[80px]">
              <p className="text-lg font-bold text-ink">{val}</p>
              <p className="text-[11px] text-muted">{label}</p>
            </div>
          ))}
        </div>
      )}

      {/* ── Slide-in panels ── */}
      {panel === 'suggested' && (
        <SuggestedPanel onCreated={closePanel} />
      )}

      {panel === 'create' && (
        <PairForm
          currencies={currencies}
          editing={editing}
          onClose={closePanel}
          onSaved={closePanel}
        />
      )}

      {/* ── Filters ── */}
      <div className="flex flex-wrap items-center justify-between gap-3">
        <FiltersBar filters={filters} onChange={f => { setFilters(f); setPage(1) }} />
        {(Object.values(filters).some(Boolean)) && (
          <button onClick={resetFilters} className="text-xs text-muted hover:text-ink underline">
            Clear filters
          </button>
        )}
      </div>

      {/* ── Table ── */}
      <div className="bg-white border border-paper2 rounded-xl overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="border-b border-paper2 bg-paper">
                <th className="px-4 py-3 text-left text-xs font-semibold text-muted uppercase tracking-wider whitespace-nowrap">Pair</th>
                <th className="px-4 py-3 text-left text-xs font-semibold text-muted uppercase tracking-wider">Providers</th>
                <th className="px-4 py-3 text-left text-xs font-semibold text-muted uppercase tracking-wider">Rate</th>
                <th className="px-4 py-3 text-left text-xs font-semibold text-muted uppercase tracking-wider">Flags</th>
                <th className="px-4 py-3 text-left text-xs font-semibold text-muted uppercase tracking-wider">Available</th>
                <th className="px-4 py-3 text-left text-xs font-semibold text-muted uppercase tracking-wider">Featured</th>
                <th className="px-4 py-3 text-left text-xs font-semibold text-muted uppercase tracking-wider">Pop.</th>
                <th className="px-4 py-3 text-left text-xs font-semibold text-muted uppercase tracking-wider whitespace-nowrap">Last Check</th>
                <th className="px-4 py-3 text-left text-xs font-semibold text-muted uppercase tracking-wider"></th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading
                ? Array.from({ length: 8 }).map((_, i) => <TableRowSkeleton key={i} cols={9} />)
                : pairs.length === 0
                ? (
                  <tr>
                    <td colSpan={9} className="px-4 py-12 text-center text-muted text-sm">
                      No pairs found.{' '}
                      <button onClick={openCreate} className="text-gold underline">Create one</button>
                      {' '}or{' '}
                      <button onClick={openSuggested} className="text-gold underline">add from ChangeNOW list</button>.
                    </td>
                  </tr>
                )
                : pairs.map(p => (
                  <PairRow
                    key={p.id}
                    pair={p}
                    onEdit={handleEdit}
                    onDelete={setDeleting}
                  />
                ))
              }
            </tbody>
          </table>
        </div>

        {/* Pagination */}
        {meta && meta.last_page > 1 && (
          <div className="flex items-center justify-between px-4 py-3 border-t border-paper2 text-sm text-muted">
            <span>
              Page {meta.current_page} of {meta.last_page} — {meta.total} pairs
            </span>
            <div className="flex gap-1">
              <button
                disabled={meta.current_page <= 1}
                onClick={() => setPage(p => p - 1)}
                className="px-3 py-1.5 border border-paper2 rounded-lg hover:bg-paper disabled:opacity-40"
              >
                ← Prev
              </button>
              <button
                disabled={meta.current_page >= meta.last_page}
                onClick={() => setPage(p => p + 1)}
                className="px-3 py-1.5 border border-paper2 rounded-lg hover:bg-paper disabled:opacity-40"
              >
                Next →
              </button>
            </div>
          </div>
        )}
      </div>

      {/* ── Delete modal ── */}
      {deleting && (
        <DeleteModal
          pair={deleting}
          onClose={() => setDeleting(null)}
          onDeleted={() => setDeleting(null)}
        />
      )}
    </div>
  )
}
