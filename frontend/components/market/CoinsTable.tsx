'use client'

import { useState, useMemo } from 'react'
import Link from 'next/link'
import type { MarketCoin } from '@/lib/types'
import SparklineChart from './SparklineChart'

interface CoinsTableProps {
  initialCoins: MarketCoin[]
}

function formatVolume(val: number): string {
  if (val >= 1e12) return `$${(val / 1e12).toFixed(3)} T`
  if (val >= 1e9)  return `$${(val / 1e9).toFixed(2)} B`
  if (val >= 1e6)  return `$${(val / 1e6).toFixed(2)} M`
  return `$${val.toLocaleString()}`
}

export default function CoinsTable({ initialCoins }: CoinsTableProps) {
  const [search, setSearch] = useState('')
  const [period, setPeriod] = useState<'1d' | '7d' | '30d'>('30d')

  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase()
    if (!q) return initialCoins
    return initialCoins.filter(
      c => c.name.toLowerCase().includes(q) || c.symbol.toLowerCase().includes(q)
    )
  }, [initialCoins, search])

  return (
    <div className="space-y-4">
      {/* Controls row */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div className="flex items-center gap-2">
          {/* Period selector pills */}
          <div className="inline-flex items-center bg-white dark:bg-ink2 border border-paper2 dark:border-paper2/10 rounded-full p-1 text-xs font-medium">
            <button
              onClick={() => setPeriod('1d')}
              className={`px-3 py-1 rounded-full transition-colors ${
                period === '1d'
                  ? 'bg-ink dark:bg-paper text-white dark:text-ink font-semibold'
                  : 'text-muted hover:text-ink dark:hover:text-paper'
              }`}
            >
              1 day
            </button>
            <button
              onClick={() => setPeriod('7d')}
              className={`px-3 py-1 rounded-full transition-colors ${
                period === '7d'
                  ? 'bg-ink dark:bg-paper text-white dark:text-ink font-semibold'
                  : 'text-muted hover:text-ink dark:hover:text-paper'
              }`}
            >
              7 days
            </button>
            <button
              onClick={() => setPeriod('30d')}
              className={`px-3 py-1 rounded-full transition-colors ${
                period === '30d'
                  ? 'bg-ink dark:bg-paper text-white dark:text-ink font-semibold'
                  : 'text-muted hover:text-ink dark:hover:text-paper'
              }`}
            >
              30 days
            </button>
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
            placeholder="Search a coin"
            className="w-full pl-9 pr-4 py-2 bg-white dark:bg-ink2 border border-paper2 dark:border-paper2/10 rounded-full text-xs text-ink dark:text-paper placeholder-muted focus:outline-none focus:ring-1 focus:ring-gold"
          />
        </div>
      </div>

      {/* Coins Table container */}
      <div className="bg-white/80 dark:bg-ink2/70 border border-paper2 dark:border-paper2/10 rounded-2xl overflow-hidden shadow-sm">
        <div className="overflow-x-auto">
          <table className="w-full text-left text-xs">
            <thead>
              <tr className="border-b border-paper2 dark:border-paper2/10 text-muted font-medium select-none">
                <th className="py-3.5 px-4 w-10 text-center">#</th>
                <th className="py-3.5 px-4">Coin</th>
                <th className="py-3.5 px-4 text-right">Price, USDT</th>
                <th className="py-3.5 px-4 text-right">24h</th>
                <th className="py-3.5 px-4 text-right">7 days</th>
                <th className="py-3.5 px-4 text-right">30 days</th>
                <th className="py-3.5 px-4 text-right hidden md:table-cell">Volume 24h</th>
                <th className="py-3.5 px-4 text-center hidden lg:table-cell">Chart, 30 days</th>
                <th className="py-3.5 px-4 text-right w-24">Action</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2 dark:divide-paper2/10 font-mono">
              {filtered.map(coin => {
                const is24hPos = coin.change_24h >= 0
                const is7dPos  = coin.change_7d >= 0
                const is30dPos = coin.change_30d >= 0

                return (
                  <tr
                    key={coin.code}
                    className="hover:bg-paper/50 dark:hover:bg-paper/5 transition-colors group"
                  >
                    {/* Rank */}
                    <td className="py-4 px-4 text-center text-muted font-normal">{coin.rank}</td>

                    {/* Coin name & icon */}
                    <td className="py-4 px-4 font-sans font-medium text-ink dark:text-paper">
                      <div className="flex items-center gap-2.5">
                        <img
                          src={coin.image_url}
                          alt={coin.name}
                          className="w-7 h-7 rounded-full object-contain shrink-0"
                          loading="lazy"
                        />
                        <div className="flex items-baseline gap-1.5">
                          <span className="font-semibold text-sm">{coin.name}</span>
                          <span className="text-[11px] font-mono text-muted uppercase">
                            {coin.symbol}
                          </span>
                        </div>
                      </div>
                    </td>

                    {/* Price, USDT */}
                    <td className="py-4 px-4 text-right font-semibold text-ink dark:text-paper text-sm">
                      {coin.price_usdt < 1
                        ? coin.price_usdt.toFixed(5)
                        : coin.price_usdt.toLocaleString(undefined, {
                            minimumFractionDigits: 2,
                            maximumFractionDigits: 2,
                          })}
                    </td>

                    {/* 24h */}
                    <td
                      className={`py-4 px-4 text-right font-medium ${
                        is24hPos ? 'text-emerald' : 'text-brick'
                      }`}
                    >
                      {is24hPos ? '+' : ''}
                      {coin.change_24h.toFixed(2)} %
                    </td>

                    {/* 7d */}
                    <td
                      className={`py-4 px-4 text-right font-medium ${
                        is7dPos ? 'text-emerald' : 'text-brick'
                      }`}
                    >
                      {is7dPos ? '+' : ''}
                      {coin.change_7d.toFixed(2)} %
                    </td>

                    {/* 30d */}
                    <td
                      className={`py-4 px-4 text-right font-medium ${
                        is30dPos ? 'text-emerald' : 'text-brick'
                      }`}
                    >
                      {is30dPos ? '+' : ''}
                      {coin.change_30d.toFixed(2)} %
                    </td>

                    {/* Volume 24h */}
                    <td className="py-4 px-4 text-right text-muted hidden md:table-cell">
                      {formatVolume(coin.volume_24h_usd)}
                    </td>

                    {/* Chart, 30 days */}
                    <td className="py-4 px-4 text-center hidden lg:table-cell">
                      <div className="inline-flex items-center justify-center">
                        <SparklineChart
                          data={coin.sparkline_30d}
                          width={100}
                          height={28}
                          isPositive={is30dPos}
                        />
                      </div>
                    </td>

                    {/* Action Swap */}
                    <td className="py-4 px-4 text-right font-sans">
                      <Link
                        href={`/exchange?sell=USDT&buy=${encodeURIComponent(coin.code)}`}
                        className="inline-flex items-center justify-center px-4 py-1.5 rounded-full text-xs font-semibold bg-white dark:bg-ink hover:bg-paper2 dark:hover:bg-ink2 border border-paper2 dark:border-paper2/20 text-ink dark:text-paper shadow-sm transition-all hover:scale-105"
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
