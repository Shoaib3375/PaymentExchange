'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminRecoveryActionsApi } from '@/lib/api/admin'
import { ACTION_TYPE_LABELS } from '@/app/(app)/orders/_shared'
import type { RecoveryAction, RecoveryActionType } from '@/lib/types'

const ACTION_STATUS_COLORS: Record<string, string> = {
  pending:     'bg-yellow-50 text-yellow-700',
  in_progress: 'bg-blue-50 text-blue-700',
  completed:   'bg-emerald-100 text-emerald-700',
  failed:      'bg-red-100 text-red-700',
  cancelled:   'bg-gray-100 text-gray-500',
}

const ADMIN_ACTION_TYPES: RecoveryActionType[] = [
  'retry_payout_verification',
  'request_provider_refund',
  'verify_payout',
  'resume_from_hold',
  'resume_from_reconciliation',
  'mark_manual_review',
  'contact_provider',
  'mark_refunded',
  'force_complete',
  'retry_provider_status',
]

function CreateActionForm({ onClose }: { onClose: () => void }) {
  const qc = useQueryClient()
  const [form, setForm] = useState({
    order_uuid: '',
    action_type: 'retry_payout_verification' as RecoveryActionType,
    reason: '',
    target_status: 'provider_execution_pending',
    metadata_confirmed: false,
  })

  const create = useMutation({
    mutationFn: () => AdminRecoveryActionsApi.create({
      order_uuid:   form.order_uuid,
      action_type:  form.action_type,
      reason:       form.reason,
      target_status: ['resume_from_hold', 'resume_from_reconciliation'].includes(form.action_type) ? form.target_status : undefined,
      metadata: form.action_type === 'force_complete' ? { confirmed: form.metadata_confirmed } : undefined,
    }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['recovery-actions'] })
      toast.success('Action dispatched')
      onClose()
    },
    onError: (e: unknown) =>
      toast.error((e as { response?: { data?: { message?: string } } })?.response?.data?.message ?? 'Action failed'),
  })

  const needsTarget = ['resume_from_hold', 'resume_from_reconciliation'].includes(form.action_type)
  const needsConfirm = form.action_type === 'force_complete'

  return (
    <div className="bg-paper border border-paper2 rounded-xl p-5 space-y-4">
      <h3 className="font-semibold text-ink">New Recovery Action</h3>
      <div className="grid grid-cols-2 gap-4">
        <div>
          <label className="text-xs text-muted mb-1 block">Order UUID *</label>
          <input value={form.order_uuid} onChange={e => setForm(f => ({ ...f, order_uuid: e.target.value }))}
            placeholder="paste order UUID…"
            className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm font-mono" />
        </div>
        <div>
          <label className="text-xs text-muted mb-1 block">Action Type *</label>
          <select value={form.action_type} onChange={e => setForm(f => ({ ...f, action_type: e.target.value as RecoveryActionType }))}
            className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm">
            {ADMIN_ACTION_TYPES.map(t => <option key={t} value={t}>{ACTION_TYPE_LABELS[t] ?? t}</option>)}
          </select>
        </div>
        {needsTarget && (
          <div>
            <label className="text-xs text-muted mb-1 block">Target Status *</label>
            <select value={form.target_status} onChange={e => setForm(f => ({ ...f, target_status: e.target.value }))}
              className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm">
              {['provider_execution_pending', 'settlement_pending', 'payout_pending'].map(s =>
                <option key={s} value={s}>{s.replace(/_/g, ' ')}</option>)}
            </select>
          </div>
        )}
      </div>
      <div>
        <label className="text-xs text-muted mb-1 block">Reason * (min 10 characters)</label>
        <textarea value={form.reason} onChange={e => setForm(f => ({ ...f, reason: e.target.value }))}
          placeholder="Describe why this action is needed…" rows={3}
          className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm resize-none" />
      </div>
      {needsConfirm && (
        <label className="flex items-center gap-2 text-sm text-red-700 font-medium">
          <input type="checkbox" checked={form.metadata_confirmed} onChange={e => setForm(f => ({ ...f, metadata_confirmed: e.target.checked }))} />
          I understand this will force-complete the order regardless of payout verification
        </label>
      )}
      <div className="flex gap-2">
        <button onClick={() => create.mutate()}
          disabled={create.isPending || !form.order_uuid.trim() || form.reason.length < 10 || (needsConfirm && !form.metadata_confirmed)}
          className="px-4 py-2 bg-gold text-ink text-sm rounded-lg font-medium disabled:opacity-40">
          {create.isPending ? 'Dispatching…' : 'Dispatch Action'}
        </button>
        <button onClick={onClose} className="px-4 py-2 border border-paper2 text-sm rounded-lg">Cancel</button>
      </div>
    </div>
  )
}

