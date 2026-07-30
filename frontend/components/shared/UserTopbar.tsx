'use client'
import Link from 'next/link'
import { useAuthStore } from '@/lib/stores/authStore'
import { useNotifications } from '@/lib/hooks'
import TickerStrip from './TickerStrip'

export default function UserTopbar({ onMenuClick }: { onMenuClick: () => void }) {
  const user = useAuthStore((s) => s.user)
  const { data: notifications } = useNotifications()
  const unread = notifications?.filter((n: { read_at: string | null }) => !n.read_at).length ?? 0
  const initials = user?.name?.charAt(0).toUpperCase() ?? 'U'

  return (
    <header className="sticky top-0 z-30 bg-white border-b border-paper2">
      <div className="flex items-center gap-4 px-4 lg:px-8 h-16">
        <button onClick={onMenuClick} className="lg:hidden p-2 -ml-2 text-ink" aria-label="Open menu">
          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round"><path d="M3 6h18M3 12h18M3 18h18"/></svg>
        </button>

        <Link href="/dashboard" className="flex items-center gap-2 shrink-0">
          <span className="w-8 h-8 rounded-sm bg-ink flex items-center justify-center">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#C9A227" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M7 8l-4 4 4 4M17 8l4 4-4 4M14 4l-4 16"/></svg>
          </span>
          <span className="font-display font-bold text-lg tracking-tight hidden sm:block">AGIO</span>
        </Link>

        <div className="flex-1 max-w-md hidden md:flex items-center gap-2 bg-paper rounded-md px-3 h-10 border border-paper2 focus-within:border-gold">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="1.8"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
          <input type="text" placeholder="Search transactions, wallets, references…" className="bg-transparent outline-none text-sm w-full placeholder:text-muted" />
        </div>

        <div className="ml-auto flex items-center gap-1 sm:gap-3">
          <Link href="/notifications" className="p-2 rounded-md hover:bg-paper relative" aria-label="Notifications">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#12212B" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round"><path d="M6 8a6 6 0 0112 0c0 5 2 6 2 6H4s2-1 2-6z"/><path d="M9.5 21a2.5 2.5 0 005 0"/></svg>
            {unread > 0 && <span className="absolute top-1.5 right-1.5 w-2 h-2 bg-brick rounded-full" />}
          </Link>
          <div className="w-px h-6 bg-paper2 hidden sm:block" />
          <Link href="/profile" className="flex items-center gap-2 pl-1 pr-2 py-1 rounded-md hover:bg-paper cursor-pointer">
            <div className="w-8 h-8 rounded-full bg-emerald text-white flex items-center justify-center font-display text-sm font-semibold">{initials}</div>
            <div className="hidden sm:block leading-tight">
              <p className="text-sm font-medium">{user?.name?.split(' ')[0] ?? 'Account'}</p>
              <p className="text-[11px] text-muted">Verified · Tier {user?.tier ?? 1}</p>
            </div>
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="2" className="hidden sm:block"><path d="M6 9l6 6 6-6"/></svg>
          </Link>
        </div>
      </div>
      <TickerStrip />
    </header>
  )
}
