'use client'
import Link from 'next/link'
import { NOT_FOUND_TRANSFER, STALE_STATUS, TRANSFER_UNAVAILABLE } from '@/lib/privateSend/copy'
import { apiStatus } from '@/lib/privateSend/api'
import { messageFor } from '@/lib/privateSend/errors'
import { usePsTransfer } from '@/lib/privateSend/hooks'
import { getToken } from '@/lib/privateSend/tokenStore'
import { TransferStatusView } from './TransferStatusView'
import { CARD, HEADING, Notice } from './ui'

/** Loads one transfer and picks the right screen: loading, problem, or the status view with a stale banner. */
export function TransferScreen({ id }: { id: string | undefined }) {
  const transfer = usePsTransfer(id, id ? getToken(id) : null)

  if (transfer.data) {
    return (
      <div className="space-y-3">
        {transfer.isError && <Notice tone="warn" role="status" testId="ps-stale">{STALE_STATUS}</Notice>}
        <TransferStatusView transfer={transfer.data} />
      </div>
    )
  }
  if (transfer.isError) {
    const status = apiStatus(transfer.error)
    const text = status === 404 ? NOT_FOUND_TRANSFER : status === 503 ? TRANSFER_UNAVAILABLE : messageFor(transfer.error)
    return (
      <div className={`${CARD} space-y-3`}>
        <h1 className={`${HEADING} text-xl`}>Transfer</h1>
        <p role="alert" data-testid="ps-transfer-error" className="text-sm">{text}</p>
        <Link href="/private-send" className="inline-block text-sm text-gold underline">Start a new transfer</Link>
      </div>
    )
  }
  return (
    <div className={`${CARD} space-y-3`} role="status" aria-label="Loading transfer">
      <div className="h-5 w-24 rounded-full bg-white/10 motion-safe:animate-pulse" />
      <div className="h-8 w-56 rounded bg-white/10 motion-safe:animate-pulse" />
      <div className="h-40 rounded-xl bg-white/10 motion-safe:animate-pulse" />
    </div>
  )
}
