'use client'
import { useEffect, useId, useRef, useState } from 'react'
import { networkLabel } from '@/lib/privateSend/format'
import type { PsAsset } from '@/lib/privateSend/types'
import { AssetIcon, NET_CHIP } from './ui'

interface Props {
  assets: PsAsset[]
  value: number
  onChange: (index: number) => void
  disabled?: boolean
  labelledBy?: string
}

/** Accessible listbox for the asset and network. Arrow keys, Home/End, type-ahead, Enter, Escape. */
export function AssetSelect({ assets, value, onChange, disabled, labelledBy }: Props) {
  const uid = useId()
  const [open, setOpen] = useState(false)
  const [active, setActive] = useState(value)
  const root = useRef<HTMLDivElement>(null)
  const button = useRef<HTMLButtonElement>(null)
  const typed = useRef({ text: '', at: 0 })
  const current = assets[value]

  useEffect(() => {
    if (!open) return
    function onDoc(e: MouseEvent) {
      if (root.current && !root.current.contains(e.target as Node)) setOpen(false)
    }
    document.addEventListener('mousedown', onDoc)
    return () => document.removeEventListener('mousedown', onDoc)
  }, [open])

  function openList() {
    setActive(value)
    setOpen(true)
  }
  function close(refocus = true) {
    setOpen(false)
    if (refocus) button.current?.focus()
  }
  function choose(i: number) {
    onChange(i)
    close()
  }
  function onKey(e: React.KeyboardEvent) {
    if (!open) {
      if (['ArrowDown', 'ArrowUp', 'Enter', ' '].includes(e.key)) {
        e.preventDefault()
        openList()
      }
      return
    }
    switch (e.key) {
      case 'ArrowDown':
        e.preventDefault()
        setActive((a) => Math.min(assets.length - 1, a + 1))
        break
      case 'ArrowUp':
        e.preventDefault()
        setActive((a) => Math.max(0, a - 1))
        break
      case 'Home':
        e.preventDefault()
        setActive(0)
        break
      case 'End':
        e.preventDefault()
        setActive(assets.length - 1)
        break
      case 'Enter':
      case ' ':
        e.preventDefault()
        choose(active)
        break
      case 'Escape':
        e.preventDefault()
        close()
        break
      case 'Tab':
        setOpen(false)
        break
      default:
        if (e.key.length === 1 && !e.ctrlKey && !e.metaKey) {
          const now = Date.now()
          typed.current = { text: (now - typed.current.at < 600 ? typed.current.text : '') + e.key.toLowerCase(), at: now }
          const i = assets.findIndex((a) => `${a.asset} ${a.display_name}`.toLowerCase().startsWith(typed.current.text))
          if (i >= 0) setActive(i)
        }
    }
  }

  if (!current) return null
  const listId = `${uid}-list`
  return (
    <div ref={root} className="relative shrink-0">
      <button
        ref={button}
        type="button"
        disabled={disabled}
        aria-haspopup="listbox"
        aria-expanded={open}
        aria-controls={open ? listId : undefined}
        aria-labelledby={labelledBy}
        aria-label={labelledBy ? undefined : 'Asset and network'}
        onClick={() => (open ? close(false) : openList())}
        onKeyDown={onKey}
        className="flex items-center gap-2 min-h-[44px] pl-1.5 pr-3 rounded-full bg-white/5 border border-white/10 hover:bg-white/10 focus-visible:ring-2 focus-visible:ring-gold"
      >
        <AssetIcon asset={current.asset} imageUrl={current.image_url} />
        <span className="text-left leading-tight">
          <span className="block font-body font-bold text-sm text-[#F3F6F4]">{current.asset}</span>
          <span className="block text-[10px] font-mono text-[#8FA3AD]">{networkLabel(current.network)}</span>
        </span>
        <span aria-hidden="true" className="text-[#8FA3AD] text-xs">▾</span>
      </button>
      {open && (
        <ul
          id={listId}
          role="listbox"
          aria-label="Asset and network"
          tabIndex={-1}
          aria-activedescendant={`${uid}-opt-${active}`}
          className="absolute right-0 z-20 mt-2 w-64 max-h-72 overflow-auto rounded-xl border border-gold/20 bg-[#0B1319] p-1 shadow-2xl"
        >
          {assets.map((a, i) => (
            <li
              key={`${a.asset}-${a.network}`}
              id={`${uid}-opt-${i}`}
              role="option"
              aria-selected={i === value}
              onMouseEnter={() => setActive(i)}
              onClick={() => choose(i)}
              className={`flex items-center gap-2 px-2 py-2 rounded-lg cursor-pointer ${i === active ? 'bg-white/10 ring-1 ring-gold/60' : ''}`}
            >
              <AssetIcon asset={a.asset} imageUrl={a.image_url} size={24} />
              <span className="flex-1 min-w-0">
                <span className="block text-sm text-[#F3F6F4] truncate">{a.display_name}</span>
                <span className="block text-[10px] font-mono text-[#8FA3AD]">{a.asset}</span>
              </span>
              <span className={NET_CHIP}>{networkLabel(a.network)}</span>
            </li>
          ))}
        </ul>
      )}
    </div>
  )
}
