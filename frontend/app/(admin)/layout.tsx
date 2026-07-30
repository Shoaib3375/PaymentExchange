'use client'
import { useEffect, useState } from 'react'
import { useRouter, usePathname } from 'next/navigation'
import Link from 'next/link'
import { useProfile, useLogout } from '@/lib/hooks'

const ADMIN_NAV = [
  { href: '/admin/dashboard', label: 'Dashboard' },
  { href: '/admin/users', label: 'Users' },
  { href: '/admin/currencies', label: 'Currencies' },
  { href: '/admin/exchanges', label: 'Exchanges' },
  { href: '/admin/transactions', label: 'Transactions' },
  { href: '/admin/wallets', label: 'Wallets' },
  { href: '/admin/payments', label: 'Payment Methods' },
  { href: '/admin/kyc', label: 'KYC' },
  { href: '/admin/reports', label: 'Reports' },
  { href: '/admin/support', label: 'Support' },
  { href: '/admin/notifications', label: 'Broadcasts' },
  { href: '/admin/settings', label: 'Settings' },
  { href: '/admin/roles', label: 'Roles & Admins' },
  { href: '/admin/logs', label: 'Activity Logs' },
]

export default function AdminLayout({ children }: { children: React.ReactNode }) {
  const [sidebarOpen, setSidebarOpen] = useState(false)
  const router = useRouter()
  const pathname = usePathname()
  const { isError, isLoading } = useProfile()
  const logout = useLogout()

  useEffect(() => {
    if (isError) router.replace('/auth')
  }, [isError, router])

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
        <nav className="flex-1 py-4 px-2 space-y-0.5 text-sm overflow-y-auto">
          {ADMIN_NAV.map((n) => {
            const active = pathname === n.href || pathname.startsWith(n.href + '/')
            return (
              <Link key={n.href} href={n.href}
                className={`flex items-center px-3 py-2 rounded-md transition-colors ${active ? 'bg-ink2 text-white border-l-2 border-gold' : 'hover:bg-ink2 hover:text-white'}`}>
                {n.label}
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
