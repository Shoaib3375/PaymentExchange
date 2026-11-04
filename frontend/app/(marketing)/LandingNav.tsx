'use client'
import { useState } from 'react'
import Link from 'next/link'
import { useAuthStore } from '@/lib/stores/authStore'
import { useLogout, useProfile } from '@/lib/hooks'

const NAV_LINKS = [
  { href: '/#how-it-works',  label: 'How it works'   },
  { href: '/market',         label: 'Market'         },
  { href: '/currencies',     label: 'Currencies'     },
  { href: '/pairs',          label: 'Pairs'          },
  { href: '/#subscriptions', label: 'Subscriptions'  },
  { href: '/#features',      label: 'Features'       },
  { href: '/#pricing',       label: 'Pricing'        },
]

export default function LandingNav() {
  const [open, setOpen] = useState(false)
  const { user } = useAuthStore()
  useProfile() // Keeps auth store synced when token is present
  const logout = useLogout()

  return (
    <header className="sticky top-0 z-30 bg-ink/95 backdrop-blur border-b border-ink2">
      <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center gap-6">
        {/* Logo */}
        <Link href="/" className="flex items-center gap-2.5 shrink-0">
          <span className="w-8 h-8 rounded-lg bg-gold/10 border border-gold/30 flex items-center justify-center">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#C9A227" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round">
              <path d="M7 8l-4 4 4 4M17 8l4 4-4 4M14 4l-4 16"/>
            </svg>
          </span>
          <span className="font-display font-bold text-base tracking-tight text-paper">
            Payment<span className="text-gold">Exchange</span>
          </span>
        </Link>

        {/* Desktop nav */}
        <nav className="hidden lg:flex items-center gap-6 text-sm font-medium text-paper/60 mx-auto">
          {NAV_LINKS.map(({ href, label }) => (
            <a key={href} href={href} className="hover:text-paper transition-colors">{label}</a>
          ))}
        </nav>

        {/* Desktop actions */}
        <div className="ml-auto hidden lg:flex items-center gap-2">
          {/* Network badges */}
          <div className="flex gap-1 mr-2">
            {['TRC20', 'ERC20'].map(n => (
              <span key={n} className="text-[10px] font-mono text-gold/70 bg-gold/10 border border-gold/20 px-2 py-0.5 rounded">{n}</span>
            ))}
          </div>

          {user ? (
            <>
              <Link href="/exchange" className="text-sm font-medium text-paper/70 px-3 py-2 hover:text-paper transition-colors">Exchange</Link>
              <Link href="/dashboard" className="text-sm font-medium bg-gold text-ink px-4 py-2 rounded-lg hover:opacity-90 transition-opacity">Dashboard</Link>
              <button onClick={() => logout.mutate()} className="text-sm font-medium text-paper/50 px-3 py-2 hover:text-brick transition-colors">Log out</button>
            </>
          ) : (
            <>
              <Link href="/auth" className="text-sm font-medium text-paper/70 px-4 py-2 hover:text-paper transition-colors">Log in</Link>
              <Link href="/auth" className="text-sm font-semibold bg-gold text-ink px-4 py-2.5 rounded-lg hover:opacity-90 transition-opacity">
                Get started free
              </Link>
            </>
          )}
        </div>

        {/* Mobile menu button */}
        <button onClick={() => setOpen(o => !o)} className="lg:hidden ml-auto p-2 text-paper/70" aria-label="Menu">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round">
            {open
              ? <><path d="M18 6L6 18M6 6l12 12"/></>
              : <><path d="M3 6h18M3 12h18M3 18h18"/></>
            }
          </svg>
        </button>
      </div>

      {/* Mobile menu */}
      {open && (
        <div className="lg:hidden border-t border-ink2 bg-ink px-4 py-5 flex flex-col gap-2 text-sm font-medium">
          {NAV_LINKS.map(({ href, label }) => (
            <a key={href} href={href} onClick={() => setOpen(false)} className="py-2 text-paper/70 hover:text-paper">{label}</a>
          ))}
          <div className="h-px bg-ink2 my-2" />
          {user ? (
            <>
              <Link href="/exchange" onClick={() => setOpen(false)} className="py-2 text-paper">Exchange</Link>
              <Link href="/dashboard" onClick={() => setOpen(false)} className="py-2 text-gold">Dashboard</Link>
              <button onClick={() => { logout.mutate(); setOpen(false) }} className="py-2 text-brick text-left">Log out</button>
            </>
          ) : (
            <>
              <Link href="/auth" onClick={() => setOpen(false)} className="py-2 text-paper/70">Log in</Link>
              <Link href="/auth" onClick={() => setOpen(false)} className="mt-1 bg-gold text-ink text-center px-4 py-3 rounded-lg font-semibold">Get started free</Link>
            </>
          )}
        </div>
      )}
    </header>
  )
}
