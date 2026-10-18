'use client'
import { useState, useEffect } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminProviderApi } from '@/lib/api/admin'

type Provider = {
  id: number
  identifier: string
  legal_name: string
  jurisdiction: string | null
  status: string
  risk_rating: string
  contract_reference: string | null
  max_unsettled_exposure: string
  max_daily_volume: string
  active: boolean
  circuit_open: boolean
  circuit_open_until: string | null
  consecutive_failures: number
  degraded: boolean
  is_routable: boolean
  is_monitorable?: boolean
  notes: string | null
  logo_url?: string | null
  logo_svg?: string | null
  website_url?: string | null
  sort_order?: number
  is_partner_featured?: boolean
  accounts: { id: number; environment: string; status: string; credentials_ref: string | null }[]
}

const STATUS_COLOR: Record<string, string> = {
  candidate: 'bg-gray-100 text-gray-600',
  approved: 'bg-blue-100 text-blue-700',
  production: 'bg-emerald-100 text-emerald-700',
  suspended: 'bg-red-100 text-red-700',
}

// ── Circuit status badge with live countdown ──────────────────────────────────
function CircuitBadge({
  circuit_open,
  circuit_open_until,
  consecutive_failures,
  degraded,
}: {
  circuit_open: boolean
  circuit_open_until: string | null
  consecutive_failures: number
  degraded: boolean
}) {
  const [now, setNow] = useState(() => Date.now())

  useEffect(() => {
    if (!circuit_open || !circuit_open_until) return
    const id = setInterval(() => setNow(Date.now()), 1000)
    return () => clearInterval(id)
  }, [circuit_open, circuit_open_until])

  if (circuit_open) {
    let countdown: string | null = null
    if (circuit_open_until) {
      const remaining = Math.max(0, Math.floor((new Date(circuit_open_until).getTime() - now) / 1000))
      const h = Math.floor(remaining / 3600)
      const m = Math.floor((remaining % 3600) / 60)
      const s = remaining % 60
      const mm = String(m).padStart(2, '0')
      const ss = String(s).padStart(2, '0')
      countdown = h > 0 ? `${h}:${mm}:${ss}` : `${mm}:${ss}`
    }
    return (
      <span className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-700">
        <span className="w-1.5 h-1.5 rounded-full bg-red-500 inline-block" />
        Circuit Open{countdown ? ` · ${countdown}` : ''}
      </span>
    )
  }

  if (degraded) {
    return (
      <span className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-xs font-medium bg-yellow-50 text-yellow-700">
        <span className="w-1.5 h-1.5 rounded-full bg-yellow-500 inline-block" />
        Degraded
      </span>
    )
  }

  if (consecutive_failures === 0) {
    return (
      <span className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-xs font-medium bg-emerald-50 text-emerald-700">
        <span className="w-1.5 h-1.5 rounded-full bg-emerald-500 inline-block" />
        Healthy
      </span>
    )
  }

  return (
    <span className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-xs font-medium bg-orange-50 text-orange-700">
      <span className="w-1.5 h-1.5 rounded-full bg-orange-400 inline-block" />
      {consecutive_failures} failure{consecutive_failures !== 1 ? 's' : ''}
    </span>
  )
}

function ProviderLogoPreview({ provider }: { provider: Provider }) {
  if (provider.logo_svg) {
    return (
      <div
        className="h-8 max-w-[130px] flex items-center justify-center p-1.5 bg-[#0f172a] rounded border border-slate-700/60 overflow-hidden"
        dangerouslySetInnerHTML={{ __html: provider.logo_svg }}
      />
    )
  }

  if (provider.logo_url) {
    return (
      <div className="h-8 w-12 flex items-center justify-center p-1 bg-paper rounded border border-paper2 overflow-hidden">
        <img
          src={provider.logo_url}
          alt={provider.legal_name}
          className="max-h-full max-w-full object-contain"
        />
      </div>
    )
  }

  return (
    <div className="h-8 px-2.5 flex items-center justify-center bg-paper rounded border border-paper2 text-xs font-mono font-bold text-ink">
      {provider.identifier.toUpperCase()}
    </div>
  )
}

