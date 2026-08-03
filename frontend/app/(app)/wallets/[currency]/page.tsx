'use client'
import { use } from 'react'
import Link from 'next/link'
import { useWallet } from '@/lib/hooks'
import { Skeleton } from '@/components/shared/Skeleton'
import type { WalletTransaction } from '@/lib/types'

export default function WalletDetailPage({ params }: { params: Promise<{ currency: string }> }) {
  const resolvedParams = use(params)
  const { data: wallet, isLoading } = useWallet(resolvedParams.currency)

  return (
    <>
      <div className="flex items-center gap-3 mb-2">
        <Link href="/wallets" className="text-xs text-muted hover:text-ink flex items-center gap-1">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M15 18l-6-6 6-6"/></svg>
          Wallets
        </Link>
        <span className="text-muted">/</span>
        <span className="text-xs font-mono">{resolvedParams.currency}</span>
      </div>

      <div className="bg-ink rounded-lg p-6 text-paper">
        <div className="flex items-center justify-between mb-4">
          <div>
            <p className="text-paper/60 text-xs tracking-[0.1em] uppercase">{resolvedParams.currency} Balance</p>
            {isLoading ? <Skeleton className="h-10 w-40 mt-2" /> : (
              <p className="font-mono font-tab text-4xl font-medium mt-1">
                {parseFloat(wallet?.balance ?? '0').toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 8 })}
              </p>
            )}
          </div>
          {wallet?.frozen && <span className="stamp text-brick">Frozen</span>}
        </div>
        <div className="flex gap-2 mt-4">
          <Link href="/exchange" className="bg-emerald text-white text-sm font-medium px-4 py-2 rounded-md hover:bg-emerald/90 transition-colors">Buy</Link>
          <Link href="/exchange" className="bg-brick text-white text-sm font-medium px-4 py-2 rounded-md hover:bg-brick/90 transition-colors">Sell</Link>
          <Link href="/transactions" className="border border-paper/20 text-paper/80 text-sm font-medium px-4 py-2 rounded-md hover:bg-ink2 transition-colors">History</Link>
        </div>
      </div>

      <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
        <div className="p-5 pb-3">
          <h2 className="font-display font-semibold">Transaction History</h2>
        </div>
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide border-y border-paper2">
                <th className="font-medium px-5 py-2.5">Type</th>
                <th className="font-medium px-5 py-2.5">Amount</th>
                <th className="font-medium px-5 py-2.5">Description</th>
                <th className="font-medium px-5 py-2.5">Date</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading ? (
                <tr><td colSpan={4} className="px-5 py-8 text-center text-sm text-muted">Loading…</td></tr>
              ) : wallet?.transactions?.length === 0 ? (
                <tr><td colSpan={4} className="px-5 py-8 text-center text-sm text-muted">No transactions yet.</td></tr>
              ) : wallet?.transactions?.map((t: WalletTransaction) => (
                <tr key={t.id}>
                  <td className="px-5 py-3">
                    <span className={`stamp ${t.type === 'credit' ? 'text-emerald' : 'text-brick'}`}>{t.type}</span>
                  </td>
                  <td className={`px-5 py-3 font-mono font-tab ${t.type === 'credit' ? 'text-emerald' : 'text-brick'}`}>
                    {t.type === 'credit' ? '+' : '-'}{t.amount}
                  </td>
                  <td className="px-5 py-3 text-muted">{t.description}</td>
                  <td className="px-5 py-3 text-muted font-mono text-xs">{new Date(t.created_at).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </>
  )
}
