'use client'
import Link from 'next/link'
import { Skeleton } from '@/components/shared/Skeleton'
import { messageFor } from '@/lib/privateSend/errors'
import { networkLabel, trimDecimal } from '@/lib/privateSend/format'
import { usePsAssetImages, usePsTransfers } from '@/lib/privateSend/hooks'
import { StatePill } from './StatePill'
import { InlineAssetIcon } from './ui'

/** The signed-in user's transfers, newest first, in the light app theme. */
export function HistoryList() {
  const list = usePsTransfers()
  const imageFor = usePsAssetImages()
  const rows = list.data?.pages.flatMap((p) => p.data) ?? []

  if (list.isLoading) {
    return (
      <div role="status" aria-label="Loading transfers" className="space-y-2">
        {[0, 1, 2].map((i) => <Skeleton key={i} className="h-14 w-full" />)}
      </div>
    )
  }
  if (list.isError) return <p role="alert" className="text-sm text-brick">{messageFor(list.error)}</p>
  if (rows.length === 0) {
    return (
      <div className="bg-white border border-paper2 rounded-2xl p-6 text-sm">
        <p className="text-muted">No private transfers yet.</p>
        <Link href="/private-send" className="mt-2 inline-block text-emerald underline">Send privately</Link>
      </div>
    )
  }
  return (
    <div className="space-y-3">
      <ul className="divide-y divide-paper2 border border-paper2 rounded-2xl bg-white overflow-hidden">
        {rows.map((t) => (
          <li key={t.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm">
            <span className="min-w-0">
              <span className="block font-mono font-medium text-ink"><InlineAssetIcon asset={t.asset} imageUrl={imageFor(t.asset, t.network)} />{trimDecimal(t.receive_amount)} {t.asset} <span className="text-muted font-normal">on {networkLabel(t.network)} ({t.network})</span></span>
              <span className="block text-xs font-mono text-muted">to …{t.recipient.last4}{t.created_at ? ` · ${new Date(t.created_at).toLocaleDateString()}` : ''}</span>
            </span>
            <span className="flex items-center gap-3">
              <StatePill state={t.state} tone="light" />
              <Link href={`/private-send/${t.id}`} className="text-emerald underline min-h-[44px] inline-flex items-center">View<span className="sr-only"> transfer to …{t.recipient.last4}</span></Link>
            </span>
          </li>
        ))}
      </ul>
      {list.hasNextPage && (
        <button
          type="button"
          onClick={() => list.fetchNextPage()}
          disabled={list.isFetchingNextPage}
          className="min-h-[44px] px-4 rounded-lg border border-paper2 bg-white text-sm font-medium text-ink hover:bg-paper disabled:opacity-40"
        >
          {list.isFetchingNextPage ? 'Loading…' : 'Load more'}
        </button>
      )}
    </div>
  )
}
