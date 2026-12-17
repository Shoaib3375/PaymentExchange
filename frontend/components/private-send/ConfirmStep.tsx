'use client'
import { useEffect, useRef, useState, type Ref } from 'react'
import { FEE_ACK_LABEL, TERMS_LABEL } from '@/lib/privateSend/copy'
import type { ErrorKind } from '@/lib/privateSend/errors'
import { groupAddress, networkLabel, trimDecimal } from '@/lib/privateSend/format'
import { usePsAssetImage } from '@/lib/privateSend/hooks'
import type { QuoteStatus } from '@/lib/privateSend/useQuoteSession'
import type { PsQuote } from '@/lib/privateSend/types'
import { FeeBreakdown } from './FeeBreakdown'
import { QuoteTimer } from './QuoteTimer'
import type { RecipientValues } from './RecipientStep'
import { BTN_GHOST, BTN_PRIMARY, HEADING, InlineAssetIcon, NET_CHIP, Notice } from './ui'

interface Props {
  quote: PsQuote
  status: QuoteStatus
  secondsLeft: number
  quoteTtl: number
  values: RecipientValues
  submitting: boolean
  error: { message: string; kind: ErrorKind } | null
  headingRef: Ref<HTMLHeadingElement>
  onRefresh: () => void
  onBack: () => void
  onConfirm: (acknowledgeFee: boolean) => void
}

function Row({ label, children, testId }: { label: string; children: React.ReactNode; testId?: string }) {
  return (
    <div className="py-2.5 border-b border-white/5 last:border-0">
      <dt className="text-[11px] font-mono uppercase tracking-wider text-[#8FA3AD]">{label}</dt>
      <dd data-testid={testId} className="mt-0.5 font-mono text-sm break-all">{children}</dd>
    </div>
  )
}

/** Step 3: review everything, tick the boxes, confirm. The quote must be fresh. */
export function ConfirmStep({ quote, status, secondsLeft, quoteTtl, values, submitting, error, headingRef, onRefresh, onBack, onConfirm }: Props) {
  const [terms, setTerms] = useState(false)
  const imageUrl = usePsAssetImage(quote.asset, quote.network)
  const [ackFee, setAckFee] = useState(false)
  const errorRef = useRef<HTMLDivElement>(null)
  const confirmRef = useRef<HTMLButtonElement>(null)
  const refreshed = useRef(false)
  const prev = useRef<QuoteStatus>(status)

  const warn = quote.fee.level === 'warning'
  const blocked = quote.fee.level === 'block'
  const refreshing = status === 'loading'
  const fresh = status === 'ready'
  const canConfirm = fresh && !blocked && terms && (!warn || ackFee) && !submitting

  useEffect(() => setAckFee(false), [quote.id])
  useEffect(() => {
    if (error) errorRef.current?.focus()
  }, [error])
  useEffect(() => {
    if (prev.current === 'loading' && status === 'ready' && refreshed.current) {
      refreshed.current = false
      confirmRef.current?.focus()
    }
    prev.current = status
  }, [status])

  function refresh() {
    refreshed.current = true
    onRefresh()
  }

  const memo = values.memo.trim()
  const refund = values.refund.trim()
  return (
    <form
      noValidate
      aria-labelledby="ps-step-title"
      onSubmit={(e) => {
        e.preventDefault()
        if (canConfirm) onConfirm(warn && ackFee)
      }}
      className="space-y-4"
    >
      <h2 id="ps-step-title" ref={headingRef} tabIndex={-1} className={`${HEADING} text-lg outline-none`}>Step 3 of 3: Confirm and send</h2>

      <dl className="rounded-xl bg-[#0B1319]/80 border border-gold/10 px-3">
        <Row label="Recipient gets" testId="ps-confirm-receive">
          <InlineAssetIcon asset={quote.asset} imageUrl={imageUrl} />{trimDecimal(quote.receive_amount)} {quote.asset} <span className={NET_CHIP}>{networkLabel(quote.network)} ({quote.network})</span>
        </Row>
        <Row label={`Recipient address (where ${quote.asset} on ${networkLabel(quote.network)} is delivered)`} testId="ps-confirm-address">
          {groupAddress(values.address.trim())}
        </Row>
        {memo && <Row label="Recipient memo or tag">{memo}</Row>}
        {refund && <Row label="Refund address">{groupAddress(refund)}</Row>}
        <Row label="You need to send" testId="ps-confirm-send">{trimDecimal(quote.deposit_amount)} {quote.asset}</Row>
      </dl>

      <FeeBreakdown quote={quote} />
      <QuoteTimer secondsLeft={secondsLeft} totalSeconds={quoteTtl} refreshing={refreshing} onRefresh={refresh} />
      <p role="status" className="sr-only">{fresh && refreshed.current ? `New amount to send: ${trimDecimal(quote.deposit_amount)} ${quote.asset}` : ''}</p>

      {warn && (
        <label className="flex items-start gap-3 text-sm min-h-[44px]">
          <input type="checkbox" className="mt-1 h-4 w-4 accent-gold" checked={ackFee} onChange={(e) => setAckFee(e.target.checked)} />
          <span>{FEE_ACK_LABEL}</span>
        </label>
      )}
      <label className="flex items-start gap-3 text-sm min-h-[44px]">
        <input type="checkbox" className="mt-1 h-4 w-4 accent-gold" checked={terms} onChange={(e) => setTerms(e.target.checked)} />
        <span>{TERMS_LABEL}</span>
      </label>

      {error && (
        <div ref={errorRef} tabIndex={-1} role="alert" data-testid="ps-recipient-error" className="outline-none">
          <Notice tone="error">
            <p>{error.message}</p>
            {error.kind === 'network' && (
              <button type="button" onClick={() => canConfirm && onConfirm(warn && ackFee)} disabled={!canConfirm} className="mt-2 text-gold underline disabled:opacity-40">Try again</button>
            )}
          </Notice>
        </div>
      )}

      <div className="flex gap-3">
        <button type="button" onClick={onBack} className={BTN_GHOST}>Back</button>
        <button ref={confirmRef} type="submit" disabled={!canConfirm} className={BTN_PRIMARY}>
            {submitting ? 'Creating…' : refreshing ? 'Refreshing quote…' : 'Confirm and send'}
          </button>
      </div>
    </form>
  )
}
