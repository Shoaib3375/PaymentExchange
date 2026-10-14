'use client'

import { useState, useMemo } from 'react'
import Link from 'next/link'
import type { MarketPair } from '@/lib/types'

interface PairsTableProps {
  initialPairs: MarketPair[]
}

export default function PairsTable({ initialPairs }: PairsTableProps) {
  const [search, setSearch] = useState('')
  const [period, setPeriod] = useState<'1d' | '7d' | '30d'>('1d')

  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase()
    if (!q) return initialPairs
    return initialPairs.filter(
      p =>
        p.sell_asset.toLowerCase().includes(q) ||
        p.buy_asset.toLowerCase().includes(q) ||
        p.sell_name.toLowerCase().includes(q) ||
        p.buy_name.toLowerCase().includes(q) ||
        p.best_exchanger.name.toLowerCase().includes(q)
    )
  }, [initialPairs, search])

  return (
    <div className="space-y-4">
      {/* Controls row */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div className="flex items-center gap-2">
          {/* Period selector pills */}
          <div className="inline-flex items-center bg-[#13222C]/90 border border-gold/15 rounded-full p-1 text-xs font-medium shadow-sm">
            <button
              onClick={() => setPeriod('1d')}
              className={`px-3.5 py-1 rounded-full transition-all ${
                period === '1d'
                  ? 'bg-gold text-ink font-bold shadow-[0_0_10px_rgba(201,162,39,0.3)]'
                  : 'text-muted hover:text-[#F3F6F4]'
              }`}
            >
              1 day
            </button>
            <button
              onClick={() => setPeriod('7d')}
              className={`px-3.5 py-1 rounded-full transition-all ${
                period === '7d'
                  ? 'bg-gold text-ink font-bold shadow-[0_0_10px_rgba(201,162,39,0.3)]'
                  : 'text-muted hover:text-[#F3F6F4]'
              }`}
            >
              7 days
            </button>
            <button
              onClick={() => setPeriod('30d')}
              className={`px-3.5 py-1 rounded-full transition-all ${
                period === '30d'
                  ? 'bg-gold text-ink font-bold shadow-[0_0_10px_rgba(201,162,39,0.3)]'
                  : 'text-muted hover:text-[#F3F6F4]'
              }`}
            >
              30 days
            </button>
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
            placeholder="Search a coin or pair"
            className="w-full pl-9 pr-4 py-2 bg-[#13222C]/90 border border-gold/15 focus:border-gold/40 focus:ring-1 focus:ring-gold/40 rounded-full text-xs text-[#F3F6F4] placeholder-muted focus:outline-none shadow-sm transition-all"
          />
        </div>
      </div>

      {/* Pairs Table */}
      <div className="bg-[#13222C]/75 backdrop-blur-md border border-gold/15 rounded-2xl overflow-hidden shadow-xl">
        <div className="overflow-x-auto">
          <table className="w-full text-left text-xs">
            <thead>
              <tr className="border-b border-white/5 text-[#8FA3AD] text-[11px] font-semibold uppercase tracking-wider select-none bg-white/[0.02]">
                <th className="py-3.5 px-4 w-10 text-center">#</th>
                <th className="py-3.5 px-4">Pair</th>
                <th className="py-3.5 px-4 text-right">Rate per coin</th>
                <th className="py-3.5 px-4 text-right">24h</th>
                <th className="py-3.5 px-4">Best exchanger</th>
                <th className="py-3.5 px-4 text-center">Offers</th>
                <th className="py-3.5 px-4 text-center">Avg. time</th>
                <th className="py-3.5 px-4 text-right w-24">Action</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-white/[0.04] font-mono">
              {filtered.map(pair => {
                const is24hPos = pair.change_24h >= 0

                return (
                  <tr
                    key={`${pair.sell_asset}-${pair.buy_asset}`}
                    className="hover:bg-gold/[0.04] transition-colors group"
                  >
                    {/* Rank */}
                    <td className="py-4 px-4 text-center text-muted font-normal">{pair.rank}</td>

                    {/* Pair with dual icons */}
                    <td className="py-4 px-4 font-sans font-medium text-[#F3F6F4]">
                      <div className="flex items-center gap-2">
                        <div className="flex items-center -space-x-1.5 shrink-0">
                          {pair.sell_image_url ? (
                            <img
                              src={pair.sell_image_url}
                              alt=""
                              className="w-6 h-6 rounded-full border border-white/10 object-contain bg-white/5 p-0.5"
                            />
                          ) : (
                            <span className="w-6 h-6 rounded-full bg-white/10 flex items-center justify-center text-[10px] font-bold text-gold">
                              {pair.sell_asset.slice(0, 2)}
                            </span>
                          )}
                          {pair.buy_image_url ? (
                            <img
                              src={pair.buy_image_url}
                              alt=""
                              className="w-6 h-6 rounded-full border border-white/10 object-contain bg-white/5 p-0.5"
                            />
                          ) : (
                            <span className="w-6 h-6 rounded-full bg-white/10 flex items-center justify-center text-[10px] font-bold text-gold">
                              {pair.buy_asset.slice(0, 2)}
                            </span>
                          )}
                        </div>
                        <span className="font-semibold text-sm group-hover:text-gold transition-colors">
                          {pair.sell_asset} <span className="text-muted font-normal">→</span>{' '}
                          {pair.buy_asset}
                        </span>
                      </div>
                    </td>

                    {/* Rate per coin */}
                    <td className="py-4 px-4 text-right font-semibold text-[#F3F6F4] text-sm">
                      {pair.rate < 0.001
                        ? pair.rate.toFixed(7)
                        : pair.rate < 1
                        ? pair.rate.toFixed(4)
                        : pair.rate.toLocaleString(undefined, {
                            minimumFractionDigits: 1,
                            maximumFractionDigits: 4,
                          })}{' '}
                      <span className="text-[11px] font-normal text-muted">{pair.quote_unit}</span>
                    </td>

                    {/* 24h */}
                    <td
                      className={`py-4 px-4 text-right font-semibold ${
                        is24hPos ? 'text-emerald' : 'text-rose-500'
                      }`}
                    >
                      {is24hPos ? '+' : ''}
                      {pair.change_24h.toFixed(2)} %
                    </td>

                    {/* Best Exchanger */}
                    <td className="py-4 px-4 font-sans font-medium text-[#F3F6F4]">
                      <div className="inline-flex items-center gap-2 bg-white/5 px-2.5 py-1 rounded-lg border border-white/10 group-hover:border-gold/30 transition-colors">
                        {pair.best_exchanger.logo_url ? (
                          <img
                            src={pair.best_exchanger.logo_url}
                            alt=""
                            className="w-4 h-4 rounded-full object-contain shrink-0"
                          />
                        ) : (
                          <span className="w-4 h-4 rounded-full bg-gold/20 text-gold flex items-center justify-center text-[8px] font-bold">
                            {pair.best_exchanger.name.slice(0, 1)}
                          </span>
                        )}
                        <span className="text-xs font-semibold text-gold">{pair.best_exchanger.name}</span>
                      </div>
                    </td>

                    {/* Offers */}
                    <td className="py-4 px-4 text-center font-sans text-xs text-muted">
                      <span className="font-semibold text-[#F3F6F4]">
                        {pair.active_offers}
                      </span>{' '}
                      of {pair.total_offers}
                    </td>

                    {/* Avg. time */}
                    <td className="py-4 px-4 text-center font-sans text-xs text-muted">
                      {pair.avg_time_minutes >= 60 ? (
                        <span>~1 h {pair.avg_time_minutes - 60} min</span>
                      ) : (
                        <span>~{pair.avg_time_minutes} min</span>
                      )}
                    </td>

                    {/* Action Swap */}
                    <td className="py-4 px-4 text-right font-sans">
                      <Link
                        href={`/exchange?sell=${encodeURIComponent(pair.sell_asset)}&buy=${encodeURIComponent(pair.buy_asset)}`}
                        className="inline-flex items-center justify-center px-4 py-1.5 rounded-full text-xs font-semibold bg-gold hover:bg-gold/90 text-ink shadow-[0_0_10px_rgba(201,162,39,0.25)] hover:shadow-[0_0_15px_rgba(201,162,39,0.4)] transition-all hover:scale-105"
                      >
                        Swap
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
