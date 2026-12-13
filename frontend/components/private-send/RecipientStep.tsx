'use client'

import { useState } from 'react'
import { TERMS_LABEL } from '@/lib/privateSend/copy'
import type { MemoRule } from '@/lib/privateSend/types'

export interface RecipientValues {
  recipient_address: string
  recipient_extra_id: string | null
  refund_address: string | null
  refund_extra_id: string | null
  acknowledge_terms: true
}

interface Props {
  asset: string
  network: string
  memo: MemoRule
  submitting?: boolean
  /** A server error to show (already customer-safe: it never contains the address). */
  error?: string | null
  onSubmit: (values: RecipientValues) => void
  onBack?: () => void
}

/** Recipient address, memo (when the network uses one), optional refund address and the terms box. */
export function RecipientStep({ asset, network, memo, submitting, error, onSubmit, onBack }: Props) {
  const [address, setAddress] = useState('')
  const [extra, setExtra] = useState('')
  const [refund, setRefund] = useState('')
  const [refundExtra, setRefundExtra] = useState('')
  const [terms, setTerms] = useState(false)
  const [touched, setTouched] = useState(false)

  const memoMissing = memo === 'required' && extra.trim() === ''
  const addressMissing = address.trim() === ''
  const valid = !addressMissing && !memoMissing && terms

  function submit(e: React.FormEvent) {
    e.preventDefault()
    setTouched(true)
    if (!valid || submitting) return
    onSubmit({
      recipient_address: address.trim(),
      recipient_extra_id: memo === 'none' || extra.trim() === '' ? null : extra.trim(),
      refund_address: refund.trim() === '' ? null : refund.trim(),
      refund_extra_id: refund.trim() === '' || refundExtra.trim() === '' ? null : refundExtra.trim(),
      acknowledge_terms: true,
    })
  }

  return (
    <form onSubmit={submit} className="space-y-4" noValidate aria-label="Recipient">
      <div>
        <label htmlFor="ps-recipient" className="block text-xs text-[#8FA3AD] mb-1">Recipient {asset} address ({network})</label>
        <input
          id="ps-recipient"
          value={address}
          onChange={(e) => setAddress(e.target.value)}
          autoComplete="off"
          spellCheck={false}
          className="w-full rounded-md bg-[#0B1319] border border-white/10 px-3 py-2 font-mono text-sm"
        />
        {touched && addressMissing && <p role="alert" className="text-xs text-brick mt-1">Enter the recipient address.</p>}
      </div>

      {memo !== 'none' && (
        <div>
          <label htmlFor="ps-memo" className="block text-xs text-[#8FA3AD] mb-1">
            Memo or tag {memo === 'required' ? '(required)' : '(optional)'}
          </label>
          <input
            id="ps-memo"
            value={extra}
            onChange={(e) => setExtra(e.target.value)}
            autoComplete="off"
            className="w-full rounded-md bg-[#0B1319] border border-white/10 px-3 py-2 font-mono text-sm"
          />
          {touched && memoMissing && <p role="alert" className="text-xs text-brick mt-1">This network needs a memo or tag.</p>}
        </div>
      )}

      <details className="text-sm">
        <summary className="cursor-pointer text-[#8FA3AD]">Refund address (optional)</summary>
        <div className="space-y-2 mt-2">
          <label htmlFor="ps-refund" className="block text-xs text-[#8FA3AD]">Refund {asset} address</label>
          <input
            id="ps-refund"
            value={refund}
            onChange={(e) => setRefund(e.target.value)}
            autoComplete="off"
            spellCheck={false}
            className="w-full rounded-md bg-[#0B1319] border border-white/10 px-3 py-2 font-mono text-sm"
          />
          {memo !== 'none' && (
            <>
              <label htmlFor="ps-refund-memo" className="block text-xs text-[#8FA3AD]">Refund memo or tag</label>
              <input
                id="ps-refund-memo"
                value={refundExtra}
                onChange={(e) => setRefundExtra(e.target.value)}
                autoComplete="off"
                className="w-full rounded-md bg-[#0B1319] border border-white/10 px-3 py-2 font-mono text-sm"
              />
            </>
          )}
        </div>
      </details>

      <label className="flex items-start gap-2 text-sm">
        <input type="checkbox" checked={terms} onChange={(e) => setTerms(e.target.checked)} />
        <span>{TERMS_LABEL}</span>
      </label>
      {touched && !terms && <p role="alert" className="text-xs text-brick">Confirm the statement above to continue.</p>}

      {error && <p role="alert" data-testid="ps-recipient-error" className="text-sm text-brick">{error}</p>}

      <div className="flex gap-2">
        {onBack && (
          <button type="button" onClick={onBack} className="px-4 py-2 rounded-md border border-white/10 text-sm">
            Back
          </button>
        )}
        <button
          type="submit"
          disabled={submitting}
          className="px-4 py-2 rounded-md bg-gold text-ink text-sm font-semibold disabled:opacity-40"
        >
          {submitting ? 'Creating…' : 'Create transfer'}
        </button>
      </div>
    </form>
  )
}
