'use client'
import { useEffect, useState } from 'react'
import { QUOTE_EXPIRED_NOTE } from '@/lib/privateSend/copy'
import { announceAt, formatCountdown } from '@/lib/privateSend/format'
import { BTN_GHOST, BTN_PRIMARY } from './ui'

interface Props {
  secondsLeft: number
  totalSeconds?: number
  refreshing?: boolean
  onRefresh: () => void
}

/** Visible m:ss and bar. The live region speaks only at 60, 30, 10 and 0 seconds, never every tick. */
export function QuoteTimer({ secondsLeft, totalSeconds = 120, refreshing, onRefresh }: Props) {
  const expired = secondsLeft <= 0
  const [spoken, setSpoken] = useState('')
  useEffect(() => {
    if (!announceAt(secondsLeft)) return
    setSpoken(secondsLeft === 0 ? 'Quote expired. Refresh to continue.' : `Quote expires in ${secondsLeft} seconds.`)
  }, [secondsLeft])
  const pct = Math.max(0, Math.min(100, (secondsLeft / Math.max(1, totalSeconds)) * 100))
  return (
    <div className="space-y-2">
      <div className="flex items-center justify-between gap-3">
        <p className="text-xs font-mono text-[#8FA3AD]">
          {expired ? (
            <span data-testid="ps-countdown" className="text-brick font-bold">Expired</span>
          ) : (
            <>Quote valid <span data-testid="ps-countdown" className="text-[#F3F6F4] font-bold">{formatCountdown(secondsLeft)}</span></>
          )}
        </p>
        <button type="button" onClick={onRefresh} disabled={refreshing} className={expired ? `${BTN_PRIMARY} !w-auto !min-h-[36px] !py-1.5 text-sm` : `${BTN_GHOST} !min-h-[36px] !py-1.5 text-xs`}>
          {refreshing ? 'Refreshing…' : 'Refresh quote'}
        </button>
      </div>
      <div aria-hidden="true" className="h-1 rounded-full bg-white/10 overflow-hidden">
        <div className={`h-full ${expired ? 'bg-brick' : 'bg-gold'} motion-safe:transition-[width] motion-safe:duration-1000 ease-linear`} style={{ width: `${pct}%` }} />
      </div>
      {expired && <p className="text-xs text-[#F3F6F4]">{QUOTE_EXPIRED_NOTE}</p>}
      <p role="status" aria-live="polite" className="sr-only">{spoken}</p>
    </div>
  )
}
