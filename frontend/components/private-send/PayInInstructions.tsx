'use client'

import { useState } from 'react'
import { SEND_EXACT } from '@/lib/privateSend/copy'
import type { PsPayIn } from '@/lib/privateSend/types'

interface Props {
  payin: PsPayIn
  deadline?: string | null
}

/** Where to send, how much and on which network. Rendered only when the server returned a pay-in. */
export function PayInInstructions({ payin, deadline }: Props) {
  const [copied, setCopied] = useState(false)

  async function copy() {
    try {
      await navigator.clipboard.writeText(payin.address)
      setCopied(true)
      setTimeout(() => setCopied(false), 2000)
    } catch {
      /* clipboard blocked: the address is selectable text */
    }
  }

  return (
    <section aria-label="Deposit instructions" className="space-y-3 rounded-md border border-gold/30 bg-[#0B1319] p-4">
      <p className="text-sm">{SEND_EXACT}</p>
      <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-2 text-sm">
        <dt className="text-[#8FA3AD]">Amount</dt>
        <dd data-testid="ps-payin-amount" className="font-mono">{payin.amount} {payin.asset}</dd>
        <dt className="text-[#8FA3AD]">Network</dt>
        <dd data-testid="ps-payin-network" className="font-mono">{payin.network}</dd>
        <dt className="text-[#8FA3AD]">Address</dt>
        <dd className="font-mono break-all">
          <span data-testid="ps-payin-address">{payin.address}</span>{' '}
          <button type="button" onClick={copy} className="ml-2 text-xs text-gold underline">
            {copied ? 'Copied' : 'Copy'}
          </button>
        </dd>
        {payin.extra_id && (
          <>
            <dt className="text-[#8FA3AD]">Memo or tag</dt>
            <dd data-testid="ps-payin-memo" className="font-mono break-all">{payin.extra_id}</dd>
          </>
        )}
        {deadline && (
          <>
            <dt className="text-[#8FA3AD]">Send before</dt>
            <dd className="font-mono">{new Date(deadline).toLocaleString()}</dd>
          </>
        )}
      </dl>
    </section>
  )
}
