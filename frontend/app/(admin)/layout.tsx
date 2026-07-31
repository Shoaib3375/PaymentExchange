'use client'
import { useEffect, useState } from 'react'
import { useRouter, usePathname } from 'next/navigation'
import Link from 'next/link'
import { useProfile, useLogout } from '@/lib/hooks'
import { useAuthStore } from '@/lib/stores/authStore'

const ADMIN_NAV = [
  { href: '/admin/dashboard', label: 'Dashboard', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg> },
  { href: '/admin/users', label: 'Users', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c0-3.5 3-6 6.5-6s6.5 2.5 6.5 6"/><circle cx="18" cy="8" r="2.5"/><path d="M15.5 14.3c2.8.4 5 2.6 5 5.7"/></svg> },
  { href: '/admin/currencies', label: 'Currencies', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.5 2.5 0 015 0c0 2-2.5 2-2.5 4M12 16h.01"/></svg> },
  { href: '/admin/exchanges', label: 'Exchanges', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M7 8l-4 4 4 4M17 8l4 4-4 4M14 4l-4 16"/></svg> },
  { href: '/admin/transactions', label: 'Transactions', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M4 6h16M4 12h10M4 18h16"/></svg> },
  { href: '/admin/wallets', label: 'Wallets', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18"/><circle cx="16" cy="14" r="1.2" fill="currentColor" stroke="none"/></svg> },
  { href: '/admin/payments', label: 'Payment Methods', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/></svg> },
  { href: '/admin/kyc', label: 'KYC', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M12 3l7 3v6c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6l7-3z"/><path d="M9 12l2 2 4-4"/></svg> },
  { href: '/admin/reports', label: 'Reports', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M4 19V9M10 19V5M16 19v-7M4 19h16"/></svg> },
  { href: '/admin/support', label: 'Support', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg> },
  { href: '/admin/notifications', label: 'Broadcasts', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M6 8a6 6 0 0112 0c0 5 2 6 2 6H4s2-1 2-6z"/><path d="M9.5 21a2.5 2.5 0 005 0"/></svg> },
  { href: '/admin/settings', label: 'Settings', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 00.34 1.87l.06.06a2 2 0 11-2.83 2.83M4.6 15a1.7 1.7 0 01-.34 1.87M12 3v2M12 19v2M3 12h2M19 12h2"/></svg> },
  { href: '/admin/roles', label: 'Roles & Admins', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M12 3l7 3v6c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6l7-3z"/></svg> },
  { href: '/admin/logs', label: 'Activity Logs', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 3"/></svg> },
]

export default function AdminLayout({ children }: { children: React.ReactNode }) {
  const [sidebarOpen, setSidebarOpen] = useState(false)
  const router = useRouter()
  const pathname = usePathname()
  const { isError, isLoading } = useProfile()
  const { isAdmin } = useAuthStore()
  const logout = useLogout()

  useEffect(() => {
    if (isError) router.replace('/auth')
    if (!isLoading && !isError && !isAdmin) router.replace('/dashboard')
  }, [isError, isLoading, isAdmin, router])

  if (isLoading) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-ink">
        <div className="w-8 h-8 rounded-sm bg-ink2 flex items-center justify-center animate-pulse">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#C9A227" strokeWidth="2">
            <path d="M7 8l-4 4 4 4M17 8l4 4-4 4M14 4l-4 16"/>
          </svg>
        </div>
      </div>
    )
  }

  return (
    <div className="min-h-screen bg-paper flex">
      {/* Sidebar */}
      <aside className={`fixed lg:sticky top-0 left-0 z-20 w-60 h-screen bg-ink text-paper/80 flex flex-col overflow-y-auto transition-transform duration-200 ${sidebarOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'}`}>
        <div className="p-4 border-b border-ink2 flex items-center gap-2 shrink-0">
          <span className="w-7 h-7 rounded-sm bg-ink2 flex items-center justify-center">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#C9A227" strokeWidth="2">
              <path d="M7 8l-4 4 4 4M17 8l4 4-4 4M14 4l-4 16"/>
            </svg>
          </span>
          <span className="font-display font-bold text-sm">AGIO Admin</span>
        </div>
        <nav className="flex-1 py-4 px-2 text-sm overflow-y-auto">
          <p className="px-3 text-[10px] tracking-[0.15em] text-paper/40 uppercase mb-1.5 mt-2">Overview</p>
          {ADMIN_NAV.slice(0, 1).map((n) => {
            const active = pathname === n.href || pathname.startsWith(n.href + '/')
            return (
              <Link key={n.href} href={n.href}
                className={`flex items-center gap-3 px-3 py-2.5 rounded-md border-l-2 transition-colors ${active ? 'bg-ink2 text-white border-gold' : 'border-transparent hover:bg-ink2 hover:text-white'}`}>
                {n.icon}{n.label}
              </Link>
            )
          })}
          <p className="px-3 text-[10px] tracking-[0.15em] text-paper/40 uppercase mb-1.5 mt-4">Operations</p>
          {ADMIN_NAV.slice(1, 8).map((n) => {
            const active = pathname === n.href || pathname.startsWith(n.href + '/')
            return (
              <Link key={n.href} href={n.href}
                className={`flex items-center gap-3 px-3 py-2.5 rounded-md border-l-2 transition-colors ${active ? 'bg-ink2 text-white border-gold' : 'border-transparent hover:bg-ink2 hover:text-white'}`}>
                {n.icon}{n.label}
              </Link>
            )
          })}
          <p className="px-3 text-[10px] tracking-[0.15em] text-paper/40 uppercase mb-1.5 mt-4">Insights</p>
          {ADMIN_NAV.slice(8, 11).map((n) => {
            const active = pathname === n.href || pathname.startsWith(n.href + '/')
            return (
              <Link key={n.href} href={n.href}
                className={`flex items-center gap-3 px-3 py-2.5 rounded-md border-l-2 transition-colors ${active ? 'bg-ink2 text-white border-gold' : 'border-transparent hover:bg-ink2 hover:text-white'}`}>
                {n.icon}{n.label}
              </Link>
            )
          })}
          <p className="px-3 text-[10px] tracking-[0.15em] text-paper/40 uppercase mb-1.5 mt-4">System</p>
          {ADMIN_NAV.slice(11).map((n) => {
            const active = pathname === n.href || pathname.startsWith(n.href + '/')
            return (
              <Link key={n.href} href={n.href}
                className={`flex items-center gap-3 px-3 py-2.5 rounded-md border-l-2 transition-colors ${active ? 'bg-ink2 text-white border-gold' : 'border-transparent hover:bg-ink2 hover:text-white'}`}>
                {n.icon}{n.label}
              </Link>
            )
          })}
        </nav>
        <div className="p-3 border-t border-ink2 shrink-0">
          <button onClick={() => logout.mutate()}
            className="w-full flex items-center gap-2 px-3 py-2 rounded-md text-paper/70 hover:bg-ink2 hover:text-white transition-colors text-sm">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7">
              <path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/>
              <path d="M16 17l5-5-5-5"/><path d="M21 12H9"/>
            </svg>
            Log out
          </button>
        </div>
      </aside>

      {sidebarOpen && (
        <div className="fixed inset-0 bg-black/40 z-10 lg:hidden" onClick={() => setSidebarOpen(false)} />
      )}

      <div className="flex-1 min-w-0 flex flex-col">
        <header className="sticky top-0 z-10 bg-white border-b border-paper2 h-14 flex items-center px-4 lg:px-6 gap-4 shrink-0">
          <button onClick={() => setSidebarOpen((o) => !o)} className="lg:hidden p-1.5 text-ink">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8">
              <path d="M3 6h18M3 12h18M3 18h18"/>
            </svg>
          </button>
          <span className="font-display font-semibold text-sm hidden lg:block">Admin Panel</span>
          <div className="ml-auto flex items-center gap-3">
            <Link href="/dashboard" className="text-xs text-muted hover:text-ink">← User view</Link>
          </div>
        </header>
        <main className="flex-1 px-4 sm:px-6 lg:px-8 py-6 space-y-6">
          {children}
        </main>
      </div>
    </div>
  )
}
