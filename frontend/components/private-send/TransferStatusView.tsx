'use client'

import { CREATE_UNKNOWN_BODY, CREATE_UNKNOWN_TITLE, STATE_LABELS, STATE_MESSAGES } from '@/lib/privateSend/copy'
import type { PsTransfer } from '@/lib/privateSend/types'
import { PayInInstructions } from './PayInInstructions'
import { PrivacyNotice } from './PrivacyNotice'
import { TransferTimeline } from './TransferTimeline'

interface Props {
  transfer: PsTransfer
}

/**
 * One transfer, whatever its state. The pay-in block is drawn only when the server sent a pay-in object, so a
 * create_unknown transfer can never show an address. create_unknown gets a loud "do not send funds" box.
 */
export function TransferStatusView({ transfer }: Props) {
  const { state } = transfer
  const unknown = state === 'create_unknown'
  const message = transfer.message ?? STATE_MESSAGES[state] ?? null

  return (
    <div className="space-y-4" data-testid="ps-transfer" data-state={state}>
      <header className="space-y-1">
        <p className="text-xs text-[#8FA3AD] font-mono">
          {transfer.receive_amount} {transfer.asset} to …{transfer.recipient.last4} on {transfer.network}
        </p>
        <h2 data-testid="ps-state-label" className="text-lg font-semibold">{STATE_LABELS[state] ?? state}</h2>
      </header>

      {unknown ? (
        <div role="alert" data-testid="ps-create-unknown" className="rounded-md border border-brick/60 bg-brick/10 p-4 space-y-1">
          <p className="font-semibold">{CREATE_UNKNOWN_TITLE}</p>
          <p className="text-sm">{CREATE_UNKNOWN_BODY}</p>
          <p className="text-xs text-[#8FA3AD] font-mono">Reference: {transfer.id}</p>
        </div>
      ) : (
        message && <p data-testid="ps-message" className="text-sm">{message}</p>
      )}

      {transfer.payin && <PayInInstructions payin={transfer.payin} deadline={transfer.deposit_deadline_at} />}

      <TransferTimeline state={state} events={transfer.events} />
      <PrivacyNotice />
    </div>
  )
}
