'use client'

import { useState, useMemo } from 'react'
import Link from 'next/link'
import type { ExchangerQuote } from '@/lib/types'

interface ExchangersTableProps {
  initialQuotes: ExchangerQuote[]
  benchmarkAssetPair?: string
  currentAmount?: number
  onAmountChange?: (amt: number) => void
}

export default function ExchangersTable({
  initialQuotes,
  benchmarkAssetPair = 'BTC → ETH',
  currentAmount = 0.1,
  onAmountChange,
}: ExchangersTableProps) {
  const [search, setSearch] = useState('')
  const [selectedAmount, setSelectedAmount] = useState<number>(currentAmount)

  const handleAmountClick = (amt: number) => {
    setSelectedAmount(amt)
    onAmountChange?.(amt)
  }

  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase()
    if (!q) return initialQuotes
    return initialQuotes.filter(
      ex =>
        ex.name.toLowerCase().includes(q) ||
        ex.identifier.toLowerCase().includes(q)
    )
  }, [initialQuotes, search])

  return (
    <div className="space-y-4">
      {/* Controls row */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        {/* Quick Amount presets */}
        <div className="flex items-center gap-2">
          <div className="inline-flex items-center bg-white dark:bg-ink2 border border-paper2 dark:border-paper2/10 rounded-full p-1 text-xs font-medium">
            {[0.1, 0.5, 1.0].map(amt => (
              <button
                key={amt}
                onClick={() => handleAmountClick(amt)}
                className={`px-3 py-1 rounded-full transition-colors ${
                  selectedAmount === amt
                    ? 'bg-ink dark:bg-paper text-white dark:text-ink font-semibold'
                    : 'text-muted hover:text-ink dark:hover:text-paper'
                }`}
              >
                {amt} BTC
              </button>
            ))}
          </div>
        </div>

        {/* Search input */}
        <div className="relative w-full sm:w-64">
          <svg
            className="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-muted pointer-events-none"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="2"
          >
            <circle cx="11" cy="11" r="8" />
            <path d="M21 21l-4.35-4.35" />
          </svg>
          <input
            type="text"
            value={search}
            onChange={e => setSearch(e.target.value)}
            placeholder="Search an exchanger"
            className="w-full pl-9 pr-4 py-2 bg-white dark:bg-ink2 border border-paper2 dark:border-paper2/10 rounded-full text-xs text-ink dark:text-paper placeholder-muted focus:outline-none focus:ring-1 focus:ring-gold"
          />
        </div>
      </div>

      {/* Exchangers Table container */}
      <div className="bg-white/80 dark:bg-ink2/70 border border-paper2 dark:border-paper2/10 rounded-2xl overflow-hidden shadow-sm">
        <div className="overflow-x-auto">
          <table className="w-full text-left text-xs">
            <thead>
              <tr className="border-b border-paper2 dark:border-paper2/10 text-muted font-medium select-none">
                <th className="py-3.5 px-4 w-10 text-center">#</th>
                <th className="py-3.5 px-4">Exchanger</th>
                <th className="py-3.5 px-4 text-right">
                  {benchmarkAssetPair}, {selectedAmount} BTC
                </th>
                <th className="py-3.5 px-4 text-center">Vs. best</th>
                <th className="py-3.5 px-4 text-center">Avg. time</th>
                <th className="py-3.5 px-4 text-center hidden md:table-cell">Rate types</th>
                <th className="py-3.5 px-4 text-right w-24">Action</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2 dark:divide-paper2/10 font-mono">
              {filtered.map(ex => {
                const isBest = ex.is_best

                return (
                  <tr
                    key={ex.identifier}
                    className="hover:bg-paper/50 dark:hover:bg-paper/5 transition-colors group"
                  >
                    {/* Rank */}
                    <td className="py-4 px-4 text-center text-muted font-normal">{ex.rank}</td>

                    {/* Exchanger logo & name */}
                    <td className="py-4 px-4 font-sans font-medium text-ink dark:text-paper">
                      <Link
                        href={`/market/exchangers/${ex.identifier}`}
                        className="flex items-center gap-2.5 group/name hover:opacity-80 transition-opacity"
                      >
                        {ex.logo_url ? (
                          <img
                            src={ex.logo_url}
                            alt=""
                            className="w-7 h-7 rounded-full object-contain shrink-0 bg-white border border-paper2 dark:border-paper2/10 group-hover/name:scale-105 transition-transform"
                            loading="lazy"
                          />
                        ) : (
                          <span className="w-7 h-7 rounded-full bg-gold/10 text-gold flex items-center justify-center text-[10px] font-bold">
                            {ex.name.slice(0, 2)}
                          </span>
                        )}
                        <span className="font-semibold text-sm group-hover/name:text-gold transition-colors">
                          {ex.name}
                        </span>
                      </Link>
                    </td>

                    {/* Payout quote */}
                    <td className="py-4 px-4 text-right font-semibold text-ink dark:text-paper text-sm">
                      {ex.payout_amount.toFixed(6)}{' '}
                      <span className="text-[11px] font-normal text-muted">{ex.payout_asset}</span>
                    </td>

                    {/* Vs. best */}
                    <td className="py-4 px-4 text-center font-sans">
                      {isBest ? (
                        <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-emerald/10 text-emerald border border-emerald/20">
                          Best rate
                        </span>
                      ) : (
                        <span className="text-xs font-mono text-muted">
                          {ex.diff_usd >= 0 ? '' : '-'}$
                          {Math.abs(ex.diff_usd).toFixed(2)}
                        </span>
                      )}
                    </td>

                    {/* Avg. time */}
                    <td className="py-4 px-4 text-center font-sans text-xs text-muted">
                      ~{ex.avg_time_minutes} min
                    </td>

                    {/* Rate types */}
                    <td className="py-4 px-4 text-center font-sans text-xs text-muted hidden md:table-cell">
                      {ex.rate_types}
                    </td>

                    {/* Action Profile button */}
                    <td className="py-4 px-4 text-right font-sans">
                      <Link
                        href={`/market/exchangers/${ex.identifier}`}
                        className="inline-flex items-center justify-center px-4 py-1.5 rounded-full text-xs font-semibold bg-white dark:bg-ink hover:bg-paper2 dark:hover:bg-ink2 border border-paper2 dark:border-paper2/20 text-ink dark:text-paper shadow-sm transition-all hover:scale-105"
                      >
                        Profile
                      </Link>
                    </td>
                  </tr>
                )
              })}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  )
}
