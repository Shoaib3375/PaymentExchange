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
          <div className="inline-flex items-center bg-[#13222C]/90 border border-gold/15 rounded-full p-1 text-xs font-medium shadow-sm">
            {[0.1, 0.5, 1.0].map(amt => (
              <button
                key={amt}
                onClick={() => handleAmountClick(amt)}
                className={`px-3.5 py-1 rounded-full transition-all ${
                  selectedAmount === amt
                    ? 'bg-gold text-ink font-bold shadow-[0_0_10px_rgba(201,162,39,0.3)]'
                    : 'text-muted hover:text-[#F3F6F4]'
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
            className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-muted pointer-events-none"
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
            className="w-full pl-9 pr-4 py-2 bg-[#13222C]/90 border border-gold/15 focus:border-gold/40 focus:ring-1 focus:ring-gold/40 rounded-full text-xs text-[#F3F6F4] placeholder-muted focus:outline-none shadow-sm transition-all"
          />
        </div>
      </div>

      {/* Exchangers Table container */}
      <div className="bg-[#13222C]/75 backdrop-blur-md border border-gold/15 rounded-2xl overflow-hidden shadow-xl">
        <div className="overflow-x-auto">
          <table className="w-full text-left text-xs">
            <thead>
              <tr className="border-b border-white/5 text-[#8FA3AD] text-[11px] font-semibold uppercase tracking-wider select-none bg-white/[0.02]">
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
            <tbody className="divide-y divide-white/[0.04] font-mono">
              {filtered.map(ex => {
                const isBest = ex.is_best

                return (
                  <tr
                    key={ex.identifier}
                    className="hover:bg-gold/[0.04] transition-colors group"
                  >
                    {/* Rank */}
                    <td className="py-4 px-4 text-center text-muted font-normal">{ex.rank}</td>

                    {/* Exchanger logo & name */}
                    <td className="py-4 px-4 font-sans font-medium text-[#F3F6F4]">
                      <Link
                        href={`/market/exchangers/${ex.identifier}`}
                        className="flex items-center gap-2.5 group/name hover:opacity-90 transition-opacity"
                      >
                        {ex.logo_url ? (
                          <img
                            src={ex.logo_url}
                            alt=""
                            className="w-7 h-7 rounded-full object-contain shrink-0 bg-white/5 p-0.5 border border-white/10 group-hover/name:scale-105 transition-transform"
                            loading="lazy"
                          />
                        ) : (
                          <span className="w-7 h-7 rounded-full bg-gold/10 text-gold border border-gold/20 flex items-center justify-center text-[10px] font-bold">
                            {ex.name.slice(0, 2)}
                          </span>
                        )}
                        <span className="font-semibold text-sm group-hover/name:text-gold transition-colors">
                          {ex.name}
                        </span>
                      </Link>
                    </td>

                    {/* Payout quote */}
                    <td className="py-4 px-4 text-right font-semibold text-[#F3F6F4] text-sm">
                      {ex.payout_amount.toFixed(6)}{' '}
                      <span className="text-[11px] font-normal text-[#8FA3AD]">{ex.payout_asset}</span>
                    </td>

                    {/* Vs. best */}
                    <td className="py-4 px-4 text-center font-sans">
                      {isBest ? (
                        <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-emerald/10 text-emerald border border-emerald/20">
                          Best rate
                        </span>
                      ) : (
                        <span className="text-xs font-mono text-[#8FA3AD]">
                          {ex.diff_usd >= 0 ? '' : '-'}$
                          {Math.abs(ex.diff_usd).toFixed(2)}
                        </span>
                      )}
                    </td>

                    {/* Avg. time */}
                    <td className="py-4 px-4 text-center font-sans text-xs text-[#8FA3AD]">
                      ~{ex.avg_time_minutes} min
                    </td>

                    {/* Rate types */}
                    <td className="py-4 px-4 text-center font-sans text-xs text-[#8FA3AD] hidden md:table-cell">
                      {ex.rate_types}
                    </td>

                    {/* Action Profile button */}
                    <td className="py-4 px-4 text-right font-sans">
                      <Link
                        href={`/market/exchangers/${ex.identifier}`}
                        className="inline-flex items-center justify-center px-4 py-1.5 rounded-full text-xs font-semibold bg-[#13222C] hover:bg-gold hover:text-ink text-[#F3F6F4] border border-gold/25 hover:border-gold shadow-[0_0_10px_rgba(201,162,39,0.15)] hover:shadow-[0_0_15px_rgba(201,162,39,0.35)] transition-all hover:scale-105"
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
