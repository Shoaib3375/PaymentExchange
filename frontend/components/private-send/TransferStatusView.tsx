'use client'
import Link from 'next/link'
import { CREATE_UNKNOWN_BODY, CREATE_UNKNOWN_TITLE, LABEL_RECIPIENT, STATE_LABELS, STATE_MESSAGES } from '@/lib/privateSend/copy'
import { networkLabel, trimDecimal } from '@/lib/privateSend/format'
import { usePsAssetImage } from '@/lib/privateSend/hooks'
import type { PsTransfer } from '@/lib/privateSend/types'
import { PayInInstructions } from './PayInInstructions'
import { PrivacyNotice } from './PrivacyNotice'
import { StatePill } from './StatePill'
import { TransferTimeline } from './TransferTimeline'
import { CARD, HEADING, InlineAssetIcon, NET_CHIP, Notice } from './ui'

interface Props {
  transfer: PsTransfer
}

/**
 * One transfer, whatever its state. The pay-in block is drawn only when the server sent a pay-in object, so a
 * create_unknown transfer can never show an address. The deposit address and the recipient are two separate
 * blocks with their own labels.
 */
export function TransferStatusView({ transfer }: Props) {
  const { state } = transfer
  const imageUrl = usePsAssetImage(transfer.asset, transfer.network)
  const unknown = state === 'create_unknown'
  const message = transfer.message ?? STATE_MESSAGES[state] ?? null
  const label = STATE_LABELS[state] ?? state
  const again = state === 'completed' || state === 'refunded' || state === 'create_failed' || state === 'expired' || state === 'abandoned'
  return (
    <div className="space-y-4" data-testid="ps-transfer" data-state={state}>
      <div className={`${CARD} space-y-4`}>
        <header className="space-y-2">
          <StatePill state={state} />
          <h1 data-testid="ps-state-label" className={`${HEADING} text-2xl`}>{label}</h1>
          <p className="text-xs font-mono text-[#8FA3AD]">Transfer {transfer.id.slice(0, 8)}</p>
          <div role="status" aria-live="polite">
            <span className="sr-only">Status: {label}. </span>
            {!unknown && message && <p data-testid="ps-message" className="text-sm">{message}</p>}
          </div>
        </header>

        {unknown && (
          <Notice tone="error" role="alert" testId="ps-create-unknown">
            <p className="font-semibold">{CREATE_UNKNOWN_TITLE}</p>
            <p className="mt-1">{CREATE_UNKNOWN_BODY}</p>
            <p className="mt-1 text-xs text-[#8FA3AD] font-mono break-all">Reference: {transfer.id}</p>
          </Notice>
        )}

        {transfer.payin && <PayInInstructions payin={transfer.payin} deadline={transfer.deposit_deadline_at} />}

        <section aria-label="Recipient" className="rounded-xl border border-white/10 bg-white/5 p-4 space-y-1">
          <div className="flex items-center justify-between gap-2">
            <h2 className="font-display font-bold text-base">{LABEL_RECIPIENT}</h2>
            <span className="shrink-0 whitespace-nowrap px-2 py-0.5 rounded-full bg-white/10 text-[10px] font-mono font-bold uppercase tracking-wider text-[#F3F6F4]">Recipient: receives funds</span>
          </div>
          <p className="text-sm">
            Recipient gets <span className="font-mono font-bold"><InlineAssetIcon asset={transfer.asset} imageUrl={imageUrl} />{trimDecimal(transfer.receive_amount)} {transfer.asset}</span>{' '}
            <span className={NET_CHIP}>{networkLabel(transfer.network)} ({transfer.network})</span>
          </p>
          <p className="text-sm font-mono text-[#8FA3AD]">to address ending …{transfer.recipient.last4}</p>
        </section>

        <TransferTimeline state={state} events={transfer.events} />

        {again && (
          <Link href="/private-send" className="inline-block text-sm text-gold underline">
            {state === 'completed' || state === 'refunded' ? 'Make another transfer' : 'Start a new transfer'}
          </Link>
        )}
      </div>
      <PrivacyNotice />
    </div>
  )
}
