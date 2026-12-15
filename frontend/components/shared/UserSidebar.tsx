'use client'
import Link from 'next/link'
import { usePathname } from 'next/navigation'
import { useNotifications, useLogout } from '@/lib/hooks'

const NAV = [
  { href: '/dashboard', label: 'Dashboard', icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg> },
  { href: '/wallets', label: 'Wallets', icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18"/><circle cx="16" cy="14" r="1.2" fill="currentColor" stroke="none"/></svg> },
  { href: '/funding', label: 'Fund Wallet', icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/></svg> },
  { href: '/withdrawal', label: 'Withdraw', icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/><path d="M5 12h14M15 8l4 4-4 4" /></svg> },
  { href: '/exchange', label: 'Exchange', icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M7 8l-4 4 4 4M17 8l4 4-4 4M14 4l-4 16"/></svg> },
  { href: '/orders', label: 'My Orders', icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="M9 12h6M9 16h4"/></svg> },
  { href: '/transactions', label: 'Transactions', icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M4 6h16M4 12h10M4 18h16"/></svg> },
  { href: '/payment-methods', label: 'Payment Providers', icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/></svg> },
  { href: '/subscription-payments', label: 'Subscriptions', icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M8 4v3"/><path d="M12 14.5l1.5 1.5 3-3"/></svg>, badge: false, isNew: true },
  { href: '/kyc', label: 'KYC', icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M12 3l7 3v6c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6l7-3z"/><path d="M9 12l2 2 4-4"/></svg> },
]

const ACCOUNT_NAV = [
  { href: '/referrals', label: 'Referrals', icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/></svg> },
  { href: '/support', label: 'Support Tickets', icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg> },
  { href: '/notifications', label: 'Notifications', icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M6 8a6 6 0 0112 0c0 5 2 6 2 6H4s2-1 2-6z"/><path d="M9.5 21a2.5 2.5 0 005 0"/></svg>, badge: true },
  { href: '/profile', label: 'Profile', icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 4-6 8-6s8 2 8 6"/></svg> },
  { href: '/settings', label: 'Settings', icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 00.34 1.87l.06.06a2 2 0 11-2.83 2.83l-.06-.06a1.7 1.7 0 00-1.87-.34 1.7 1.7 0 00-1 1.55V21a2 2 0 11-4 0v-.09A1.7 1.7 0 008.5 19.6a1.7 1.7 0 00-1.87.34l-.06.06a2 2 0 11-2.83-2.83l.06-.06A1.7 1.7 0 004.6 15a1.7 1.7 0 00-1.55-1H3a2 2 0 110-4h.09A1.7 1.7 0 004.6 9a1.7 1.7 0 00-.34-1.87l-.06-.06a2 2 0 112.83-2.83l.06.06A1.7 1.7 0 008.5 4.4a1.7 1.7 0 001-1.55V3a2 2 0 114 0v.09a1.7 1.7 0 001 1.55 1.7 1.7 0 001.87-.34l.06-.06a2 2 0 112.83 2.83l-.06.06A1.7 1.7 0 0019.4 9a1.7 1.7 0 001.55 1H21a2 2 0 110 4h-.09a1.7 1.7 0 00-1.55 1z"/></svg> },
]

export default function UserSidebar({ open, onClose }: { open: boolean; onClose: () => void }) {
  const pathname = usePathname()
  const { data: notifications } = useNotifications()
  const logout = useLogout()
  const unread = notifications?.filter((n: { read_at: string | null }) => !n.read_at).length ?? 0

  const NavLink = ({ href, label, icon, badge, isNew }: { href: string; label: string; icon: React.ReactNode; badge?: boolean; isNew?: boolean }) => {
    const active = pathname === href || pathname.startsWith(href + '/')
    return (
      <Link
        href={href}
        onClick={onClose}
        className={`flex items-center gap-3 px-3 py-2.5 rounded-md transition-colors ${active ? 'bg-ink2 text-white border-l-2 border-gold' : 'hover:bg-ink2 hover:text-white'}`}
      >
        {icon}
        {label}
        {badge && unread > 0 && (
          <span className="ml-auto text-[10px] bg-gold text-ink font-mono font-semibold px-1.5 py-0.5 rounded">{unread}</span>
        )}
        {isNew && !badge && (
          <span className="ml-auto text-[10px] bg-gold text-ink font-mono font-semibold px-1.5 py-0.5 rounded">New</span>
        )}
      </Link>
    )
  }

  return (
    <aside id="sidebar" className={`fixed lg:sticky top-16 lg:top-16 left-0 z-20 w-64 h-[calc(100vh-4rem)] bg-ink text-paper/80 flex flex-col overflow-y-auto${open ? ' open' : ''}`}>
      <nav className="flex-1 py-5 px-3 space-y-0.5 font-body text-sm">
        <p className="px-3 text-[10px] tracking-[0.15em] text-paper/40 uppercase mb-2">Main</p>
        {NAV.map((n) => <NavLink key={n.href} {...n} />)}
        <p className="px-3 text-[10px] tracking-[0.15em] text-paper/40 uppercase mt-5 mb-2">Account</p>
        {ACCOUNT_NAV.map((n) => <NavLink key={n.href} {...n} />)}
      </nav>
      <div className="p-3 border-t border-ink2">
        <button
          onClick={() => { onClose(); logout.mutate() }}
          className="w-full flex items-center gap-3 px-3 py-2.5 rounded-md text-paper/70 hover:bg-ink2 hover:text-white transition-colors"
        >
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/></svg>
          Log out
        </button>
      </div>
    </aside>
  )
}
