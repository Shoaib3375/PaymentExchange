'use client'

import Link from 'next/link'
import { useParams } from 'next/navigation'
import { TransferStatusView } from '@/components/private-send/TransferStatusView'
import { apiStatus } from '@/lib/privateSend/api'
import { messageFor } from '@/lib/privateSend/errors'
import { usePsTransfer } from '@/lib/privateSend/hooks'
import { getToken } from '@/lib/privateSend/tokenStore'

export default function PrivateSendTransferPage() {
  const params = useParams<{ id: string }>()
  const id = typeof params?.id === 'string' ? params.id : undefined
  const transfer = usePsTransfer(id, id ? getToken(id) : null)

  return (
    <main className="mx-auto max-w-xl px-4 py-10 space-y-6">
      <h1 className="text-2xl font-semibold">Private send</h1>
      <div className="bg-[#13222C]/90 border border-gold/20 rounded-2xl p-6 shadow-2xl">
        {transfer.isLoading && <p role="status" className="text-sm text-[#8FA3AD]">Loading…</p>}
        {transfer.isError && (
          <div className="space-y-2">
            <p role="alert" data-testid="ps-transfer-error" className="text-sm">
              {apiStatus(transfer.error) === 404
                ? 'We could not find this transfer. If you opened it without signing in, use the browser where you created it.'
                : messageFor(transfer.error)}
            </p>
            <Link href="/private-send" className="text-sm text-gold underline">Start a new transfer</Link>
          </div>
        )}
        {transfer.data && <TransferStatusView transfer={transfer.data} />}
      </div>
    </main>
  )
}
