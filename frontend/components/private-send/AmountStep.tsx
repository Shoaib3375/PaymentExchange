'use client'
import Link from 'next/link'
import type { Ref } from 'react'
import { LABEL_RECIPIENT_GETS, LABEL_YOU_SEND, PAGE_SUBTITLE, PROVIDER_DOWN, SAME_ASSET_NOTE } from '@/lib/privateSend/copy'
import { networkLabel, trimDecimal } from '@/lib/privateSend/format'
import type { useQuoteSession } from '@/lib/privateSend/useQuoteSession'
import type { PsAsset } from '@/lib/privateSend/types'
import { AssetSelect } from './AssetSelect'
import { FeeBreakdown } from './FeeBreakdown'
import { QuoteTimer } from './QuoteTimer'
import { BTN_PRIMARY, FIELD, HEADING, InlineAssetIcon, LABEL, Notice } from './ui'

type Session = ReturnType<typeof useQuoteSession>

interface Props {
  assets: PsAsset[]
  session: Session
  quoteTtl: number
  headingRef: Ref<HTMLHeadingElement>
  onContinue: () => void
}

/** Step 1: the amount the recipient gets, the asset, and the amount the sender needs to send from the quote. */
export function AmountStep({ assets, session, quoteTtl, headingRef, onContinue }: Props) {
  const { selected, status, quote, error, kind, blockedFee } = session
  const canContinue = status === 'ready' && quote?.fee.level !== 'block'
  const hint = selected ? `Min ${trimDecimal(selected.min_receive)}, max ${trimDecimal(selected.max_receive)} ${selected.asset}` : ''
  const amountInvalid = status === 'invalid'

  return (
    <form
      noValidate
      aria-labelledby="ps-step-title"
      onSubmit={(e) => {
        e.preventDefault()
        if (canContinue) onContinue()
      }}
      className="space-y-4"
    >
      <div>
        <h2 id="ps-step-title" ref={headingRef} tabIndex={-1} className={`${HEADING} text-lg outline-none`}>Step 1 of 3: Amount</h2>
        <p className="mt-1 text-sm text-[#8FA3AD]">{PAGE_SUBTITLE}</p>
      </div>

      <div>
        <label htmlFor="ps-amount" className={LABEL}>{LABEL_RECIPIENT_GETS}</label>
        <div className={`${FIELD} !p-2 !pl-4 flex items-center gap-2 focus-within:!border-gold/70 focus-within:ring-2 focus-within:ring-gold/40 ${amountInvalid ? '!border-brick/70' : ''}`}>
          <input
            id="ps-amount"
            inputMode="decimal"
            value={session.amount}
            onChange={(e) => session.setAmount(e.target.value)}
            placeholder="0.00"
            autoComplete="off"
            aria-invalid={amountInvalid}
            aria-describedby="ps-amount-hint ps-amount-error"
            className="min-w-0 flex-1 bg-transparent font-body font-semibold font-tab text-3xl text-[#F3F6F4] placeholder:text-[#7F93A6] !outline-none focus-visible:!outline-none"
          />
          <AssetSelect assets={assets} value={session.pick} onChange={session.choose} />
        </div>
        <p id="ps-amount-hint" className="mt-1.5 text-[11px] font-mono text-[#8FA3AD]">{hint}</p>
        <p id="ps-amount-error" role={amountInvalid ? 'alert' : undefined} data-testid="ps-quote-error" className="mt-1 text-sm text-[#FF7B72]">
          {amountInvalid ? error : ''}
        </p>
      </div>

      <div>
        <label htmlFor="ps-send-amount" className={LABEL}>{LABEL_YOU_SEND}</label>
        <div className={`${FIELD} !p-2 !pl-4 flex items-center gap-2 !bg-[#0B1319]`}>
          <output id="ps-send-amount" aria-live="polite" data-testid="ps-send-amount" className="min-w-0 flex-1 font-body font-semibold font-tab text-3xl truncate">
            {status === 'loading' ? (
              <span aria-label="Getting quote" className="block h-7 w-32 rounded bg-white/10 motion-safe:animate-pulse" />
            ) : quote && (status === 'ready' || status === 'expired') ? (
              <span className={status === 'expired' ? 'text-[#7F93A6] line-through' : ''}>{trimDecimal(quote.deposit_amount)}</span>
            ) : (
              <span className="text-[#7F93A6] text-base font-normal">Enter an amount</span>
            )}
          </output>
          {selected && (
            <span className="shrink-0 px-3 min-h-[44px] flex items-center rounded-full bg-white/5 border border-white/10 font-body font-bold text-sm text-[#F3F6F4]">
              <InlineAssetIcon asset={selected.asset} imageUrl={selected.image_url} />
              {selected.asset}
              <span className="ml-2 text-[10px] font-normal text-[#8FA3AD]">{networkLabel(selected.network)}</span>
            </span>
          )}
        </div>
        <p className="mt-1.5 text-[11px] text-[#8FA3AD]">{SAME_ASSET_NOTE}</p>
      </div>

      {quote && (status === 'ready' || status === 'expired') && (
        <>
          <FeeBreakdown quote={quote} />
          <QuoteTimer secondsLeft={session.secondsLeft} totalSeconds={quoteTtl} onRefresh={session.refresh} />
        </>
      )}

      {status === 'blocked' && (
        <Notice tone="error" role="alert">
          <p>{error}</p>
          {blockedFee && (
            <p data-testid="ps-blocked-fee" className="mt-1 text-xs font-mono text-[#8FA3AD]">
              Fee would be {trimDecimal(blockedFee.amount)} ({trimDecimal(blockedFee.percent)}%). The limit is {trimDecimal(blockedFee.block_threshold_percent)}%.
            </p>
          )}
        </Notice>
      )}
      {status === 'error' && kind === 'provider_down' && (
        <Notice tone="warn" role="alert" testId="ps-provider-down">
          <p>{PROVIDER_DOWN}</p>
          <button type="button" onClick={session.refresh} className="mt-2 text-gold underline">Try again</button>
        </Notice>
      )}
      {status === 'error' && kind === 'guests_disabled' && (
        <Notice tone="warn" role="alert">
          <p data-testid="ps-quote-error-text">{error}</p>
          <Link href="/auth" className="mt-1 inline-block text-gold underline">Sign in</Link>
        </Notice>
      )}
      {status === 'error' && kind !== 'provider_down' && kind !== 'guests_disabled' && (
        <Notice tone="error" role="alert">
          <p>{error}</p>
          <button type="button" onClick={session.refresh} className="mt-2 text-gold underline">Try again</button>
        </Notice>
      )}

      <button type="submit" disabled={!canContinue} className={BTN_PRIMARY}>Continue</button>
    </form>
  )
}
