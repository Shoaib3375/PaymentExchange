'use client'
import { useState, useEffect } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminProviderApi } from '@/lib/api/admin'

type Provider = {
  id: number; identifier: string; legal_name: string; jurisdiction: string | null
  status: string; risk_rating: string; contract_reference: string | null
  max_unsettled_exposure: string; max_daily_volume: string
  active: boolean; circuit_open: boolean; circuit_open_until: string | null
  consecutive_failures: number; degraded: boolean; is_routable: boolean; is_monitorable?: boolean; notes: string | null
  accounts: { id: number; environment: string; status: string; credentials_ref: string | null }[]
}

const STATUS_COLOR: Record<string, string> = {
  candidate: 'bg-gray-100 text-gray-600', approved: 'bg-blue-100 text-blue-700',
  production: 'bg-emerald-100 text-emerald-700', suspended: 'bg-red-100 text-red-700',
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

  // consecutive_failures > 0 but not degraded and not circuit_open
  return (
    <span className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-xs font-medium bg-orange-50 text-orange-700">
      <span className="w-1.5 h-1.5 rounded-full bg-orange-400 inline-block" />
      {consecutive_failures} failure{consecutive_failures !== 1 ? 's' : ''}
    </span>
  )
}

export default function AdminProvidersPage() {
  const qc = useQueryClient()
  const [selected, setSelected] = useState<Provider | null>(null)
  const [showCreate, setShowCreate] = useState(false)
  const [editingId, setEditingId] = useState<number | null>(null)
  const [form, setForm] = useState({ identifier: '', legal_name: '', jurisdiction: '', status: 'candidate', risk_rating: 'medium', contract_reference: '', max_unsettled_exposure: '500', max_daily_volume: '5000', notes: '' })
  const [editForm, setEditForm] = useState<Record<string, string>>({})
  const [showAccount, setShowAccount] = useState(false)
  const [accountForm, setAccountForm] = useState({ credentials_ref: '', environment: 'sandbox' })

  const { data: providers = [], isLoading } = useQuery({ queryKey: ['admin-providers'], queryFn: () => AdminProviderApi.list().then(r => r.data.data ?? r.data) })

  const createMutation = useMutation({
    mutationFn: () => AdminProviderApi.create(form as Record<string, unknown>),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-providers'] }); setShowCreate(false); toast.success('Provider created') },
    onError: () => toast.error('Failed'),
  })
  const updateMutation = useMutation({
    mutationFn: (id: number) => AdminProviderApi.update(id, editForm as Record<string, unknown>),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-providers'] }); setEditingId(null); toast.success('Provider updated') },
    onError: () => toast.error('Update failed'),
  })
  const activate   = useMutation({ mutationFn: (id: number) => AdminProviderApi.activate(id),     onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-providers'] }); toast.success('Activated') } })
  const deactivate = useMutation({ mutationFn: (id: number) => AdminProviderApi.deactivate(id),   onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-providers'] }); toast.success('Deactivated') } })

  const resetCircuit = useMutation({
    mutationFn: (id: number) => AdminProviderApi.resetCircuit(id),
    onMutate: async (id: number) => {
      await qc.cancelQueries({ queryKey: ['admin-providers'] })
      const previous = qc.getQueryData(['admin-providers'])

      // The cache may hold a bare Provider[] or an envelope { data: Provider[] }.
      // Normalise to array, patch, then put it back in the same shape.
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
        return old // unknown shape — leave untouched, invalidate will refresh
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
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-providers'] }); setShowAccount(false); toast.success('Account added') },
    onError: () => toast.error('Failed'),
  })

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-2xl font-bold text-ink">Liquidity Providers</h1>
          <p className="text-sm text-muted mt-0.5">Manage external exchange and settlement providers</p>
        </div>
        <button onClick={() => setShowCreate(!showCreate)} className="px-4 py-2 bg-ink text-white text-sm rounded-lg hover:bg-ink/90">+ Add Provider</button>
      </div>

      {showCreate && (
        <div className="bg-paper border border-paper2 rounded-xl p-6 space-y-4">
          <h3 className="font-semibold text-ink">New Provider</h3>
          <div className="grid grid-cols-2 gap-4">
            {[['identifier','Identifier (e.g. changenow)'],['legal_name','Legal Name'],['jurisdiction','Jurisdiction'],['contract_reference','Contract Reference'],['max_unsettled_exposure','Max Unsettled Exposure (USD)'],['max_daily_volume','Max Daily Volume (USD)']].map(([k,l]) => (
              <div key={k}><label className="text-xs text-muted mb-1 block">{l}</label>
                <input value={(form as Record<string,string>)[k]} onChange={e => setForm(f => ({ ...f, [k]: e.target.value }))} className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm" /></div>
            ))}
            <div><label className="text-xs text-muted mb-1 block">Status</label>
              <select value={form.status} onChange={e => setForm(f => ({ ...f, status: e.target.value }))} className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm">
                {['candidate','approved','production','suspended'].map(s => <option key={s} value={s}>{s}</option>)}
              </select></div>
            <div><label className="text-xs text-muted mb-1 block">Risk Rating</label>
              <select value={form.risk_rating} onChange={e => setForm(f => ({ ...f, risk_rating: e.target.value }))} className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm">
                {['low','medium','high'].map(r => <option key={r} value={r}>{r}</option>)}
              </select></div>
          </div>
          <textarea value={form.notes} onChange={e => setForm(f => ({ ...f, notes: e.target.value }))} placeholder="Notes" rows={2} className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm resize-none" />
          <div className="flex gap-2">
            <button onClick={() => createMutation.mutate()} disabled={createMutation.isPending} className="px-4 py-2 bg-gold text-ink text-sm rounded-lg font-medium">
              {createMutation.isPending ? 'Saving…' : 'Save'}
            </button>
            <button onClick={() => setShowCreate(false)} className="px-4 py-2 bg-paper border border-paper2 text-sm rounded-lg">Cancel</button>
          </div>
        </div>
      )}

      {isLoading ? <div className="animate-pulse h-64 bg-paper2 rounded-xl" /> : (
        <div className="grid gap-4">
          {(providers as Provider[]).map(p => (
            <div key={p.id} className="bg-white rounded-xl border border-paper2 p-5">
              <div className="flex items-start justify-between gap-4">
                <div className="space-y-1">
                  <div className="flex items-center gap-2 flex-wrap">
                    <h3 className="font-bold text-ink">{p.legal_name}</h3>
                    <code className="text-xs bg-paper px-2 py-0.5 rounded font-mono text-muted">{p.identifier}</code>
                    <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${STATUS_COLOR[p.status] ?? 'bg-gray-100 text-gray-600'}`}>{p.status}</span>
                    <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${p.active ? 'bg-emerald-100 text-emerald-700' : 'bg-gray-100 text-gray-500'}`}>{p.active ? 'Active' : 'Inactive'}</span>
                    <CircuitBadge
                      circuit_open={p.circuit_open}
                      circuit_open_until={p.circuit_open_until}
                      consecutive_failures={p.consecutive_failures}
                      degraded={p.degraded}
                    />
                    {p.is_routable && <span className="px-2 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-700">Routable</span>}
                    {p.circuit_open && <span className="px-2 py-0.5 rounded-full text-xs font-medium bg-yellow-50 text-yellow-700" title="Existing transactions are still monitored even when circuit is open">Monitoring Active</span>}
                  </div>
                  <div className="text-xs text-muted flex gap-4 flex-wrap">
                    <span>Jurisdiction: {p.jurisdiction ?? '—'}</span>
                    <span>Risk: {p.risk_rating}</span>
                    <span>Max unsettled: ${p.max_unsettled_exposure}</span>
                    <span>Max daily: ${p.max_daily_volume}</span>
                    <span>Failures: {p.consecutive_failures}</span>
                  </div>
                  {p.notes && <p className="text-xs text-muted italic">{p.notes}</p>}
                </div>
                <div className="flex gap-2 shrink-0 flex-wrap justify-end">
                  {p.active
                    ? <button onClick={() => deactivate.mutate(p.id)} className="px-3 py-1.5 bg-gray-100 text-gray-700 text-xs rounded-lg hover:bg-gray-200">Deactivate</button>
                    : <button onClick={() => activate.mutate(p.id)} disabled={!['approved','production'].includes(p.status)} className="px-3 py-1.5 bg-emerald-600 text-white text-xs rounded-lg hover:bg-emerald-700 disabled:opacity-40">Activate</button>
                  }
                  {(p.circuit_open || p.consecutive_failures > 0) && (
                    <button
                      onClick={() => resetCircuit.mutate(p.id)}
                      disabled={resetCircuit.isPending && resetCircuit.variables === p.id}
                      className="px-3 py-1.5 bg-yellow-500 text-white text-xs rounded-lg hover:bg-yellow-600 disabled:opacity-60 inline-flex items-center gap-1.5"
                    >
                      {resetCircuit.isPending && resetCircuit.variables === p.id ? (
                        <>
                          <svg className="animate-spin h-3 w-3 text-white" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                            <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
                            <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
                          </svg>
                          Resetting…
                        </>
                      ) : 'Reset Circuit'}
                    </button>
                  )}
                  <button onClick={() => {
                    if (editingId === p.id) { setEditingId(null); return }
                    setEditingId(p.id)
                    setEditForm({
                      status: p.status, risk_rating: p.risk_rating,
                      max_unsettled_exposure: p.max_unsettled_exposure,
                      max_daily_volume: p.max_daily_volume,
                      notes: p.notes ?? '',
                    })
                  }} className="px-3 py-1.5 bg-blue-50 border border-blue-200 text-blue-700 text-xs rounded-lg hover:bg-blue-100">
                    {editingId === p.id ? 'Cancel Edit' : 'Edit'}
                  </button>
                  <button onClick={() => { setSelected(p); setShowAccount(false) }} className="px-3 py-1.5 border border-paper2 text-xs rounded-lg hover:bg-paper">Accounts</button>
                </div>
              </div>

              {/* Inline Edit Form */}
              {editingId === p.id && (
                <div className="mt-4 border-t border-paper2 pt-4 space-y-3">
                  <p className="text-xs font-semibold text-muted uppercase tracking-wider">Edit Provider</p>
                  <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
                    <div>
                      <label className="text-xs text-muted mb-1 block">Status</label>
                      <select value={editForm.status ?? ''} onChange={e => setEditForm(f => ({ ...f, status: e.target.value }))} className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm">
                        {['candidate','approved','production','suspended'].map(s => <option key={s} value={s}>{s}</option>)}
                      </select>
                    </div>
                    <div>
                      <label className="text-xs text-muted mb-1 block">Risk Rating</label>
                      <select value={editForm.risk_rating ?? ''} onChange={e => setEditForm(f => ({ ...f, risk_rating: e.target.value }))} className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm">
                        {['low','medium','high'].map(r => <option key={r} value={r}>{r}</option>)}
                      </select>
                    </div>
                    <div>
                      <label className="text-xs text-muted mb-1 block">Max Unsettled (USD)</label>
                      <input value={editForm.max_unsettled_exposure ?? ''} onChange={e => setEditForm(f => ({ ...f, max_unsettled_exposure: e.target.value }))} className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm" />
                    </div>
                    <div>
                      <label className="text-xs text-muted mb-1 block">Max Daily Vol. (USD)</label>
                      <input value={editForm.max_daily_volume ?? ''} onChange={e => setEditForm(f => ({ ...f, max_daily_volume: e.target.value }))} className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm" />
                    </div>
                  </div>
                  <textarea value={editForm.notes ?? ''} onChange={e => setEditForm(f => ({ ...f, notes: e.target.value }))} placeholder="Notes" rows={2} className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm resize-none" />
                  <div className="flex gap-2">
                    <button onClick={() => updateMutation.mutate(p.id)} disabled={updateMutation.isPending} className="px-4 py-2 bg-gold text-ink text-sm rounded-lg font-medium">
                      {updateMutation.isPending ? 'Saving…' : 'Save Changes'}
                    </button>
                    <button onClick={() => setEditingId(null)} className="px-4 py-2 border border-paper2 text-sm rounded-lg">Cancel</button>
                  </div>
                </div>
              )}

              {/* Accounts */}
              {selected?.id === p.id && (
                <div className="mt-4 border-t border-paper2 pt-4 space-y-3">
                  <div className="flex items-center justify-between">
                    <p className="text-xs font-semibold text-muted uppercase tracking-wider">Provider Accounts</p>
                    <button onClick={() => setShowAccount(!showAccount)} className="text-xs px-2 py-1 border border-paper2 rounded hover:bg-paper">+ Add Account</button>
                  </div>
                  {showAccount && (
                    <div className="bg-paper rounded-lg p-4 space-y-3">
                      <div className="grid grid-cols-2 gap-3">
                        <div><label className="text-xs text-muted mb-1 block">Environment</label>
                          <select value={accountForm.environment} onChange={e => setAccountForm(f => ({ ...f, environment: e.target.value }))} className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm">
                            <option value="sandbox">sandbox</option>
                            <option value="production">production</option>
                          </select></div>
                        <div><label className="text-xs text-muted mb-1 block">Credentials Ref</label>
                          <input value={accountForm.credentials_ref} onChange={e => setAccountForm(f => ({ ...f, credentials_ref: e.target.value }))} placeholder="e.g. CHANGENOW_API_KEY" className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm" /></div>
                      </div>
                      <button onClick={() => addAccount.mutate()} disabled={addAccount.isPending} className="px-3 py-1.5 bg-gold text-ink text-xs rounded-lg font-medium">
                        {addAccount.isPending ? 'Saving…' : 'Save Account'}
                      </button>
                    </div>
                  )}
                  {p.accounts?.map(acc => (
                    <div key={acc.id} className="flex items-center justify-between bg-paper rounded-lg px-3 py-2 text-sm">
                      <div className="space-y-0.5">
                        <div className="flex items-center gap-2">
                          <span className="font-medium text-ink capitalize">{acc.environment}</span>
                          <span className={`px-1.5 py-0.5 rounded text-[10px] ${acc.status === 'active' ? 'bg-emerald-100 text-emerald-700' : 'bg-red-50 text-red-600'}`}>{acc.status}</span>
                        </div>
                        {acc.credentials_ref && <p className="text-xs text-muted font-mono">{acc.credentials_ref}</p>}
                      </div>
                    </div>
                  ))}
                </div>
              )}
            </div>
          ))}
          {(providers as Provider[]).length === 0 && <p className="text-center text-muted py-10 text-sm">No providers configured</p>}
        </div>
      )}
    </div>
  )
}
