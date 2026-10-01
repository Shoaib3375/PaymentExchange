'use client'
import type { Order } from '@/lib/types'

// All M6–M18 statuses included
export const STATUS_COLORS: Record<string, string> = {
  awaiting_deposit:            'bg-yellow-50 text-yellow-700 border-yellow-200',
  deposit_detected:            'bg-blue-50 text-blue-700 border-blue-200',
  deposit_confirmed:           'bg-blue-100 text-blue-800 border-blue-300',
  risk_review:                 'bg-orange-50 text-orange-700 border-orange-200',
  provider_execution_pending:  'bg-blue-50 text-blue-700 border-blue-200',
  provider_executed:           'bg-blue-100 text-blue-800 border-blue-300',
  settlement_pending:          'bg-purple-50 text-purple-700 border-purple-200',
  payout_pending:              'bg-purple-100 text-purple-800 border-purple-300',
  payout_verified:             'bg-emerald-50 text-emerald-700 border-emerald-200',
  completed:                   'bg-emerald-100 text-emerald-800 border-emerald-300',
  failed:                      'bg-red-50 text-red-700 border-red-200',
  cancelled:                   'bg-gray-50 text-gray-500 border-gray-200',
  refund_pending:              'bg-yellow-50 text-yellow-700 border-yellow-200',
  refunded:                    'bg-emerald-50 text-emerald-700 border-emerald-200',
  provider_hold:               'bg-orange-100 text-orange-800 border-orange-300',
  amount_mismatch:             'bg-red-50 text-red-700 border-red-200',
  reconciliation_required:     'bg-orange-50 text-orange-700 border-orange-200',
}

/**
 * Customer-friendly labels (M8/M11/M12 spec).
 * Never expose technical backend state names to the customer.
 */
export const CUSTOMER_STATUS_LABELS: Record<string, string> = {
  awaiting_deposit:            'Waiting for payment',
  deposit_detected:            'Payment detected',
  deposit_confirmed:           'Payment confirmed',
  risk_review:                 'Under review',
  provider_execution_pending:  'Processing swap',
  provider_executed:           'Swap executed',
  settlement_pending:          'Sending funds',
  payout_pending:              'Verifying payout',   // M11
  payout_verified:             'Payout confirmed',   // M11
  completed:                   'Completed',
  failed:                      'Failed',
  cancelled:                   'Cancelled',
  refund_pending:              'Refund in progress',
  refunded:                    'Refunded',
  provider_hold:               'Temporarily held',    // M6 — customer-friendly
  amount_mismatch:             'Payment amount issue', // M9
  reconciliation_required:     'Under review',         // M12
}

export function StatusBadge({ status, customerFacing = false }: { status: Order['status']; customerFacing?: boolean }) {
  const label = customerFacing
    ? (CUSTOMER_STATUS_LABELS[status] ?? status.replace(/_/g, ' '))
    : status.replace(/_/g, ' ')
  return (
    <span className={`inline-flex items-center px-2.5 py-0.5 rounded-full border text-xs font-medium ${STATUS_COLORS[status] ?? 'bg-gray-50 text-gray-500 border-gray-200'}`}>
      {label}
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

/** Severity badge for reconciliation cases */
export const SEVERITY_COLORS: Record<string, string> = {
  low:      'bg-gray-100 text-gray-600',
  medium:   'bg-yellow-100 text-yellow-700',
  high:     'bg-orange-100 text-orange-700',
  critical: 'bg-red-100 text-red-700',
}

export function SeverityBadge({ severity }: { severity: string }) {
  return (
    <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${SEVERITY_COLORS[severity] ?? 'bg-gray-100 text-gray-600'}`}>
      {severity}
    </span>
  )
}

/** Human-readable case type labels */
export const CASE_TYPE_LABELS: Record<string, string> = {
  payout_missing:              'Payout missing',
  payout_amount_mismatch:      'Payout amount mismatch',
  payout_address_mismatch:     'Payout address mismatch',
  payout_network_mismatch:     'Payout network mismatch',
  provider_status_mismatch:    'Provider status mismatch',
  deposit_mismatch:            'Deposit mismatch',
  duplicate_deposit:           'Duplicate deposit',
  settlement_pending_too_long: 'Settlement stuck',
  provider_api_error:          'Provider API error',
  provider_hold:               'Provider AML hold',
  unknown_provider_state:      'Unknown provider state',
  refund_required:             'Refund required',
}

export const ACTION_TYPE_LABELS: Record<string, string> = {
  retry_provider_status:      'Retry provider status',
  retry_payout_verification:  'Retry payout verification',
  retry_provider_request:     'Retry provider request',
  request_provider_refund:    'Request provider refund',
  verify_refund:              'Verify refund',
  verify_payout:              'Verify payout (admin override)',
  resume_from_hold:           'Resume from hold',
  resume_from_reconciliation: 'Resume from reconciliation',
  mark_manual_review:         'Flag for manual review',
  contact_provider:           'Log provider contact',
  mark_refunded:              'Mark as refunded',
  force_complete:             'Force complete (override)',
}
