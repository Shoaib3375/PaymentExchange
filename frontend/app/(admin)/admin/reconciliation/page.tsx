'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminReconciliationApi } from '@/lib/api/admin'

type RecRun = { id: number; uuid: string; period_date: string; scope: string; status: string; total_checked: number; total_matched: number; total_breaks: number; total_warnings: number; notes: string | null; started_at: string; completed_at: string | null }
type RecItem = { id: number; reconciliation_run_id: number; reference_type: string; reference_id: number; break_type: string; status: string; expected_value: string | null; actual_value: string | null; difference: string | null; description: string; resolution_notes: string | null; resolved_by: number | null; resolved_at: string | null; created_at: string }
type Treasury = { unsettled_by_currency: { currency: string; total_unsettled: string; order_count: number }[]; open_reconciliation_breaks: number; failed_webhook_events: number }

const SCOPE_LABELS: Record<string, string> = {
  wallet_balance:              'Wallet Balance',
  ledger_invariant:            'Ledger Invariant',
  order_ledger:                'Order Ledger',
  provider_exposure:           'Provider Exposure',
  webhook_events:              'Webhooks',
  // M12 swap-specific scopes
  payout_missing:              'Payout Missing',
  provider_status_mismatch:    'Provider Status Mismatch',
  deposit_mismatch:            'Deposit Mismatch',
  settlement_pending_too_long: 'Settlement Pending Too Long',
}

