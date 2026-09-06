'use client'
import type { Order } from '@/lib/types'

export const STATUS_COLORS: Record<string, string> = {
  awaiting_deposit:           'bg-yellow-50 text-yellow-700 border-yellow-200',
  deposit_detected:           'bg-blue-50 text-blue-700 border-blue-200',
  deposit_confirmed:          'bg-blue-100 text-blue-800 border-blue-300',
  risk_review:                'bg-orange-50 text-orange-700 border-orange-200',
  provider_execution_pending: 'bg-blue-50 text-blue-700 border-blue-200',
  provider_executed:          'bg-blue-100 text-blue-800 border-blue-300',
  settlement_pending:         'bg-blue-50 text-blue-700 border-blue-200',
  completed:                  'bg-emerald-50 text-emerald-700 border-emerald-200',
  failed:                     'bg-red-50 text-red-700 border-red-200',
  cancelled:                  'bg-gray-50 text-gray-500 border-gray-200',
  refund_pending:             'bg-yellow-50 text-yellow-700 border-yellow-200',
  refunded:                   'bg-emerald-50 text-emerald-700 border-emerald-200',
}

export function StatusBadge({ status }: { status: Order['status'] }) {
  return (
    <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full border text-xs font-medium ${STATUS_COLORS[status] ?? 'bg-gray-50 text-gray-500 border-gray-200'}`}>
      {status.replace(/_/g, ' ')}
    </span>
  )
}

const PROVIDER_META: Record<string, { label: string; color: string }> = {
  changenow:  { label: 'ChangeNOW',  color: '#3B82F6' },
  changelly:  { label: 'Changelly',  color: '#F59E0B' },
  simpleswap: { label: 'SimpleSwap', color: '#10B981' },
}

export function ProviderBadge({ identifier }: { identifier?: string | null }) {
  if (!identifier) return null
  const meta = PROVIDER_META[identifier] ?? { label: identifier, color: '#6B7280' }
  return (
    <span
      className="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-full border text-[10px] font-mono font-semibold"
      style={{ color: meta.color, borderColor: meta.color + '40', background: meta.color + '12' }}
    >
      <span className="w-1 h-1 rounded-full" style={{ background: meta.color }} />
      {meta.label}
    </span>
  )
}
