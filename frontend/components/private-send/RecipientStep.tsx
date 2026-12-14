'use client'
import { useRef, type Ref } from 'react'
import { validateAddress } from '@/lib/address'
import { assetAddressCode, networkLabel, trimDecimal } from '@/lib/privateSend/format'
import type { MemoRule } from '@/lib/privateSend/types'
import { BTN_GHOST, BTN_PRIMARY, FIELD, HEADING, LABEL, NET_CHIP } from './ui'
import { useState } from 'react'

export interface RecipientValues {
  address: string
  memo: string
  refund: string
  refundMemo: string
}

export const EMPTY_RECIPIENT: RecipientValues = { address: '', memo: '', refund: '', refundMemo: '' }

interface Props {
  asset: string
  network: string
  receiveAmount: string
  memo: MemoRule
  values: RecipientValues
  /** Customer-safe message from the server about the address or memo, shown under the field. */
  serverError?: string | null
  headingRef: Ref<HTMLHeadingElement>
  onChange: (next: RecipientValues) => void
  onBack: () => void
  onNext: () => void
}

/** The address problem for the recipient or refund field, or null. */
export function addressProblem(asset: string, network: string, address: string): string | null {
  const a = address.trim()
  if (a === '') return 'Enter the recipient address.'
  return validateAddress(assetAddressCode(asset, network), a, networkLabel(network))
}

/** Step 2: recipient address, memo when the network uses one, optional refund address. */
export function RecipientStep({ asset, network, receiveAmount, memo, values, serverError, headingRef, onChange, onBack, onNext }: Props) {
  const addressRef = useRef<HTMLInputElement>(null)
  const memoRef = useRef<HTMLInputElement>(null)
  const refundRef = useRef<HTMLInputElement>(null)
  const [touched, setTouched] = useState(false)

  const addrErr = addressProblem(asset, network, values.address)
  const memoErr = memo === 'required' && values.memo.trim() === '' ? 'This network needs a memo or tag.' : null
  const refundErr =
    values.refund.trim() !== '' ? validateAddress(assetAddressCode(asset, network), values.refund.trim(), networkLabel(network)) : null
  const showAddr = (touched && addrErr) || serverError ? (serverError && !touched ? serverError : addrErr ?? serverError) : null

  function set(patch: Partial<RecipientValues>) {
    onChange({ ...values, ...patch })
  }
  function next(e: React.FormEvent) {
    e.preventDefault()
    setTouched(true)
    if (addrErr) return addressRef.current?.focus()
    if (memoErr) return memoRef.current?.focus()
    if (refundErr) return refundRef.current?.focus()
    onNext()
  }

  return (
    <form noValidate onSubmit={next} aria-labelledby="ps-step-title" className="space-y-4">
      <div>
        <h2 id="ps-step-title" ref={headingRef} tabIndex={-1} className={`${HEADING} text-lg outline-none`}>Step 2 of 3: Recipient</h2>
        <p className="mt-2 flex flex-wrap items-center gap-2 text-sm" data-testid="ps-summary">
          <span className="text-[#8FA3AD]">Recipient gets</span>
          <span className="font-mono font-bold">{trimDecimal(receiveAmount)} {asset}</span>
          <span className={NET_CHIP}>{networkLabel(network)} ({network})</span>
        </p>
      </div>

      <div>
        <label htmlFor="ps-recipient" className={LABEL}>Recipient {asset} address ({network})</label>
        <input
          id="ps-recipient"
          ref={addressRef}
          value={values.address}
          onChange={(e) => set({ address: e.target.value })}
          onBlur={() => values.address !== '' && setTouched(true)}
          autoComplete="off"
          spellCheck={false}
          aria-invalid={Boolean(showAddr)}
          aria-describedby="ps-recipient-help ps-recipient-err"
          className={`${FIELD} font-mono text-sm`}
        />
        <p id="ps-recipient-help" className="mt-1.5 text-[11px] text-[#8FA3AD]">Only a {asset} address on {networkLabel(network)} works here.</p>
        <p id="ps-recipient-err" role={showAddr ? 'alert' : undefined} className="mt-1 text-sm text-[#FF7B72]">{showAddr}</p>
      </div>

      {memo !== 'none' && (
        <div>
          <label htmlFor="ps-memo" className={LABEL}>Memo or tag ({memo === 'required' ? 'required' : 'optional'})</label>
          <input
            id="ps-memo"
            ref={memoRef}
            value={values.memo}
            onChange={(e) => set({ memo: e.target.value })}
            autoComplete="off"
            aria-invalid={touched && Boolean(memoErr)}
            aria-describedby="ps-memo-err"
            className={`${FIELD} font-mono text-sm`}
          />
          <p id="ps-memo-err" role={touched && memoErr ? 'alert' : undefined} className="mt-1 text-sm text-[#FF7B72]">{touched ? memoErr : ''}</p>
        </div>
      )}

      <details className="text-sm group">
        <summary className="cursor-pointer min-h-[44px] flex items-center text-[#8FA3AD] hover:text-[#F3F6F4] focus-visible:ring-2 focus-visible:ring-gold rounded-lg">
          Refund address (optional)
        </summary>
        <div className="space-y-3 mt-2">
          <div>
            <label htmlFor="ps-refund" className={LABEL}>Refund {asset} address</label>
            <input
              id="ps-refund"
              ref={refundRef}
              value={values.refund}
              onChange={(e) => set({ refund: e.target.value })}
              autoComplete="off"
              spellCheck={false}
              aria-invalid={touched && Boolean(refundErr)}
              aria-describedby="ps-refund-err"
              className={`${FIELD} font-mono text-sm`}
            />
            <p id="ps-refund-err" role={touched && refundErr ? 'alert' : undefined} className="mt-1 text-sm text-[#FF7B72]">{touched ? refundErr : ''}</p>
          </div>
          {memo !== 'none' && (
            <div>
              <label htmlFor="ps-refund-memo" className={LABEL}>Refund memo or tag</label>
              <input id="ps-refund-memo" value={values.refundMemo} onChange={(e) => set({ refundMemo: e.target.value })} autoComplete="off" className={`${FIELD} font-mono text-sm`} />
            </div>
          )}
        </div>
      </details>

      <div className="flex gap-3">
        <button type="button" onClick={onBack} className={BTN_GHOST}>Back</button>
        <button type="submit" className={BTN_PRIMARY}>Continue</button>
      </div>
    </form>
  )
}