export default function AdminReconciliationPage() {
  const qc = useQueryClient()
  const [tab, setTab] = useState<'runs' | 'items' | 'treasury'>('runs')
  const [selectedRun, setSelectedRun] = useState<RecRun | null>(null)
  const [selectedItem, setSelectedItem] = useState<RecItem | null>(null)
  const [resolutionNotes, setResolutionNotes] = useState('')
  const [triggerForm, setTriggerForm] = useState({ date: new Date().toISOString().slice(0, 10), scope: '', async: false })
  const [itemFilters, setItemFilters] = useState({ status: '', break_type: '' })

  const runsQ   = useQuery({ queryKey: ['recon-runs'], queryFn: () => AdminReconciliationApi.runs().then(r => r.data) })
  const itemsQ  = useQuery({ queryKey: ['recon-items', itemFilters], queryFn: () => AdminReconciliationApi.items({ ...itemFilters }).then(r => r.data) })
  const treasury = useQuery({ queryKey: ['recon-treasury'], queryFn: () => AdminReconciliationApi.treasury().then(r => r.data) })

  const runs: RecRun[] = runsQ.data?.data ?? runsQ.data ?? []
  const items: RecItem[] = itemsQ.data?.data ?? itemsQ.data ?? []
  const tData: Treasury | null = treasury.data ?? null

  const trigger = useMutation({
    mutationFn: () => AdminReconciliationApi.triggerRun(triggerForm),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['recon-runs'] }); toast.success('Reconciliation triggered') },
    onError: () => toast.error('Failed'),
  })
  const resolve = useMutation({
    mutationFn: ({ id }: { id: number }) => AdminReconciliationApi.resolveItem(id, resolutionNotes),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['recon-items'] }); setSelectedItem(null); toast.success('Resolved') },
    onError: () => toast.error('Failed'),
  })

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold text-ink">Reconciliation</h1>
        <p className="text-sm text-muted mt-0.5">Daily reconciliation runs, break analysis, and treasury position</p>
      </div>

      {/* Tabs */}
      <div className="flex gap-1 border-b border-paper2">
        {(['runs','items','treasury'] as const).map(t => (
          <button key={t} onClick={() => setTab(t)} className={`px-4 py-2 text-sm font-medium border-b-2 -mb-px transition-colors capitalize ${tab === t ? 'border-gold text-ink' : 'border-transparent text-muted hover:text-ink'}`}>{t}</button>
        ))}
      </div>

      {tab === 'runs' && (
        <div className="space-y-4">
          {/* Trigger */}
          <div className="bg-paper border border-paper2 rounded-xl p-4 flex flex-wrap gap-3 items-end">
            <div><label className="text-xs text-muted mb-1 block">Date</label>
              <input type="date" value={triggerForm.date} onChange={e => setTriggerForm(f => ({ ...f, date: e.target.value }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm" /></div>
            <div><label className="text-xs text-muted mb-1 block">Scope (optional)</label>
              <select value={triggerForm.scope} onChange={e => setTriggerForm(f => ({ ...f, scope: e.target.value }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm">
                <option value="">All scopes</option>
                {[
                  'wallet_balance','ledger_invariant','order_ledger','provider_exposure','webhook_events',
                  'payout_missing','provider_status_mismatch','deposit_mismatch','settlement_pending_too_long',
                ].map(s => <option key={s} value={s}>{SCOPE_LABELS[s] ?? s}</option>)}
              </select></div>
            <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={triggerForm.async} onChange={e => setTriggerForm(f => ({ ...f, async: e.target.checked }))} />Async (queue)</label>
            <button onClick={() => trigger.mutate()} disabled={trigger.isPending} className="px-4 py-2 bg-gold text-ink text-sm rounded-lg font-medium">
              {trigger.isPending ? 'Running…' : 'Run Reconciliation'}
            </button>
          </div>

          {runsQ.isLoading ? <div className="animate-pulse h-40 bg-paper2 rounded-xl" /> : (
            <div className="bg-white rounded-xl border border-paper2 overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="bg-paper border-b border-paper2">
                  <tr>{['Date','Scope','Status','Checked','Matched','Breaks','Warnings','Started','Actions'].map(h => (
                    <th key={h} className="px-4 py-3 text-left text-xs font-medium text-muted uppercase whitespace-nowrap">{h}</th>
                  ))}</tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {runs.map(r => (
                    <tr key={r.id} className="hover:bg-paper/50">
                      <td className="px-4 py-3 font-mono text-xs">{r.period_date}</td>
                      <td className="px-4 py-3 text-xs">{SCOPE_LABELS[r.scope] ?? r.scope}</td>
                      <td className="px-4 py-3">
                        <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${r.status === 'completed' ? 'bg-emerald-100 text-emerald-700' : r.status === 'failed' ? 'bg-red-100 text-red-700' : 'bg-yellow-50 text-yellow-700'}`}>{r.status}</span>
                      </td>
                      <td className="px-4 py-3 text-center text-xs">{r.total_checked}</td>
                      <td className="px-4 py-3 text-center text-xs text-emerald-700">{r.total_matched}</td>
                      <td className="px-4 py-3 text-center text-xs"><span className={r.total_breaks > 0 ? 'text-red-600 font-semibold' : 'text-muted'}>{r.total_breaks}</span></td>
                      <td className="px-4 py-3 text-center text-xs">{r.total_warnings}</td>
                      <td className="px-4 py-3 text-xs text-muted whitespace-nowrap">{new Date(r.started_at).toLocaleString()}</td>
                      <td className="px-4 py-3">
                        <button onClick={() => setSelectedRun(r === selectedRun ? null : r)} className="text-xs px-2 py-1 border border-paper2 rounded hover:bg-paper">Details</button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
              {runs.length === 0 && <p className="text-center text-muted py-10 text-sm">No runs yet</p>}
            </div>
          )}

          {selectedRun && (
            <div className="bg-paper border border-paper2 rounded-xl p-4 space-y-2 text-sm">
              <p className="font-semibold text-ink">Run #{selectedRun.id} — {selectedRun.scope}</p>
              {selectedRun.notes && <p className="text-muted text-xs">{selectedRun.notes}</p>}
              <p className="text-xs text-muted">Completed: {selectedRun.completed_at ? new Date(selectedRun.completed_at).toLocaleString() : 'In progress…'}</p>
            </div>
          )}
        </div>
      )}

      {tab === 'items' && (
        <div className="space-y-4">
          <div className="flex gap-2">
            <select value={itemFilters.status} onChange={e => setItemFilters(f => ({ ...f, status: e.target.value }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm">
              <option value="">All statuses</option>
              {['matched','timing_difference','investigation','adjustment_required','resolved'].map(s => <option key={s} value={s}>{s}</option>)}
            </select>
            <select value={itemFilters.break_type} onChange={e => setItemFilters(f => ({ ...f, break_type: e.target.value }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm">
              <option value="">All break types</option>
              {['missing_transaction','duplicate_transaction','amount_mismatch','wrong_asset','wrong_network','fee_mismatch','provider_timing','ledger_posting_missing','settlement_missing','wallet_drift','matched'].map(t => <option key={t} value={t}>{t}</option>)}
            </select>
          </div>

          {itemsQ.isLoading ? <div className="animate-pulse h-64 bg-paper2 rounded-xl" /> : (
            <div className="bg-white rounded-xl border border-paper2 overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="bg-paper border-b border-paper2">
                  <tr>{['Reference','Break Type','Status','Expected','Actual','Difference','Description','Actions'].map(h => (
                    <th key={h} className="px-4 py-3 text-left text-xs font-medium text-muted uppercase whitespace-nowrap">{h}</th>
                  ))}</tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {items.map(item => (
                    <tr key={item.id} className="hover:bg-paper/50">
                      <td className="px-4 py-3 text-xs font-mono">{item.reference_type}:{item.reference_id}</td>
                      <td className="px-4 py-3 text-xs font-mono">{item.break_type}</td>
                      <td className="px-4 py-3">
                        <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${item.status === 'resolved' ? 'bg-emerald-100 text-emerald-700' : item.status === 'investigation' ? 'bg-yellow-50 text-yellow-700' : item.status === 'adjustment_required' ? 'bg-red-100 text-red-700' : 'bg-gray-100 text-gray-500'}`}>{item.status}</span>
                      </td>
                      <td className="px-4 py-3 font-mono text-xs">{item.expected_value ?? '—'}</td>
                      <td className="px-4 py-3 font-mono text-xs">{item.actual_value ?? '—'}</td>
                      <td className="px-4 py-3 font-mono text-xs text-red-600">{item.difference ?? '—'}</td>
                      <td className="px-4 py-3 text-xs max-w-xs truncate">{item.description}</td>
                      <td className="px-4 py-3">
                        {item.status !== 'resolved' && (
                          <button onClick={() => setSelectedItem(item)} className="text-xs px-2 py-1 bg-emerald-50 border border-emerald-200 text-emerald-700 rounded hover:bg-emerald-100">Resolve</button>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
              {items.length === 0 && <p className="text-center text-muted py-10 text-sm">No open breaks — all clear</p>}
            </div>
          )}

          {selectedItem && (
            <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4" onClick={() => setSelectedItem(null)}>
              <div className="bg-white rounded-xl shadow-2xl p-6 max-w-lg w-full space-y-4" onClick={e => e.stopPropagation()}>
                <h2 className="font-bold text-ink">Resolve Break #{selectedItem.id}</h2>
                <p className="text-sm text-muted">{selectedItem.description}</p>
                <textarea value={resolutionNotes} onChange={e => setResolutionNotes(e.target.value)} placeholder="Resolution notes (required, min 10 chars)" rows={3} className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm resize-none" />
                <div className="flex gap-2">
                  <button onClick={() => resolve.mutate({ id: selectedItem.id })} disabled={resolve.isPending || resolutionNotes.length < 10} className="flex-1 py-2 bg-emerald-600 text-white rounded-lg text-sm font-medium disabled:opacity-40">
                    {resolve.isPending ? 'Saving…' : 'Mark Resolved'}
                  </button>
                  <button onClick={() => setSelectedItem(null)} className="px-4 py-2 border border-paper2 rounded-lg text-sm">Cancel</button>
                </div>
              </div>
            </div>
          )}
        </div>
      )}

      {tab === 'treasury' && (
        <div className="space-y-4">
          {treasury.isLoading ? <div className="animate-pulse h-40 bg-paper2 rounded-xl" /> : tData ? (
            <>
              <div className="grid grid-cols-2 gap-4">
                <div className="bg-white rounded-xl border border-paper2 p-5">
                  <p className="text-xs text-muted uppercase tracking-wider mb-1">Open Reconciliation Breaks</p>
                  <p className={`text-3xl font-bold ${tData.open_reconciliation_breaks > 0 ? 'text-red-600' : 'text-emerald-700'}`}>{tData.open_reconciliation_breaks}</p>
                </div>
                <div className="bg-white rounded-xl border border-paper2 p-5">
                  <p className="text-xs text-muted uppercase tracking-wider mb-1">Failed Webhook Events</p>
                  <p className={`text-3xl font-bold ${tData.failed_webhook_events > 0 ? 'text-yellow-600' : 'text-emerald-700'}`}>{tData.failed_webhook_events}</p>
                </div>
              </div>
              <div className="bg-white rounded-xl border border-paper2 p-5">
                <p className="text-sm font-semibold text-ink mb-3">Unsettled Orders by Currency</p>
                {tData.unsettled_by_currency.length === 0
                  ? <p className="text-sm text-muted">No unsettled orders</p>
                  : <table className="w-full text-sm">
                      <thead><tr>{['Currency','Unsettled Amount','Order Count'].map(h => <th key={h} className="pb-2 text-left text-xs font-medium text-muted">{h}</th>)}</tr></thead>
                      <tbody className="divide-y divide-paper2">
                        {tData.unsettled_by_currency.map(row => (
                          <tr key={row.currency}>
                            <td className="py-2 font-mono font-semibold text-ink">{row.currency}</td>
                            <td className="py-2 font-mono text-yellow-600">{row.total_unsettled}</td>
                            <td className="py-2 text-muted">{row.order_count}</td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                }
              </div>
            </>
          ) : null}
        </div>
      )}
    </div>
  )
}
