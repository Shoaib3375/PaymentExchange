'use client'

import { useEffect, useState } from 'react'
import { FEE_ACK_LABEL, FEE_BLOCKED, FEE_WARNING } from '@/lib/privateSend/copy'
import { formatCountdown, secondsUntil } from '@/lib/privateSend/format'
import type { PsFee, PsQuote } from '@/lib/privateSend/types'

interface Props {
  quote: Pick<PsQuote, 'asset' | 'network' | 'receive_amount' | 'deposit_amount' | 'expires_at' | 'provider_warning'> & { fee: PsFee }
  /** Called with whether the customer accepted a warning-level fee. Only fires for ok and warning levels. */
  onContinue: (acknowledgedFee: boolean) => void
  onBack?: () => void
  /** Injectable clock for tests. */
  now?: () => number
}

/**
 * Shows what the recipient gets, what the sender pays and the fee, before any address is asked for.
 * ok: continue. warning: continue only after the box is ticked. block: no way forward (the server refuses it anyway).
 */
export function FeeBreakdown({ quote, onContinue, onBack, now }: Props) {
  const { fee } = quote
  const [ack, setAck] = useState(false)
  const [left, setLeft] = useState(() => secondsUntil(quote.expires_at, now?.() ?? Date.now()))

  useEffect(() => {
    const t = setInterval(() => setLeft(secondsUntil(quote.expires_at, now?.() ?? Date.now())), 1000)
    return () => clearInterval(t)
  }, [quote.expires_at, now])

  const blocked = fee.level === 'block'
  const needsAck = fee.level === 'warning'
  const expired = left <= 0
  const canContinue = !blocked && !expired && (!needsAck || ack)

  return (
    <section aria-label="Fee breakdown" className="space-y-4">
      <dl className="grid grid-cols-2 gap-y-2 text-sm">
        <dt className="text-[#8FA3AD]">Recipient receives</dt>
        <dd data-testid="ps-receive" className="text-right font-mono">{quote.receive_amount} {quote.asset}</dd>
        <dt className="text-[#8FA3AD]">You pay</dt>
        <dd data-testid="ps-deposit" className="text-right font-mono">{quote.deposit_amount} {quote.asset}</dd>
        <dt className="text-[#8FA3AD]">Fee</dt>
        <dd data-testid="ps-fee" className="text-right font-mono">{fee.amount} {quote.asset} ({fee.percent}%)</dd>
        <dt className="text-[#8FA3AD]">Network</dt>
        <dd className="text-right font-mono">{quote.network}</dd>
        <dt className="text-[#8FA3AD]">Quote valid for</dt>
        <dd data-testid="ps-countdown" className="text-right font-mono">{expired ? 'expired' : formatCountdown(left)}</dd>
      </dl>

      {quote.provider_warning && <p role="note" className="text-xs text-gold">{quote.provider_warning}</p>}

      {needsAck && (
        <div role="alert" className="rounded-md border border-gold/40 bg-gold/10 p-3 space-y-2">
          <p className="text-sm text-gold">{FEE_WARNING}</p>
          <label className="flex items-start gap-2 text-sm">
            <input type="checkbox" checked={ack} onChange={(e) => setAck(e.target.checked)} />
            <span>{FEE_ACK_LABEL}</span>
          </label>
        </div>
      )}

      {blocked && (
        <p role="alert" data-testid="ps-fee-blocked" className="rounded-md border border-brick/50 bg-brick/10 p-3 text-sm text-[#F3F6F4]">
          {FEE_BLOCKED}
        </p>
      )}

      <div className="flex gap-2">
        {onBack && (
          <button type="button" onClick={onBack} className="px-4 py-2 rounded-md border border-white/10 text-sm">
            Back
          </button>
        )}
        <button
          type="button"
          disabled={!canContinue}
          onClick={() => onContinue(needsAck && ack)}
          className="px-4 py-2 rounded-md bg-gold text-ink text-sm font-semibold disabled:opacity-40 disabled:cursor-not-allowed"
        >
          Continue
        </button>
      </div>
    </section>
  )
}
