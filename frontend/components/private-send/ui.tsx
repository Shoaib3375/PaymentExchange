'use client'
import { useEffect, useRef, useState, type ReactNode } from 'react'

/** Theme constants for Private Send. Same recipe as the guest swap card, so one place decides the look. */
export const BRAND_PARTS = ['Payment', 'Exchange'] as const

export const CARD = 'bg-[#13222C]/90 backdrop-blur-md border border-gold/20 rounded-2xl p-5 sm:p-6 shadow-2xl text-[#F3F6F4] font-body'
export const FIELD =
  'w-full bg-[#0F1D2A] border border-white/10 rounded-xl px-4 py-3 text-[#F3F6F4] font-body placeholder:text-[#7F93A6] focus-visible:border-gold/60'
export const LABEL = 'block text-xs font-mono uppercase tracking-wider text-[#8FA3AD] mb-1.5'
export const BTN_PRIMARY =
  'inline-flex items-center justify-center min-h-[44px] w-full bg-gold text-ink font-body font-semibold rounded-xl px-4 py-3 hover:opacity-90 motion-safe:transition-opacity disabled:opacity-40 disabled:cursor-not-allowed'
export const BTN_GHOST =
  'inline-flex items-center justify-center min-h-[44px] border border-white/15 text-[#F3F6F4] font-body font-medium rounded-xl px-4 py-3 hover:bg-white/5 motion-safe:transition-colors disabled:opacity-40'
export const PILL =
  'inline-block px-2.5 py-0.5 rounded-full text-[10px] font-mono font-bold tracking-wider uppercase bg-gold/15 text-gold border border-gold/30'
export const NET_CHIP = 'text-[10px] font-mono text-[#8FA3AD] bg-white/5 border border-white/10 px-2 py-0.5 rounded-full'
export const HEADING = 'font-display font-bold text-[#F3F6F4] tracking-tight'

const TONES = {
  info: 'border-white/10 bg-white/5 text-[#F3F6F4]',
  warn: 'border-gold/40 bg-gold/10 text-[#F3F6F4]',
  error: 'border-brick/60 bg-brick/10 text-[#F3F6F4]',
  ok: 'border-emerald/50 bg-emerald/10 text-[#F3F6F4]',
} as const

interface NoticeProps {
  tone?: keyof typeof TONES
  role?: 'alert' | 'status' | 'note'
  children: ReactNode
  testId?: string
  className?: string
}

/** A bordered message box. */
export function Notice({ tone = 'info', role, children, testId, className = '' }: NoticeProps) {
  return (
    <div role={role} data-testid={testId} className={`rounded-xl border p-3 text-sm ${TONES[tone]} ${className}`}>
      {children}
    </div>
  )
}

/** Copies a value and says so in a polite live region next to the button. */
export function CopyButton({ value, label }: { value: string; label: string }) {
  const [copied, setCopied] = useState(false)
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null)
  useEffect(() => () => { if (timer.current) clearTimeout(timer.current) }, [])
  async function copy() {
    try {
      await navigator.clipboard.writeText(value)
      setCopied(true)
      if (timer.current) clearTimeout(timer.current)
      timer.current = setTimeout(() => setCopied(false), 2000)
    } catch {
      /* clipboard blocked: the value is selectable text */
    }
  }
  return (
    <span className="inline-flex items-center gap-2">
      <button
        type="button"
        onClick={copy}
        aria-label={`Copy ${label}`}
        className="min-h-[36px] px-3 rounded-lg border border-gold/40 text-gold text-xs font-mono font-bold uppercase tracking-wider hover:bg-gold/10"
      >
        Copy
      </button>
      <span aria-live="polite" className="text-xs text-[#4CC38A] min-w-[3.5rem]">{copied ? 'Copied' : ''}</span>
    </span>
  )
}

export function SrOnly({ children }: { children: ReactNode }) {
  return <span className="sr-only">{children}</span>
}

/** Round letter badge with a stable hue per ticker. */
export function AssetBadge({ asset, size = 28 }: { asset: string; size?: number }) {
  let h = 0
  for (const c of asset) h = (h * 31 + c.charCodeAt(0)) % 360
  return (
    <span
      aria-hidden="true"
      style={{ width: size, height: size, background: `hsl(${h} 45% 32%)`, fontSize: size * 0.42 }}
      className="inline-flex items-center justify-center rounded-full font-mono font-bold text-white shrink-0"
    >
      {asset.slice(0, 1)}
    </span>
  )
}
