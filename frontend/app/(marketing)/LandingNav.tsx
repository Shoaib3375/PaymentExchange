'use client'
import { useState } from 'react'
import Link from 'next/link'
import { useAuthStore } from '@/lib/stores/authStore'
import { useLogout } from '@/lib/hooks'

export default function LandingNav() {
  const [open, setOpen] = useState(false)
  const { user } = useAuthStore()
  const logout = useLogout()

  return (
    <header className="sticky top-0 z-30 bg-paper/95 backdrop-blur border-b border-paper2">
      <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center gap-6">
        <Link href="/" className="flex items-center gap-2 shrink-0">
          <span className="w-8 h-8 rounded-sm bg-ink flex items-center justify-center">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#C9A227" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M7 8l-4 4 4 4M17 8l4 4-4 4M14 4l-4 16"/></svg>
          </span>
          <span className="font-display font-bold text-lg tracking-tight">AGIO</span>
        </Link>
        <nav className="hidden lg:flex items-center gap-7 text-sm font-medium text-ink/80 mx-auto">
          {[['#features','Product'],['#currencies','Currencies'],['#subscriptions','Subscriptions'],['#security','Security'],['#pricing','Pricing']].map(([href,label]) => (
            <a key={href} href={href} className="hover:text-ink">{label}</a>
          ))}
        </nav>
        <div className="ml-auto hidden lg:flex items-center gap-3">
          {user ? (
            <>
              <Link href="/dashboard" className="text-sm font-medium px-4 py-2 hover:text-gold">Dashboard</Link>
              <div className="flex items-center gap-2 pl-3 pr-2 py-1 rounded hover:bg-paper">
                <div className="w-6 h-6 rounded-full bg-gold text-ink flex items-center justify-center font-display text-xs font-semibold">{user?.name?.[0]?.toUpperCase() || 'U'}</div>
                <button onClick={() => logout.mutate()} className="text-sm font-medium hover:text-brick">Log out</button>
              </div>
            </>
          ) : (
            <>
              <Link href="/auth" className="text-sm font-medium px-4 py-2 hover:text-gold">Log in</Link>
              <Link href="/auth" className="text-sm font-medium bg-ink text-white px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors">Open free account</Link>
            </>
          )}
        </div>
        <button onClick={() => setOpen((o) => !o)} className="lg:hidden ml-auto p-2" aria-label="Open menu">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round"><path d="M3 6h18M3 12h18M3 18h18"/></svg>
        </button>
      </div>
      {open && (
        <div className="lg:hidden border-t border-paper2 bg-paper px-4 py-4 flex flex-col gap-3 text-sm font-medium">
          {[['#features','Product'],['#currencies','Currencies'],['#subscriptions','Subscriptions'],['#security','Security'],['#pricing','Pricing']].map(([href,label]) => (
            <a key={href} href={href} onClick={() => setOpen(false)}>{label}</a>
          ))}
          <div className="h-px bg-paper2 my-1" />
          {user ? (
            <>
              <Link href="/dashboard" onClick={() => setOpen(false)}>Dashboard</Link>
              <button onClick={() => { logout.mutate(); setOpen(false) }} className="text-brick text-left">Log out</button>
            </>
          ) : (
            <>
              <Link href="/auth" className="text-gold">Log in</Link>
              <Link href="/auth" className="bg-ink text-white text-center px-4 py-2.5 rounded-md">Open free account</Link>
            </>
          )}
        </div>
      )}
    </header>
  )
}

