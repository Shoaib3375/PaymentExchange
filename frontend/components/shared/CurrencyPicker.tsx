'use client'
import { useState, useRef, useEffect } from 'react'
import type { Currency } from '@/lib/types'

interface Props {
  currencies: Currency[]
  value: string
  onChange: (code: string) => void
  label?: string
  align?: 'left' | 'right'
}

const CATS = ['all', 'fiat', 'stable', 'coin'] as const

export default function CurrencyPicker({ currencies, value, onChange, label, align = 'left' }: Props) {
  const [open, setOpen] = useState(false)
  const [cat, setCat] = useState<string>('all')
  const [q, setQ] = useState('')
  const ref = useRef<HTMLDivElement>(null)

  const selected = currencies.find((c) => c.code === value)

  const filtered = currencies.filter((c) => {
    const matchCat = cat === 'all' || (cat === 'stable' ? c.type === 'stablecoin' : cat === 'coin' ? c.type === 'crypto' : c.type === 'fiat')
    const matchQ = !q || c.code.toLowerCase().includes(q.toLowerCase()) || c.name.toLowerCase().includes(q.toLowerCase())
    return matchCat && matchQ
  })

  useEffect(() => {
    const handler = (e: MouseEvent) => { if (ref.current && !ref.current.contains(e.target as Node)) setOpen(false) }
    document.addEventListener('mousedown', handler)
    return () => document.removeEventListener('mousedown', handler)
  }, [])

  return (
    <div className="relative" ref={ref}>
      {label && <label className="text-paper/50 text-[11px] uppercase tracking-wide block mb-1.5">{label}</label>}
      <button
        type="button"
        onClick={() => setOpen((o) => !o)}
        className="w-full flex items-center gap-2 bg-ink2 rounded-md px-3 py-2.5 hover:bg-[#22394A] transition-colors"
      >
        <span
          className="w-6 h-6 rounded-full flex items-center justify-center text-[10px] font-semibold shrink-0 text-white overflow-hidden flex-shrink-0"
          style={{ background: selected?.image_path ? 'transparent' : '#1B323F' }}
        >
          {selected?.image_path ? (
            <img src={`${process.env.NEXT_PUBLIC_API_BASE_URL}/currencies/${selected.code}/image`} alt={selected.code} className="w-full h-full object-cover" onError={(e) => { e.currentTarget.style.display = 'none'; e.currentTarget.parentElement!.textContent = selected.symbol; }} />
          ) : (
            selected?.symbol ?? '?'
          )}
        </span>
        <span className="text-sm font-mono font-medium text-paper">{value}</span>
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="rgba(242,244,239,0.5)" strokeWidth="2" className="ml-auto"><path d="M6 9l6 6 6-6"/></svg>
      </button>

      {open && (
        <div className={`gw-picker ${align === 'right' ? 'right-0 left-auto' : ''}`}>
          <div className="p-2.5 border-b border-ink2">
            <input
              type="text"
              value={q}
              onChange={(e) => setQ(e.target.value)}
              className="bg-ink2 rounded-md px-2.5 py-1.5 text-sm text-paper outline-none w-full placeholder:text-paper/40"
              placeholder="Search…"
              autoFocus
            />
            <div className="flex flex-wrap gap-1 mt-2">
              {CATS.map((c) => (
                <button
                  key={c}
                  type="button"
                  onClick={() => setCat(c)}
                  className={`cat-chip text-[10px] font-mono px-2 py-0.5 rounded-full border ${cat === c ? 'active' : ''}`}
                >
                  {c === 'all' ? 'All' : c === 'fiat' ? 'Fiat' : c === 'stable' ? 'Stable' : 'Coins'}
                </button>
              ))}
            </div>
          </div>
          <div className="max-h-44 overflow-y-auto p-1.5">
            {filtered.length === 0 ? (
              <p className="p-5 text-center text-xs text-paper/50">No currencies match.</p>
            ) : filtered.map((c) => (
              <div
                key={c.code}
                className="curr-row"
                onClick={() => { onChange(c.code); setOpen(false); setQ('') }}
              >
                <span className="w-6 h-6 rounded-full flex items-center justify-center text-[10px] font-semibold text-white shrink-0 overflow-hidden flex-shrink-0" style={{ background: c.image_path ? 'transparent' : '#1B323F' }}>
                  {c.image_path ? (
                    <img src={`${process.env.NEXT_PUBLIC_API_BASE_URL}/currencies/${c.code}/image`} alt={c.code} className="w-full h-full object-cover" onError={(e) => { e.currentTarget.style.display = 'none'; e.currentTarget.parentElement!.textContent = c.symbol; }} />
                  ) : (
                    c.symbol
                  )}
                </span>
                <span className="text-sm text-paper flex-1">{c.name}</span>
                <span className="text-xs font-mono text-paper/40">{c.code}</span>
              </div>
            ))}
          </div>
        </div>
      )}
    </div>
  )
}