export default function RecoveryActionsPage() {
  const [showCreate, setShowCreate] = useState(false)
  const [filters, setFilters] = useState({ action_type: '', status: '' })

  const { data, isLoading } = useQuery({
    queryKey: ['recovery-actions', filters],
    queryFn: () => AdminRecoveryActionsApi.list(filters).then(r => r.data),
    refetchInterval: 30_000,
  })
  const actions: RecoveryAction[] = data?.data ?? data ?? []

  const qc = useQueryClient()
  const cancel = useMutation({
    mutationFn: (uuid: string) => AdminRecoveryActionsApi.cancel(uuid),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['recovery-actions'] }); toast.success('Cancelled') },
    onError: () => toast.error('Failed'),
  })

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-2xl font-bold text-ink">Recovery Actions</h1>
          <p className="text-sm text-muted mt-0.5">Audit trail of every remediation step taken on swap orders</p>
        </div>
        <button onClick={() => setShowCreate(!showCreate)}
          className="px-4 py-2 bg-gold text-ink text-sm rounded-lg font-medium hover:opacity-90">
          + New Action
        </button>
      </div>

      {showCreate && <CreateActionForm onClose={() => setShowCreate(false)} />}

      <div className="flex gap-2">
        <select value={filters.action_type} onChange={e => setFilters(f => ({ ...f, action_type: e.target.value }))}
          className="border border-paper2 rounded-lg px-3 py-2 text-sm">
          <option value="">All action types</option>
          {ADMIN_ACTION_TYPES.map(t => <option key={t} value={t}>{ACTION_TYPE_LABELS[t] ?? t}</option>)}
        </select>
        <select value={filters.status} onChange={e => setFilters(f => ({ ...f, status: e.target.value }))}
          className="border border-paper2 rounded-lg px-3 py-2 text-sm">
          <option value="">All statuses</option>
          {['pending','in_progress','completed','failed','cancelled'].map(s =>
            <option key={s} value={s}>{s.replace(/_/g, ' ')}</option>)}
        </select>
      </div>

      {isLoading ? (
        <div className="animate-pulse h-64 bg-paper2 rounded-xl" />
      ) : (
        <div className="bg-white rounded-xl border border-paper2 overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="bg-paper border-b border-paper2">
              <tr>
                {['UUID','Order','Action','Status','Provider','Requested By','Result','Created','Actions'].map(h => (
                  <th key={h} className="px-4 py-3 text-left text-xs font-medium text-muted uppercase whitespace-nowrap">{h}</th>
                ))}
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {actions.map(a => (
                <tr key={a.uuid} className="hover:bg-paper/50">
                  <td className="px-4 py-3 font-mono text-xs text-muted">{a.uuid.slice(0, 8)}…</td>
                  <td className="px-4 py-3 font-mono text-xs">{a.order_uuid?.slice(0, 8) ?? '—'}</td>
                  <td className="px-4 py-3 text-xs">{ACTION_TYPE_LABELS[a.action_type] ?? a.action_type}</td>
                  <td className="px-4 py-3">
                    <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${ACTION_STATUS_COLORS[a.status] ?? 'bg-gray-100 text-gray-600'}`}>
                      {a.status.replace(/_/g, ' ')}
                    </span>
                  </td>
                  <td className="px-4 py-3 text-xs text-muted">{a.provider_identifier ?? '—'}</td>
                  <td className="px-4 py-3 text-xs text-muted">{a.requested_by ?? 'system'}</td>
                  <td className="px-4 py-3 text-xs max-w-xs truncate">{a.result ?? '—'}</td>
                  <td className="px-4 py-3 text-xs text-muted whitespace-nowrap">{new Date(a.created_at).toLocaleDateString()}</td>
                  <td className="px-4 py-3">
                    {['pending','in_progress'].includes(a.status) && (
                      <button onClick={() => cancel.mutate(a.uuid)} disabled={cancel.isPending}
                        className="text-xs px-2 py-1 bg-red-50 border border-red-200 text-red-600 rounded hover:bg-red-100">
                        Cancel
                      </button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          {actions.length === 0 && <p className="text-center text-muted py-10 text-sm">No recovery actions yet</p>}
        </div>
      )}
    </div>
  )
}
