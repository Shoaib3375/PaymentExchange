'use client'

import { useState, useMemo, useEffect } from 'react'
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
  const [coins, setCoins] = useState<MarketCoin[]>(initialCoins)
  const [isLive, setIsLive] = useState(false)
  const [flashMap, setFlashMap] = useState<Record<string, 'up' | 'down'>>({})
  const [search, setSearch] = useState('')
  const [period, setPeriod] = useState<'1d' | '7d' | '30d'>('30d')

  // Real-time live feed from Binance Public WebSocket
  useEffect(() => {
    let ws: WebSocket | null = null
    let flashTimeout: NodeJS.Timeout | null = null

    try {
      ws = new WebSocket('wss://stream.binance.com:9443/ws/!miniTicker@arr')

      ws.onopen = () => {
        setIsLive(true)
      }

      ws.onmessage = (event) => {
        try {
          const tickers = JSON.parse(event.data)
          if (!Array.isArray(tickers)) return

          const tickerMap = new Map<string, { price: number; open: number; volume: number }>()
          for (const t of tickers) {
            tickerMap.set(t.s, {
              price: parseFloat(t.c),
              open: parseFloat(t.o),
              volume: parseFloat(t.q) || 0,
            })
          }

          setCoins((prevCoins) => {
            const nextFlashes: Record<string, 'up' | 'down'> = {}
            let changed = false

            const updated = prevCoins.map((coin) => {
              const pairSymbol = `${coin.symbol.toUpperCase()}USDT`
              const live = tickerMap.get(pairSymbol)
              if (!live || isNaN(live.price)) return coin

              if (Math.abs(live.price - coin.price_usdt) > 0.0000001) {
                changed = true
                nextFlashes[coin.code] = live.price > coin.price_usdt ? 'up' : 'down'
                const change24h = live.open > 0 ? ((live.price - live.open) / live.open) * 100 : coin.change_24h
                return {
                  ...coin,
                  price_usdt: live.price,
                  change_24h: Number(change24h.toFixed(2)),
                  volume_24h_usd: live.volume > 0 ? live.volume : coin.volume_24h_usd,
                }
              }
              return coin
            })

            if (changed && Object.keys(nextFlashes).length > 0) {
              setFlashMap(nextFlashes)
              if (flashTimeout) clearTimeout(flashTimeout)
              flashTimeout = setTimeout(() => setFlashMap({}), 700)
              return updated
            }
            return prevCoins
          })
        } catch {
          // ignore parsing error
        }
      }

      ws.onerror = () => {
        setIsLive(false)
      }

      ws.onclose = () => {
        setIsLive(false)
      }
    } catch {
      setIsLive(false)
    }

    return () => {
      if (ws) ws.close()
      if (flashTimeout) clearTimeout(flashTimeout)
    }
  }, [])

  const filtered = useMemo(() => {
    const q = search.trim().toLowerCase()
    if (!q) return coins
    return coins.filter(
      c => c.name.toLowerCase().includes(q) || c.symbol.toLowerCase().includes(q)
    )
  }, [coins, search])

  return (
    <div className="space-y-4">
      {/* Controls row */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div className="flex flex-wrap items-center gap-3">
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

          {/* Binance live indicator badge */}
          <div className="inline-flex items-center gap-2 px-3 py-1.5 rounded-full bg-white/[0.03] border border-gold/15 text-[11px] font-mono select-none">
            <span
              className={`w-2 h-2 rounded-full transition-colors ${
                isLive
                  ? 'bg-emerald animate-pulse shadow-[0_0_8px_rgba(16,185,129,0.8)]'
                  : 'bg-gold/80'
              }`}
            />
            <span className="text-[#8FA3AD]">
              {isLive ? 'Binance Live Feed' : 'Binance Public API'}
            </span>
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
            placeholder="Search a coin"
            className="w-full pl-9 pr-4 py-2 bg-[#13222C]/90 border border-gold/15 focus:border-gold/40 focus:ring-1 focus:ring-gold/40 rounded-full text-xs text-[#F3F6F4] placeholder-muted focus:outline-none shadow-sm transition-all"
          />
        </div>
      </div>

      {/* Coins Table container */}
      <div className="bg-[#13222C]/75 backdrop-blur-md border border-gold/15 rounded-2xl overflow-hidden shadow-xl">
        <div className="overflow-x-auto">
          <table className="w-full text-left text-xs">
            <thead>
              <tr className="border-b border-white/5 text-[#8FA3AD] text-[11px] font-semibold uppercase tracking-wider select-none bg-white/[0.02]">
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
            <tbody className="divide-y divide-white/[0.04] font-mono">
              {filtered.map(coin => {
                const is24hPos = coin.change_24h >= 0
                const is7dPos  = coin.change_7d >= 0
                const is30dPos = coin.change_30d >= 0
                const flash = flashMap[coin.code]

                return (
                  <tr
                    key={coin.code}
                    className="hover:bg-gold/[0.04] transition-colors group"
                  >
                    {/* Rank */}
                    <td className="py-4 px-4 text-center text-muted font-normal">{coin.rank}</td>

                    {/* Coin name & icon */}
                    <td className="py-4 px-4 font-sans font-medium text-[#F3F6F4]">
                      <div className="flex items-center gap-2.5">
                        <img
                          src={coin.image_url}
                          alt={coin.name}
                          className="w-7 h-7 rounded-full object-contain shrink-0 bg-white/5 p-0.5 border border-white/10"
                          loading="lazy"
                        />
                        <div className="flex items-baseline gap-1.5">
                          <span className="font-semibold text-sm group-hover:text-gold transition-colors">{coin.name}</span>
                          <span className="text-[10px] font-mono text-muted uppercase bg-white/5 px-1.5 py-0.5 rounded border border-white/5">
                            {coin.symbol}
                          </span>
                        </div>
                      </div>
                    </td>

                    {/* Price, USDT */}
                    <td className="py-4 px-4 text-right font-semibold text-[#F3F6F4] text-sm">
                      <span
                        className={`inline-block px-1.5 py-0.5 rounded transition-all duration-300 ${
                          flash === 'up'
                            ? 'bg-emerald/20 text-emerald shadow-[0_0_8px_rgba(16,185,129,0.3)] scale-105'
                            : flash === 'down'
                            ? 'bg-rose-500/20 text-rose-400 shadow-[0_0_8px_rgba(244,63,94,0.3)] scale-105'
                            : ''
                        }`}
                      >
                        {coin.price_usdt < 1
                          ? coin.price_usdt.toFixed(coin.price_usdt < 0.0001 ? 7 : 5)
                          : coin.price_usdt.toLocaleString(undefined, {
                              minimumFractionDigits: 2,
                              maximumFractionDigits: 2,
                            })}
                      </span>
                    </td>

                    {/* 24h */}
                    <td
                      className={`py-4 px-4 text-right font-semibold ${
                        is24hPos ? 'text-emerald' : 'text-rose-500'
                      }`}
                    >
                      {is24hPos ? '+' : ''}
                      {coin.change_24h.toFixed(2)} %
                    </td>

                    {/* 7d */}
                    <td
                      className={`py-4 px-4 text-right font-semibold ${
                        is7dPos ? 'text-emerald' : 'text-rose-500'
                      }`}
                    >
                      {is7dPos ? '+' : ''}
                      {coin.change_7d.toFixed(2)} %
                    </td>

                    {/* 30d */}
                    <td
                      className={`py-4 px-4 text-right font-semibold ${
                        is30dPos ? 'text-emerald' : 'text-rose-500'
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
