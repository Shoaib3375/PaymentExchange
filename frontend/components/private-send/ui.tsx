'use client'
import { useEffect, useRef, useState, type ReactNode } from 'react'

export { BRAND_PARTS, CARD, FIELD, LABEL, BTN_PRIMARY, BTN_GHOST, PILL, NET_CHIP, HEADING } from './theme'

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

/** Coin image from the assets API; the letter badge when there is no image or it fails to load. */
export function AssetIcon({ asset, imageUrl, size = 28 }: { asset: string; imageUrl?: string | null; size?: number }) {
  const [failed, setFailed] = useState(false)
  useEffect(() => setFailed(false), [imageUrl])
  if (!imageUrl || failed) return <AssetBadge asset={asset} size={size} />
  return (
    <span
      aria-hidden="true"
      data-testid="ps-asset-img"
      style={{ width: size, height: size }}
      className="inline-flex items-center justify-center rounded-full overflow-hidden bg-paper ring-1 ring-paper/20 shrink-0"
    >
      <img src={imageUrl} alt="" className="w-full h-full object-cover" onError={() => setFailed(true)} />
    </span>
  )
}

/** A small icon placed inline before an asset ticker in text. */
export function InlineAssetIcon({ asset, imageUrl }: { asset: string; imageUrl?: string | null }) {
  return (
    <span className="inline-flex align-middle mr-1.5 -mt-0.5">
      <AssetIcon asset={asset} imageUrl={imageUrl} size={18} />
    </span>
  )
}
