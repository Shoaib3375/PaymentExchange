'use client'
import { useState, useRef } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminSubscriptionServiceApi, AdminSubscriptionPlanApi } from '@/lib/api/admin'
import { TableRowSkeleton } from '@/components/shared/Skeleton'
import { getStorageUrl } from '@/lib/utils'
import type { SubscriptionService, SubscriptionPlan } from '@/lib/types'

const CATEGORIES = ['ai', 'streaming', 'music', 'software', 'cloud', 'social']
const CAT_LABELS: Record<string, string> = { ai: 'AI Tools', streaming: 'Streaming', music: 'Music', software: 'Software', cloud: 'Cloud & Storage', social: 'Social' }

const EMPTY_SERVICE = { name: '', provider: '', category: 'ai', badge: '', color: '#12212B', description: '', status: 'active', sort_order: 0 }
const EMPTY_PLAN = { label: '', tier: '', duration_months: 1, price_usd: '', is_popular: false, status: 'active', sort_order: 0 }

// ── Service Form (full-page) ──────────────────────────────────────────────────
function ServiceForm({ editService, onBack, onSaved }: {
  editService: SubscriptionService | null
  onBack: () => void
  onSaved: () => void
}) {
  const [form, setForm] = useState(editService ? {
    name: editService.name, provider: editService.provider, category: editService.category,
    badge: editService.badge, color: editService.color, description: editService.description ?? '',
    status: editService.status, sort_order: editService.sort_order,
  } : { ...EMPTY_SERVICE })
  const [imageFile, setImageFile] = useState<File | null>(null)
  const imgRef = useRef<HTMLInputElement>(null)

  const set = (k: string, v: unknown) => setForm((f) => ({ ...f, [k]: v }))

  const save = useMutation({
    mutationFn: () => {
      const fd = new FormData()
      Object.entries(form).forEach(([k, v]) => fd.append(k, String(v)))
      if (imageFile) fd.append('image', imageFile)
      if (editService) fd.append('_method', 'PUT')
      return editService
        ? AdminSubscriptionServiceApi.update(String(editService.id), fd)
        : AdminSubscriptionServiceApi.create(fd)
    },
    onSuccess: () => { toast.success(editService ? 'Service updated' : 'Service created'); onSaved() },
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Save failed'),
  })

  const inp = 'w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold'

  return (
    <div className="bg-paper min-h-[calc(100vh-80px)] -mx-4 sm:-mx-8 -my-6 p-4 sm:p-8">
      <div className="flex items-center justify-between mb-6 bg-white p-4 rounded-lg border border-paper2">
        <h1 className="font-display text-xl font-semibold">{editService ? 'Edit Service' : 'Add Service'}</h1>
        <button onClick={onBack} className="flex items-center gap-1.5 border border-paper2 bg-white px-3 py-1.5 rounded text-sm hover:bg-paper transition-colors font-medium">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M15 18l-6-6 6-6"/></svg> Back
        </button>
      </div>

      <div className="grid grid-cols-1 xl:grid-cols-4 gap-6">
        {/* Image */}
        <div className="xl:col-span-1 bg-white border border-paper2 rounded-lg p-5">
          <label className="block text-xs font-semibold mb-2">Service Image</label>
          <div onClick={() => imgRef.current?.click()}
            className="border-2 border-dashed border-paper2 rounded-lg aspect-square flex items-center justify-center cursor-pointer hover:border-gold/50 transition-colors overflow-hidden">
            {imageFile ? (
              <img src={URL.createObjectURL(imageFile)} alt="preview" className="w-full h-full object-cover" />
            ) : editService?.image_path ? (
              <img src={getStorageUrl(editService.image_path)} alt={editService.name} className="w-full h-full object-cover" />
            ) : (
              <div className="text-center p-4">
                <div className="w-12 h-12 rounded-lg flex items-center justify-center font-display font-bold text-white text-lg mx-auto mb-2" style={{ background: form.color }}>{form.badge || '?'}</div>
                <p className="text-xs text-muted">Click to upload image</p>
              </div>
            )}
          </div>
          <input ref={imgRef} type="file" accept="image/*" className="hidden" onChange={(e) => setImageFile(e.target.files?.[0] ?? null)} />
          <p className="text-[11px] text-muted mt-2">PNG, JPG, WebP — max 2MB</p>
        </div>

        {/* Fields */}
        <div className="xl:col-span-3 bg-white border border-paper2 rounded-lg p-5 grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label className="block text-xs font-semibold mb-1">Service Name <span className="text-brick">*</span></label>
            <input type="text" value={form.name} onChange={(e) => set('name', e.target.value)} className={inp} placeholder="e.g. ChatGPT Plus" />
          </div>
          <div>
            <label className="block text-xs font-semibold mb-1">Provider <span className="text-brick">*</span></label>
            <input type="text" value={form.provider} onChange={(e) => set('provider', e.target.value)} className={inp} placeholder="e.g. OpenAI" />
          </div>
          <div>
            <label className="block text-xs font-semibold mb-1">Category <span className="text-brick">*</span></label>
            <select value={form.category} onChange={(e) => set('category', e.target.value)} className={`${inp} bg-white`}>
              {CATEGORIES.map((c) => <option key={c} value={c}>{CAT_LABELS[c]}</option>)}
            </select>
          </div>
          <div>
            <label className="block text-xs font-semibold mb-1">Badge Text <span className="text-brick">*</span></label>
            <input type="text" value={form.badge} onChange={(e) => set('badge', e.target.value)} className={inp} placeholder="e.g. GPT, N, S" maxLength={10} />
          </div>
          <div>
            <label className="block text-xs font-semibold mb-1">Badge Color <span className="text-brick">*</span></label>
            <div className="flex gap-2">
              <input type="color" value={form.color} onChange={(e) => set('color', e.target.value)} className="w-10 h-10 rounded border border-paper2 cursor-pointer p-0.5" />
              <input type="text" value={form.color} onChange={(e) => set('color', e.target.value)} className={`${inp} font-mono flex-1`} placeholder="#12212B" />
            </div>
          </div>
          <div>
            <label className="block text-xs font-semibold mb-1">Sort Order</label>
            <input type="number" value={form.sort_order} onChange={(e) => set('sort_order', Number(e.target.value))} className={inp} min={0} />
          </div>
          <div className="md:col-span-2">
            <label className="block text-xs font-semibold mb-1">Description</label>
            <textarea value={form.description} onChange={(e) => set('description', e.target.value)} rows={2} className={`${inp} resize-none`} placeholder="Short description shown on the card…" />
          </div>
          <div>
            <label className="block text-xs font-semibold mb-1">Status</label>
            <select value={form.status} onChange={(e) => set('status', e.target.value)} className={`${inp} bg-white`}>
              <option value="active">Active</option>
              <option value="disabled">Disabled</option>
            </select>
          </div>
        </div>
      </div>

      <div className="mt-6 flex justify-end gap-3 pb-8">
        <button onClick={onBack} className="border border-paper2 bg-white text-sm font-medium px-6 py-2.5 rounded-md hover:bg-paper transition-colors">Cancel</button>
        <button onClick={() => save.mutate()} disabled={save.isPending || !form.name || !form.provider || !form.badge}
          className="bg-ink text-white text-sm font-medium px-8 py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60 flex items-center gap-2">
          {save.isPending && <svg className="animate-spin h-4 w-4" viewBox="0 0 24 24"><circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" fill="none"/><path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/></svg>}
          {save.isPending ? 'Saving…' : 'Save Service'}
        </button>
      </div>
    </div>
  )
}

// ── Plan row ──────────────────────────────────────────────────────────────────
function PlanRow({ plan, serviceId, onSaved }: { plan: SubscriptionPlan; serviceId: string; onSaved: () => void }) {
  const qc = useQueryClient()
  const [editing, setEditing] = useState(false)
  const [form, setForm] = useState({ label: plan.label, tier: plan.tier ?? '', duration_months: plan.duration_months, price_usd: plan.price_usd, is_popular: plan.is_popular, status: plan.status, sort_order: plan.sort_order })

  const update = useMutation({
    mutationFn: () => AdminSubscriptionPlanApi.update(serviceId, String(plan.id), { ...form, price_usd: Number(form.price_usd) }),
    onSuccess: () => { toast.success('Plan updated'); setEditing(false); onSaved() },
    onError: () => toast.error('Update failed'),
  })

  const destroy = useMutation({
    mutationFn: () => AdminSubscriptionPlanApi.destroy(serviceId, String(plan.id)),
    onSuccess: () => { toast.success('Plan deleted'); onSaved() },
    onError: () => toast.error('Delete failed'),
  })

  const inp = 'border border-paper2 rounded px-2 py-1.5 text-sm outline-none focus:border-gold w-full'

  if (editing) {
    return (
      <tr className="bg-paper/50">
        <td className="px-4 py-2"><input value={form.label} onChange={(e) => setForm((f) => ({ ...f, label: e.target.value }))} className={inp} placeholder="Label" /></td>
        <td className="px-4 py-2"><input value={form.tier} onChange={(e) => setForm((f) => ({ ...f, tier: e.target.value }))} className={inp} placeholder="basic / pro / max…" /></td>
        <td className="px-4 py-2"><input type="number" value={form.duration_months} onChange={(e) => setForm((f) => ({ ...f, duration_months: Number(e.target.value) }))} className={inp} min={1} /></td>
        <td className="px-4 py-2"><input type="number" value={form.price_usd} onChange={(e) => setForm((f) => ({ ...f, price_usd: e.target.value }))} className={inp} step="0.01" /></td>
        <td className="px-4 py-2 text-center"><input type="checkbox" checked={form.is_popular} onChange={(e) => setForm((f) => ({ ...f, is_popular: e.target.checked }))} className="accent-gold w-4 h-4" /></td>
        <td className="px-4 py-2">
          <select value={form.status} onChange={(e) => setForm((f) => ({ ...f, status: e.target.value as 'active' | 'disabled' }))} className={`${inp} bg-white`}>
            <option value="active">Active</option>
            <option value="disabled">Disabled</option>
          </select>
        </td>
        <td className="px-4 py-2 text-right whitespace-nowrap space-x-2">
          <button onClick={() => update.mutate()} disabled={update.isPending} className="text-xs font-medium text-emerald hover:underline">Save</button>
          <button onClick={() => setEditing(false)} className="text-xs font-medium text-muted hover:underline">Cancel</button>
        </td>
      </tr>
    )
  }

  return (
    <tr className="hover:bg-paper/50">
      <td className="px-4 py-3 font-medium">{plan.label}</td>
      <td className="px-4 py-3 text-muted capitalize">{plan.tier || '—'}</td>
      <td className="px-4 py-3 font-mono">{plan.duration_months}mo</td>
      <td className="px-4 py-3 font-mono font-semibold">${Number(plan.price_usd).toFixed(2)}</td>
      <td className="px-4 py-3 text-center">{plan.is_popular && <span className="text-[10px] bg-gold text-ink font-mono font-semibold px-1.5 py-0.5 rounded">Popular</span>}</td>
      <td className="px-4 py-3">
        <span className={`text-xs font-medium px-2 py-0.5 rounded-full ${plan.status === 'active' ? 'bg-emerald/15 text-emerald' : 'bg-brick/15 text-brick'}`}>{plan.status}</span>
      </td>
      <td className="px-4 py-3 text-right whitespace-nowrap space-x-2">
        <button onClick={() => setEditing(true)} className="text-xs font-medium text-ink hover:underline">Edit</button>
        <button onClick={() => { if (confirm('Delete this plan?')) destroy.mutate() }} className="text-xs font-medium text-brick hover:underline">Delete</button>
      </td>
    </tr>
  )
}

// ── Plans drawer ──────────────────────────────────────────────────────────────
function PlansDrawer({ service, onClose }: { service: SubscriptionService; onClose: () => void }) {
  const qc = useQueryClient()
  const [newPlan, setNewPlan] = useState({ ...EMPTY_PLAN })
  const [showAdd, setShowAdd] = useState(false)

  const { data, isLoading, refetch } = useQuery({
    queryKey: ['admin-sub-service-plans', service.id],
    queryFn: () => AdminSubscriptionServiceApi.list().then((r) => {
      const list: SubscriptionService[] = r.data.data ?? r.data
      return list.find((s) => s.id === service.id)?.plans ?? []
    }),
  })

  const plans: SubscriptionPlan[] = Array.isArray(data) ? data : []

  const addPlan = useMutation({
    mutationFn: () => AdminSubscriptionPlanApi.create(String(service.id), { ...newPlan, price_usd: Number(newPlan.price_usd), duration_months: Number(newPlan.duration_months) }),
    onSuccess: () => {
      toast.success('Plan added')
      setNewPlan({ ...EMPTY_PLAN })
      setShowAdd(false)
      refetch()
      qc.invalidateQueries({ queryKey: ['admin-subscription-services'] })
    },
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Failed to add plan'),
  })

  const inp = 'border border-paper2 rounded px-2 py-1.5 text-sm outline-none focus:border-gold w-full'

  return (
    <>
      <div className="fixed inset-0 bg-ink/40 z-40" onClick={onClose} />
      <div className="fixed inset-y-0 right-0 z-50 w-full max-w-2xl bg-white shadow-2xl flex flex-col">
        <div className="flex items-center justify-between px-6 py-4 border-b border-paper2 shrink-0">
          <div className="flex items-center gap-3">
            <span className="w-9 h-9 rounded-lg flex items-center justify-center font-display font-semibold text-white text-sm" style={{ background: service.color }}>{service.badge}</span>
            <div>
              <p className="font-display font-semibold">{service.name}</p>
              <p className="text-xs text-muted">Manage plans</p>
            </div>
          </div>
          <button onClick={onClose} className="p-1.5 rounded-md hover:bg-paper2 transition-colors">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M18 6L6 18M6 6l12 12"/></svg>
          </button>
        </div>

        <div className="flex-1 overflow-y-auto">
          <div className="overflow-x-auto">
            <table className="w-full text-sm min-w-[600px]">
              <thead className="bg-paper border-b border-paper2">
                <tr>
                  {['Label', 'Tier', 'Duration', 'Price (USD)', 'Popular', 'Status', ''].map((h) => (
                    <th key={h} className="text-left px-4 py-3 text-xs text-muted uppercase tracking-wide font-medium">{h}</th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-paper2">
                {isLoading
                  ? Array.from({ length: 3 }).map((_, i) => (
                      <tr key={i}><td colSpan={7} className="px-4 py-3"><div className="h-5 bg-paper2 rounded animate-pulse" /></td></tr>
                    ))
                  : plans.length === 0
                    ? <tr><td colSpan={7} className="px-4 py-8 text-center text-sm text-muted">No plans yet. Add one below.</td></tr>
                    : plans.map((p) => (
                        <PlanRow key={p.id} plan={p} serviceId={String(service.id)} onSaved={() => { refetch(); qc.invalidateQueries({ queryKey: ['admin-subscription-services'] }) }} />
                      ))
                }

                {/* Add new plan inline */}
                {showAdd && (
                  <tr className="bg-emerald/5">
                    <td className="px-4 py-2"><input value={newPlan.label} onChange={(e) => setNewPlan((f) => ({ ...f, label: e.target.value }))} className={inp} placeholder="e.g. Pro — 1 Month" /></td>
                    <td className="px-4 py-2"><input value={newPlan.tier} onChange={(e) => setNewPlan((f) => ({ ...f, tier: e.target.value }))} className={inp} placeholder="pro" /></td>
                    <td className="px-4 py-2"><input type="number" value={newPlan.duration_months} onChange={(e) => setNewPlan((f) => ({ ...f, duration_months: Number(e.target.value) }))} className={inp} min={1} /></td>
                    <td className="px-4 py-2"><input type="number" value={newPlan.price_usd} onChange={(e) => setNewPlan((f) => ({ ...f, price_usd: e.target.value }))} className={inp} step="0.01" placeholder="0.00" /></td>
                    <td className="px-4 py-2 text-center"><input type="checkbox" checked={newPlan.is_popular} onChange={(e) => setNewPlan((f) => ({ ...f, is_popular: e.target.checked }))} className="accent-gold w-4 h-4" /></td>
                    <td className="px-4 py-2">
                      <select value={newPlan.status} onChange={(e) => setNewPlan((f) => ({ ...f, status: e.target.value }))} className={`${inp} bg-white`}>
                        <option value="active">Active</option>
                        <option value="disabled">Disabled</option>
                      </select>
                    </td>
                    <td className="px-4 py-2 text-right whitespace-nowrap space-x-2">
                      <button onClick={() => addPlan.mutate()} disabled={addPlan.isPending || !newPlan.label || !newPlan.price_usd}
                        className="text-xs font-medium text-emerald hover:underline disabled:opacity-50">Save</button>
                      <button onClick={() => setShowAdd(false)} className="text-xs font-medium text-muted hover:underline">Cancel</button>
                    </td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
        </div>

        <div className="px-6 py-4 border-t border-paper2 shrink-0">
          {!showAdd && (
            <button onClick={() => setShowAdd(true)}
              className="flex items-center gap-1.5 bg-ink text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M12 5v14M5 12h14"/></svg>
              Add Plan
            </button>
          )}
        </div>
      </div>
    </>
  )
}

// ── Main page ─────────────────────────────────────────────────────────────────
export default function AdminSubscriptionCatalogPage() {
  const qc = useQueryClient()
  const [view, setView] = useState<'list' | 'form'>('list')
  const [editService, setEditService] = useState<SubscriptionService | null>(null)
  const [plansService, setPlansService] = useState<SubscriptionService | null>(null)

  const { data, isLoading } = useQuery({
    queryKey: ['admin-subscription-services'],
    queryFn: () => AdminSubscriptionServiceApi.list().then((r) => r.data.data ?? r.data),
  })

  const destroy = useMutation({
    mutationFn: (id: string) => AdminSubscriptionServiceApi.destroy(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-subscription-services'] }); toast.success('Service deleted') },
    onError: () => toast.error('Delete failed'),
  })

  const services: SubscriptionService[] = Array.isArray(data) ? data : []

  if (view === 'form') {
    return (
      <ServiceForm
        editService={editService}
        onBack={() => { setView('list'); setEditService(null) }}
        onSaved={() => { setView('list'); setEditService(null); qc.invalidateQueries({ queryKey: ['admin-subscription-services'] }) }}
      />
    )
  }

  return (
    <>
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Subscription Catalog</h1>
          <p className="text-sm text-muted mt-0.5">Manage services and their subscription plans shown to users.</p>
        </div>
        <button onClick={() => { setEditService(null); setView('form') }}
          className="flex items-center gap-1.5 bg-ink text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors self-start">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M12 5v14M5 12h14"/></svg>
          Add Service
        </button>
      </div>

      <div className="bg-white border border-paper2 rounded-lg overflow-hidden mt-4">
        <div className="overflow-x-auto">
          <table className="w-full text-sm min-w-[800px]">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2 bg-paper">
                {['Service', 'Category', 'Plans', 'Sort', 'Status', ''].map((h) => (
                  <th key={h} className="font-medium px-5 py-3">{h}</th>
                ))}
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading
                ? Array.from({ length: 5 }).map((_, i) => <TableRowSkeleton key={i} cols={6} />)
                : services.length === 0
                  ? <tr><td colSpan={6} className="px-5 py-10 text-center text-sm text-muted">No services yet. Add one to get started.</td></tr>
                  : services.map((s) => (
                      <tr key={s.id} className="hover:bg-paper/50">
                        <td className="px-5 py-3">
                          <div className="flex items-center gap-3">
                            <span className="w-9 h-9 rounded-lg flex items-center justify-center font-display font-semibold text-white text-xs shrink-0" style={{ background: s.color }}>{s.badge}</span>
                            <div>
                              <p className="font-medium">{s.name}</p>
                              <p className="text-xs text-muted">{s.provider}</p>
                            </div>
                          </div>
                        </td>
                        <td className="px-5 py-3">
                          <span className="text-xs border border-muted/30 rounded px-2 py-0.5 text-muted capitalize">{CAT_LABELS[s.category] ?? s.category}</span>
                        </td>
                        <td className="px-5 py-3">
                          <button onClick={() => setPlansService(s)}
                            className="flex items-center gap-1.5 text-sm font-medium text-emerald hover:underline">
                            {s.plans?.length ?? 0} plans
                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M9 18l6-6-6-6"/></svg>
                          </button>
                        </td>
                        <td className="px-5 py-3 font-mono text-muted">{s.sort_order}</td>
                        <td className="px-5 py-3">
                          <span className={`text-xs font-medium px-2 py-0.5 rounded-full ${s.status === 'active' ? 'bg-emerald/15 text-emerald' : 'bg-brick/15 text-brick'}`}>{s.status}</span>
                        </td>
                        <td className="px-5 py-3 text-right whitespace-nowrap space-x-3">
                          <button onClick={() => setPlansService(s)} className="text-xs font-medium text-ink hover:underline">Plans</button>
                          <button onClick={() => { setEditService(s); setView('form') }} className="text-xs font-medium text-ink hover:underline">Edit</button>
                          <button onClick={() => { if (confirm(`Delete ${s.name}?`)) destroy.mutate(String(s.id)) }} className="text-xs font-medium text-brick hover:underline">Delete</button>
                        </td>
                      </tr>
                    ))
              }
            </tbody>
          </table>
        </div>
      </div>

      {plansService && <PlansDrawer service={plansService} onClose={() => setPlansService(null)} />}
    </>
  )
}
