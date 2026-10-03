'use client'
import { useState, useEffect, useCallback } from 'react'

const CHECK_INTERVAL_MS = 15_000 // re-check every 15s
const API_BASE = process.env.NEXT_PUBLIC_API_BASE_URL ?? ''

export default function MaintenancePage() {
  const [checking, setChecking] = useState(false)
  const [countdown, setCountdown] = useState(CHECK_INTERVAL_MS / 1000)

  const check = useCallback(async () => {
    setChecking(true)
    try {
      const res = await fetch(`${API_BASE}/v1/status`, { cache: 'no-store' })
      if (res.ok) {
        // Backend is back up — go to dashboard
        window.location.href = '/dashboard'
        return
      }
    } catch {
      // Still down
    }
    setChecking(false)
    setCountdown(CHECK_INTERVAL_MS / 1000)
  }, [])

  // Auto-retry countdown
  useEffect(() => {
    const tick = setInterval(() => {
      setCountdown(c => {
        if (c <= 1) {
          check()
          return CHECK_INTERVAL_MS / 1000
        }
        return c - 1
      })
    }, 1000)
    return () => clearInterval(tick)
  }, [check])

  return (
    <div className="min-h-screen bg-ink flex items-center justify-center px-4">
      <div className="max-w-md w-full text-center space-y-8">
        {/* Icon */}
        <div className="w-20 h-20 rounded-full bg-gold/10 border border-gold/20 flex items-center justify-center mx-auto">
          <svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="#FFB84D" strokeWidth="1.5">
            <path d="M12 2a10 10 0 110 20A10 10 0 0112 2z"/>
            <path d="M12 6v6l4 2"/>
          </svg>
        </div>

        {/* Copy */}
        <div className="space-y-3">
          <h1 className="font-display text-2xl font-bold text-paper tracking-tight">
            We&apos;ll be right back
          </h1>
          <p className="text-paper/50 text-sm leading-relaxed max-w-xs mx-auto">
            AGIO is currently undergoing scheduled maintenance. Your funds are safe.
            We&apos;ll be back up shortly.
          </p>
        </div>

        {/* Auto-retry indicator */}
        <div className="bg-ink2 rounded-xl p-4 space-y-3">
          <div className="flex items-center justify-between text-xs text-paper/40">
            <span>Checking again in</span>
            <span className="font-mono font-semibold text-paper/60">{countdown}s</span>
          </div>
          <div className="h-1 bg-ink rounded-full overflow-hidden">
            <div
              className="h-full bg-gold/60 rounded-full transition-all duration-1000"
              style={{ width: `${(countdown / (CHECK_INTERVAL_MS / 1000)) * 100}%` }}
            />
          </div>
        </div>

        {/* Manual retry */}
        <button
          onClick={check}
          disabled={checking}
          className="w-full py-3 rounded-xl bg-gold text-ink font-semibold text-sm hover:opacity-90 transition-opacity disabled:opacity-50"
        >
          {checking ? (
            <span className="flex items-center justify-center gap-2">
              <svg className="animate-spin w-4 h-4" viewBox="0 0 24 24" fill="none">
                <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"/>
                <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/>
              </svg>
              Checking…
            </span>
          ) : 'Check again now'}
        </button>

        <p className="text-xs text-paper/20 font-mono">
          Status updates at{' '}
          <a href="https://status.agio.com" target="_blank" rel="noopener noreferrer"
            className="underline hover:text-paper/40 transition-colors">
            status.agio.com
          </a>
        </p>
      </div>
    </div>
  )
}