export default function AdminProvidersPage() {
  const qc = useQueryClient()
  const [selected, setSelected] = useState<Provider | null>(null)
  const [showCreate, setShowCreate] = useState(false)
  const [editingId, setEditingId] = useState<number | null>(null)
  const [form, setForm] = useState({
    identifier: '',
    legal_name: '',
    jurisdiction: '',
    status: 'production',
    risk_rating: 'low',
    contract_reference: '',
    max_unsettled_exposure: '50000',
    max_daily_volume: '250000',
    notes: '',
    logo_url: '',
    logo_svg: '',
    website_url: '',
    sort_order: '0',
    is_partner_featured: true,
  })
  const [editForm, setEditForm] = useState<Record<string, unknown>>({})
  const [showAccount, setShowAccount] = useState(false)
  const [accountForm, setAccountForm] = useState({ credentials_ref: '', environment: 'sandbox' })

  const { data: providers = [], isLoading } = useQuery({
    queryKey: ['admin-providers'],
    queryFn: () => AdminProviderApi.list().then((r) => r.data.data ?? r.data),
  })

  const createMutation = useMutation({
    mutationFn: () => AdminProviderApi.create(form as Record<string, unknown>),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-providers'] })
      setShowCreate(false)
      toast.success('Provider created successfully')
    },
    onError: () => toast.error('Failed to create provider'),
  })

  const updateMutation = useMutation({
    mutationFn: (id: number) => AdminProviderApi.update(id, editForm as Record<string, unknown>),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-providers'] })
      setEditingId(null)
      toast.success('Provider updated successfully')
    },
    onError: () => toast.error('Update failed'),
  })

  const activate = useMutation({
    mutationFn: (id: number) => AdminProviderApi.activate(id),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-providers'] })
      toast.success('Provider activated (will appear on landing page ticker)')
    },
  })

  const deactivate = useMutation({
    mutationFn: (id: number) => AdminProviderApi.deactivate(id),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-providers'] })
      toast.success('Provider deactivated')
    },
  })

  const reorderMutation = useMutation({
    mutationFn: (order: number[]) => AdminProviderApi.reorder(order),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-providers'] })
      toast.success('Partner display order updated')
    },
    onError: () => toast.error('Failed to update order'),
  })

  const resetCircuit = useMutation({
    mutationFn: (id: number) => AdminProviderApi.resetCircuit(id),
    onMutate: async (id: number) => {
      await qc.cancelQueries({ queryKey: ['admin-providers'] })
      const previous = qc.getQueryData(['admin-providers'])

      qc.setQueryData(['admin-providers'], (old: unknown) => {
        const patch = (arr: Provider[]) =>
          arr.map((p) =>
            p.id === id
              ? { ...p, circuit_open: false, consecutive_failures: 0, degraded: false, circuit_open_until: null }
              : p
          )
        if (Array.isArray(old)) return patch(old)
        if (old && typeof old === 'object' && 'data' in old && Array.isArray((old as { data: unknown }).data)) {
          return { ...(old as object), data: patch((old as { data: Provider[] }).data) }
        }
        return old
      })

      return { previous }
    },
    onError: (_err: unknown, _id: number, context: { previous: unknown } | undefined) => {
      if (context?.previous !== undefined) {
        qc.setQueryData(['admin-providers'], context.previous)
      }
      toast.error('Reset failed')
    },
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-providers'] })
      toast.success('Circuit reset — provider is healthy again')
    },
  })

  const addAccount = useMutation({
    mutationFn: () => AdminProviderApi.addAccount(selected!.id, accountForm as Record<string, unknown>),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-providers'] })
      setShowAccount(false)
      toast.success('Account added')
    },
    onError: () => toast.error('Failed'),
  })

  const handleMove = (index: number, direction: 'up' | 'down') => {
    const list = [...(providers as Provider[])]
    const targetIdx = direction === 'up' ? index - 1 : index + 1
    if (targetIdx < 0 || targetIdx >= list.length) return
    const temp = list[index]
    list[index] = list[targetIdx]
    list[targetIdx] = temp

    const ids = list.map((item) => item.id)
    reorderMutation.mutate(ids)
  }

  return (
    <div className="space-y-6">
      {/* Page Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold text-ink">Liquidity Providers &amp; Partners</h1>
          <p className="text-sm text-muted mt-0.5">
            Manage exchange liquidity providers, branding logos, and landing page partner ticker status.
          </p>
        </div>
        <div className="flex items-center gap-2">
          <button
            onClick={() => setShowCreate(!showCreate)}
            className="px-4 py-2 bg-ink text-white text-sm font-medium rounded-lg hover:bg-ink/90 transition-colors shadow-sm"
          >
            + Add Provider / Partner
          </button>
        </div>
      </div>

      {/* Info Callout */}
      <div className="bg-blue-50/70 border border-blue-200/80 rounded-xl p-4 flex items-start gap-3">
        <svg className="w-5 h-5 text-blue-600 shrink-0 mt-0.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
          <circle cx="12" cy="12" r="10"/>
          <path d="M12 16v-4M12 8h.01"/>
        </svg>
        <div className="text-xs text-blue-900 leading-relaxed">
          <p className="font-semibold text-blue-950">Landing Page Partner Showcase</p>
          Providers with <span className="font-bold">Active</span> status and <span className="font-bold">Production</span> tier automatically appear in the landing page partner marquee ticker (like ChangeNOW, SimpleSwap, Changelly, etc.). You can customize their logos, vector SVGs, and order using the controls below.
        </div>
      </div>

      {/* Create Provider Drawer / Form */}
      {showCreate && (
        <div className="bg-paper border border-paper2 rounded-xl p-6 space-y-4 shadow-sm animate-in fade-in duration-200">
          <div className="flex items-center justify-between border-b border-paper2 pb-3">
            <h3 className="font-semibold text-ink text-base">New Provider / Partner</h3>
            <button onClick={() => setShowCreate(false)} className="text-muted hover:text-ink text-sm">✕</button>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
            <div>
              <label className="text-xs font-medium text-ink mb-1 block">Identifier (slug, lowercase)</label>
              <input
                value={form.identifier}
                onChange={(e) => setForm((f) => ({ ...f, identifier: e.target.value.toLowerCase().trim() }))}
                placeholder="e.g. changenow"
                className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
              />
            </div>
            <div>
              <label className="text-xs font-medium text-ink mb-1 block">Legal / Display Name</label>
              <input
                value={form.legal_name}
                onChange={(e) => setForm((f) => ({ ...f, legal_name: e.target.value }))}
                placeholder="e.g. ChangeNOW"
                className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
              />
            </div>
            <div>
              <label className="text-xs font-medium text-ink mb-1 block">Website URL</label>
              <input
                value={form.website_url}
                onChange={(e) => setForm((f) => ({ ...f, website_url: e.target.value }))}
                placeholder="https://changenow.io"
                className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
              />
            </div>
            <div>
              <label className="text-xs font-medium text-ink mb-1 block">Logo Image URL</label>
              <input
                value={form.logo_url}
                onChange={(e) => setForm((f) => ({ ...f, logo_url: e.target.value }))}
                placeholder="https://.../logo.svg"
                className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
              />
            </div>
            <div>
              <label className="text-xs font-medium text-ink mb-1 block">Status</label>
              <select
                value={form.status}
                onChange={(e) => setForm((f) => ({ ...f, status: e.target.value }))}
                className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
              >
                {['candidate', 'approved', 'production', 'suspended'].map((s) => (
                  <option key={s} value={s}>{s}</option>
                ))}
              </select>
            </div>
            <div>
              <label className="text-xs font-medium text-ink mb-1 block">Risk Rating</label>
              <select
                value={form.risk_rating}
                onChange={(e) => setForm((f) => ({ ...f, risk_rating: e.target.value }))}
                className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
              >
                {['low', 'medium', 'high'].map((r) => (
                  <option key={r} value={r}>{r}</option>
                ))}
              </select>
            </div>
            <div>
              <label className="text-xs font-medium text-ink mb-1 block">Max Unsettled Exposure (USD)</label>
              <input
                value={form.max_unsettled_exposure}
                onChange={(e) => setForm((f) => ({ ...f, max_unsettled_exposure: e.target.value }))}
                className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
              />
            </div>
            <div>
              <label className="text-xs font-medium text-ink mb-1 block">Max Daily Volume (USD)</label>
              <input
                value={form.max_daily_volume}
                onChange={(e) => setForm((f) => ({ ...f, max_daily_volume: e.target.value }))}
                className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
              />
            </div>
            <div>
              <label className="text-xs font-medium text-ink mb-1 block">Sort Order</label>
              <input
                type="number"
                value={form.sort_order}
                onChange={(e) => setForm((f) => ({ ...f, sort_order: e.target.value }))}
                className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
              />
            </div>
          </div>

          <div>
            <label className="text-xs font-medium text-ink mb-1 block">Logo Vector SVG (Optional crisp inline SVG code)</label>
            <textarea
              value={form.logo_svg}
              onChange={(e) => setForm((f) => ({ ...f, logo_svg: e.target.value }))}
              placeholder="<svg ...>...</svg>"
              rows={2}
              className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-xs font-mono resize-none focus:outline-none focus:border-gold"
            />
          </div>

          <div>
            <label className="text-xs font-medium text-ink mb-1 block">Internal Notes</label>
            <textarea
              value={form.notes}
              onChange={(e) => setForm((f) => ({ ...f, notes: e.target.value }))}
              placeholder="Notes on partner agreement, liquidity parameters, or settlement notes..."
              rows={2}
              className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm resize-none focus:outline-none focus:border-gold"
            />
          </div>

          <div className="flex gap-2 pt-2">
            <button
              onClick={() => createMutation.mutate()}
              disabled={createMutation.isPending || !form.identifier || !form.legal_name}
              className="px-5 py-2 bg-gold text-ink text-sm rounded-lg font-medium hover:bg-gold/90 transition-colors disabled:opacity-50"
            >
              {createMutation.isPending ? 'Saving…' : 'Save Provider'}
            </button>
            <button
              onClick={() => setShowCreate(false)}
              className="px-4 py-2 bg-white border border-paper2 text-sm rounded-lg hover:bg-paper transition-colors"
            >
              Cancel
            </button>
          </div>
        </div>
      )}

      {/* Providers / Partners List */}
      {isLoading ? (
        <div className="space-y-4">
          {[1, 2, 3].map((i) => (
            <div key={i} className="animate-pulse h-28 bg-white rounded-xl border border-paper2" />
          ))}
        </div>
      ) : (
        <div className="grid gap-4">
          {(providers as Provider[]).map((p, idx) => {
            const isPartnerOnLanding = p.active && p.status === 'production' && p.is_partner_featured !== false

            return (
              <div key={p.id} className="bg-white rounded-xl border border-paper2 p-5 shadow-xs transition-shadow hover:shadow-sm">
                <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
                  {/* Left Info & Branding */}
                  <div className="flex items-start gap-4">
                    {/* Sort controls */}
                    <div className="flex flex-col gap-1 items-center shrink-0 pt-0.5">
                      <button
                        onClick={() => handleMove(idx, 'up')}
                        disabled={idx === 0 || reorderMutation.isPending}
                        title="Move Up in Partner ticker"
                        className="p-1 rounded text-muted hover:text-ink hover:bg-paper disabled:opacity-20 text-xs"
                      >
                        ▲
                      </button>
                      <span className="text-[10px] font-mono font-bold text-muted">{idx + 1}</span>
                      <button
                        onClick={() => handleMove(idx, 'down')}
                        disabled={idx === (providers as Provider[]).length - 1 || reorderMutation.isPending}
                        title="Move Down in Partner ticker"
                        className="p-1 rounded text-muted hover:text-ink hover:bg-paper disabled:opacity-20 text-xs"
                      >
                        ▼
                      </button>
                    </div>

                    {/* Logo Preview */}
                    <div className="shrink-0 pt-0.5">
                      <ProviderLogoPreview provider={p} />
                    </div>

                    {/* Details */}
                    <div className="space-y-1 min-w-0">
                      <div className="flex items-center gap-2 flex-wrap">
                        <h3 className="font-bold text-ink text-base">{p.legal_name}</h3>
                        <code className="text-xs bg-paper px-2 py-0.5 rounded font-mono text-muted">{p.identifier}</code>
                        <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${STATUS_COLOR[p.status] ?? 'bg-gray-100 text-gray-600'}`}>
                          {p.status}
                        </span>
                        <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${p.active ? 'bg-emerald-100 text-emerald-700' : 'bg-gray-100 text-gray-500'}`}>
                          {p.active ? 'Active' : 'Inactive'}
                        </span>

                        {isPartnerOnLanding && (
                          <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">
                            ★ Landing Partner
                          </span>
                        )}

                        <CircuitBadge
                          circuit_open={p.circuit_open}
                          circuit_open_until={p.circuit_open_until}
                          consecutive_failures={p.consecutive_failures}
                          degraded={p.degraded}
                        />

                        {p.is_routable && (
                          <span className="px-2 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-700">Routable</span>
                        )}
                      </div>

                      <div className="text-xs text-muted flex gap-x-4 gap-y-1 flex-wrap items-center">
                        {p.website_url && (
                          <a
                            href={p.website_url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="text-blue-600 hover:underline inline-flex items-center gap-0.5"
                          >
                            {p.website_url.replace(/^https?:\/\//, '')} ↗
                          </a>
                        )}
                        <span>Jurisdiction: {p.jurisdiction ?? '—'}</span>
                        <span>Risk: {p.risk_rating}</span>
                        <span>Max unsettled: ${Number(p.max_unsettled_exposure).toLocaleString()}</span>
                        <span>Max daily: ${Number(p.max_daily_volume).toLocaleString()}</span>
                        {p.sort_order !== undefined && <span>Order: #{p.sort_order}</span>}
                      </div>

                      {p.notes && <p className="text-xs text-muted italic line-clamp-1">{p.notes}</p>}
                    </div>
                  </div>

                  {/* Action Buttons */}
                  <div className="flex gap-2 shrink-0 flex-wrap items-center justify-end">
                    {p.active ? (
                      <button
                        onClick={() => deactivate.mutate(p.id)}
                        disabled={deactivate.isPending}
                        className="px-3 py-1.5 bg-gray-100 text-gray-700 text-xs font-medium rounded-lg hover:bg-gray-200 transition-colors"
                      >
                        Deactivate
                      </button>
                    ) : (
                      <button
                        onClick={() => activate.mutate(p.id)}
                        disabled={activate.isPending || !['approved', 'production'].includes(p.status)}
                        className="px-3 py-1.5 bg-emerald-600 text-white text-xs font-medium rounded-lg hover:bg-emerald-700 transition-colors disabled:opacity-40"
                      >
                        Activate Partner
                      </button>
                    )}

                    {(p.circuit_open || p.consecutive_failures > 0) && (
                      <button
                        onClick={() => resetCircuit.mutate(p.id)}
                        disabled={resetCircuit.isPending && resetCircuit.variables === p.id}
                        className="px-3 py-1.5 bg-yellow-500 text-white text-xs rounded-lg hover:bg-yellow-600 disabled:opacity-60 inline-flex items-center gap-1.5"
                      >
                        Reset Circuit
                      </button>
                    )}

                    <button
                      onClick={() => {
                        if (editingId === p.id) {
                          setEditingId(null)
                          return
                        }
                        setEditingId(p.id)
                        setEditForm({
                          legal_name: p.legal_name,
                          website_url: p.website_url ?? '',
                          logo_url: p.logo_url ?? '',
                          logo_svg: p.logo_svg ?? '',
                          sort_order: p.sort_order ?? 0,
                          is_partner_featured: p.is_partner_featured ?? true,
                          status: p.status,
                          risk_rating: p.risk_rating,
                          max_unsettled_exposure: p.max_unsettled_exposure,
                          max_daily_volume: p.max_daily_volume,
                          notes: p.notes ?? '',
                        })
                      }}
                      className="px-3 py-1.5 bg-blue-50 border border-blue-200 text-blue-700 text-xs font-medium rounded-lg hover:bg-blue-100 transition-colors"
                    >
                      {editingId === p.id ? 'Cancel' : 'Edit Partner'}
                    </button>

                    <button
                      onClick={() => {
                        setSelected(selected?.id === p.id ? null : p)
                        setShowAccount(false)
                      }}
                      className="px-3 py-1.5 border border-paper2 text-xs rounded-lg hover:bg-paper transition-colors"
                    >
                      {selected?.id === p.id ? 'Hide Accounts' : 'Accounts'}
                    </button>
                  </div>
                </div>

                {/* Inline Edit Form */}
                {editingId === p.id && (
                  <div className="mt-4 border-t border-paper2 pt-4 space-y-3 bg-paper/50 -mx-5 -mb-5 p-5 rounded-b-xl">
                    <p className="text-xs font-semibold text-muted uppercase tracking-wider">
                      Edit Provider / Partner Details
                    </p>

                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                      <div>
                        <label className="text-xs font-medium text-ink mb-1 block">Legal / Partner Name</label>
                        <input
                          value={(editForm.legal_name as string) ?? ''}
                          onChange={(e) => setEditForm((f) => ({ ...f, legal_name: e.target.value }))}
                          className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
                        />
                      </div>
                      <div>
                        <label className="text-xs font-medium text-ink mb-1 block">Website URL</label>
                        <input
                          value={(editForm.website_url as string) ?? ''}
                          onChange={(e) => setEditForm((f) => ({ ...f, website_url: e.target.value }))}
                          placeholder="https://..."
                          className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
                        />
                      </div>
                      <div>
                        <label className="text-xs font-medium text-ink mb-1 block">Logo Image URL</label>
                        <input
                          value={(editForm.logo_url as string) ?? ''}
                          onChange={(e) => setEditForm((f) => ({ ...f, logo_url: e.target.value }))}
                          placeholder="https://.../logo.svg"
                          className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
                        />
                      </div>
                      <div>
                        <label className="text-xs font-medium text-ink mb-1 block">Sort Order</label>
                        <input
                          type="number"
                          value={String(editForm.sort_order ?? 0)}
                          onChange={(e) => setEditForm((f) => ({ ...f, sort_order: parseInt(e.target.value) || 0 }))}
                          className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
                        />
                      </div>
                      <div>
                        <label className="text-xs font-medium text-ink mb-1 block">Status</label>
                        <select
                          value={(editForm.status as string) ?? ''}
                          onChange={(e) => setEditForm((f) => ({ ...f, status: e.target.value }))}
                          className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
                        >
                          {['candidate', 'approved', 'production', 'suspended'].map((s) => (
                            <option key={s} value={s}>{s}</option>
                          ))}
                        </select>
                      </div>
                      <div>
                        <label className="text-xs font-medium text-ink mb-1 block">Risk Rating</label>
                        <select
                          value={(editForm.risk_rating as string) ?? ''}
                          onChange={(e) => setEditForm((f) => ({ ...f, risk_rating: e.target.value }))}
                          className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
                        >
                          {['low', 'medium', 'high'].map((r) => (
                            <option key={r} value={r}>{r}</option>
                          ))}
                        </select>
                      </div>
                      <div>
                        <label className="text-xs font-medium text-ink mb-1 block">Max Unsettled (USD)</label>
                        <input
                          value={(editForm.max_unsettled_exposure as string) ?? ''}
                          onChange={(e) => setEditForm((f) => ({ ...f, max_unsettled_exposure: e.target.value }))}
                          className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
                        />
                      </div>
                      <div>
                        <label className="text-xs font-medium text-ink mb-1 block">Max Daily Vol. (USD)</label>
                        <input
                          value={(editForm.max_daily_volume as string) ?? ''}
                          onChange={(e) => setEditForm((f) => ({ ...f, max_daily_volume: e.target.value }))}
                          className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm focus:outline-none focus:border-gold"
                        />
                      </div>
                    </div>

                    <div>
                      <label className="text-xs font-medium text-ink mb-1 block">
                        Vector SVG Code (Optional inline SVG for ultra-sharp dark landing render)
                      </label>
                      <textarea
                        value={(editForm.logo_svg as string) ?? ''}
                        onChange={(e) => setEditForm((f) => ({ ...f, logo_svg: e.target.value }))}
                        placeholder="<svg ...>...</svg>"
                        rows={2}
                        className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-xs font-mono resize-none focus:outline-none focus:border-gold"
                      />
                    </div>

                    <div>
                      <label className="text-xs font-medium text-ink mb-1 block">Internal Notes</label>
                      <textarea
                        value={(editForm.notes as string) ?? ''}
                        onChange={(e) => setEditForm((f) => ({ ...f, notes: e.target.value }))}
                        placeholder="Notes"
                        rows={2}
                        className="w-full border border-paper2 bg-white rounded-lg px-3 py-2 text-sm resize-none focus:outline-none focus:border-gold"
                      />
                    </div>

                    <div className="flex gap-2 pt-2">
                      <button
                        onClick={() => updateMutation.mutate(p.id)}
                        disabled={updateMutation.isPending}
                        className="px-5 py-2 bg-gold text-ink text-sm rounded-lg font-medium hover:bg-gold/90 transition-colors"
                      >
                        {updateMutation.isPending ? 'Saving…' : 'Save Changes'}
                      </button>
                      <button
                        onClick={() => setEditingId(null)}
                        className="px-4 py-2 bg-white border border-paper2 text-sm rounded-lg hover:bg-paper transition-colors"
                      >
                        Cancel
                      </button>
                    </div>
                  </div>
                )}

                {/* Accounts Drawer */}
                {selected?.id === p.id && (
                  <div className="mt-4 border-t border-paper2 pt-4 space-y-3 bg-paper/30 -mx-5 -mb-5 p-5 rounded-b-xl">
                    <div className="flex items-center justify-between">
                      <p className="text-xs font-semibold text-muted uppercase tracking-wider">Provider Accounts &amp; API Keys</p>
                      <button
                        onClick={() => setShowAccount(!showAccount)}
                        className="text-xs px-2.5 py-1 bg-white border border-paper2 rounded-md hover:bg-paper font-medium"
                      >
                        + Add Account
                      </button>
                    </div>
                    {showAccount && (
                      <div className="bg-white rounded-lg p-4 space-y-3 border border-paper2">
                        <div className="grid grid-cols-2 gap-3">
                          <div>
                            <label className="text-xs text-muted mb-1 block">Environment</label>
                            <select
                              value={accountForm.environment}
                              onChange={(e) => setAccountForm((f) => ({ ...f, environment: e.target.value }))}
                              className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm"
                            >
                              <option value="sandbox">sandbox</option>
                              <option value="production">production</option>
                            </select>
                          </div>
                          <div>
                            <label className="text-xs text-muted mb-1 block">Credentials Ref</label>
                            <input
                              value={accountForm.credentials_ref}
                              onChange={(e) => setAccountForm((f) => ({ ...f, credentials_ref: e.target.value }))}
                              placeholder="e.g. CHANGENOW_API_KEY"
                              className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm"
                            />
                          </div>
                        </div>
                        <button
                          onClick={() => addAccount.mutate()}
                          disabled={addAccount.isPending}
                          className="px-3 py-1.5 bg-gold text-ink text-xs rounded-lg font-medium"
                        >
                          {addAccount.isPending ? 'Saving…' : 'Save Account'}
                        </button>
                      </div>
                    )}
                    {p.accounts?.map((acc) => (
                      <div key={acc.id} className="flex items-center justify-between bg-white rounded-lg px-3 py-2 text-sm border border-paper2">
                        <div className="space-y-0.5">
                          <div className="flex items-center gap-2">
                            <span className="font-medium text-ink capitalize">{acc.environment}</span>
                            <span className={`px-1.5 py-0.5 rounded text-[10px] ${acc.status === 'active' ? 'bg-emerald-100 text-emerald-700' : 'bg-red-50 text-red-600'}`}>
                              {acc.status}
                            </span>
                          </div>
                          {acc.credentials_ref && <p className="text-xs text-muted font-mono">{acc.credentials_ref}</p>}
                        </div>
                      </div>
                    ))}
                    {(!p.accounts || p.accounts.length === 0) && (
                      <p className="text-xs text-muted italic">No API accounts configured yet.</p>
                    )}
                  </div>
                )}
              </div>
            )
          })}
          {(providers as Provider[]).length === 0 && (
            <p className="text-center text-muted py-10 text-sm">No providers configured</p>
          )}
        </div>
      )}
    </div>
  )
}
