'use client'

import Link from 'next/link'
import { PrivacyNotice } from '@/components/private-send/PrivacyNotice'
import { STATE_LABELS } from '@/lib/privateSend/copy'
import { messageFor } from '@/lib/privateSend/errors'
import { usePsTransfers } from '@/lib/privateSend/hooks'

export default function PrivateSendHistoryPage() {
  const list = usePsTransfers()

  return (
    <div className="space-y-4 max-w-3xl">
      <h1 className="text-xl font-semibold">Private send history</h1>
      {list.isLoading && <p role="status" className="text-sm text-muted">Loading…</p>}
      {list.isError && <p role="alert" className="text-sm">{messageFor(list.error)}</p>}
      {list.data && list.data.data.length === 0 && <p className="text-sm text-muted">No private transfers yet.</p>}
      {list.data && list.data.data.length > 0 && (
        <ul className="divide-y divide-paper2 border border-paper2 rounded-md bg-white">
          {list.data.data.map((t) => (
            <li key={t.id} className="flex items-center justify-between gap-3 px-4 py-3 text-sm">
              <span className="font-mono">
                {t.receive_amount} {t.asset} ({t.network}) to …{t.recipient.last4}
              </span>
              <span className="flex items-center gap-3">
                <span>{STATE_LABELS[t.state] ?? t.state}</span>
                <Link href={`/private-send/${t.id}`} className="text-emerald underline">View</Link>
              </span>
            </li>
          ))}
        </ul>
      )}
      <PrivacyNotice />
    </div>
  )
}
