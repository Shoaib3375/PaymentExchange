'use client'
import Link from 'next/link'
import { useWallets } from '@/lib/hooks'
import { CardSkeleton } from '@/components/shared/Skeleton'
import type { Wallet } from '@/lib/types'

export default function WalletsPage() {
  const { data: wallets, isLoading } = useWallets()

  return (
    <>
      <div className="flex items-center justify-between">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Wallets</h1>
          <p className="text-sm text-muted mt-0.5">Your multi-currency balances</p>
        </div>
        <Link href="/exchange" className="bg-emerald text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-emerald/90 transition-colors">New Exchange</Link>
      </div>

      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
        {isLoading ? Array.from({ length: 6 }).map((_, i) => <CardSkeleton key={i} />) : (
          wallets?.length === 0 ? (
            <p className="col-span-3 text-sm text-muted py-8">No wallets found.</p>
          ) : wallets?.map((w: Wallet) => (
            <Link key={w.id} href={`/wallets/${w.currency}`}
              className="bg-white border border-paper2 rounded-lg p-5 hover:border-gold transition-colors group">
              <div className="flex items-center justify-between mb-4">
                <div className="w-10 h-10 rounded-full bg-ink text-gold flex items-center justify-center font-display font-semibold text-sm">{w.currency.slice(0, 2)}</div>
                {w.frozen && <span className="stamp text-brick">Frozen</span>}
              </div>
              <p className="text-xs text-muted uppercase tracking-wide mb-1">{w.currency} Balance</p>
              <p className="font-mono font-tab text-2xl font-medium">{parseFloat(w.balance).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 8 })}</p>
              <p className="text-xs text-emerald mt-3 group-hover:underline">View details →</p>
            </Link>
          ))
        )}
      </div>
    </>
  )
}
