'use client'
import { useEffect, useState, useRef } from 'react'
import { useRouter, usePathname } from 'next/navigation'
import Link from 'next/link'
import { useProfile, useLogout } from '@/lib/hooks'
import { useAuthStore } from '@/lib/stores/authStore'
import { AdminDashboardApi } from '@/lib/api/admin'
import { debounce } from '@/lib/utils'

const ADMIN_NAV = [
  { href: '/admin/dashboard', label: 'Dashboard', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg> },
  { href: '/admin/operations', label: 'Operations', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg> },
  { href: '/admin/users', label: 'Users', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c0-3.5 3-6 6.5-6s6.5 2.5 6.5 6"/><circle cx="18" cy="8" r="2.5"/><path d="M15.5 14.3c2.8.4 5 2.6 5 5.7"/></svg> },
  { href: '/admin/currencies', label: 'Currencies', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><circle cx="12" cy="12" r="9"/><path d="M9.5 9a2.5 2.5 0 015 0c0 2-2.5 2-2.5 4M12 16h.01"/></svg> },
  { href: '/admin/exchanges', label: 'Exchanges', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M7 8l-4 4 4 4M17 8l4 4-4 4M14 4l-4 16"/></svg> },
  { href: '/admin/transactions', label: 'Transactions', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M4 6h16M4 12h10M4 18h16"/></svg> },
  { href: '/admin/orders', label: 'Orders', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="M9 12h6M9 16h4"/></svg> },
  { href: '/admin/quotes', label: 'Quotes', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M13 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V9z"/><path d="M13 2v7h7"/><path d="M9 13h6M9 17h4"/></svg> },
  { href: '/admin/exchange-pairs', label: 'Exchange Pairs', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M7 16V4m0 0L3 8m4-4l4 4"/><path d="M17 8v12m0 0l4-4m-4 4l-4-4"/></svg> },
  { href: '/admin/providers', label: 'Providers / Partners', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M4.2 4.2l2.1 2.1M17.7 17.7l2.1 2.1M2 12h3M19 12h3M4.2 19.8l2.1-2.1M17.7 6.3l2.1-2.1"/></svg> },
  { href: '/admin/networks', label: 'Networks', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><circle cx="12" cy="5" r="2"/><circle cx="5" cy="19" r="2"/><circle cx="19" cy="19" r="2"/><path d="M12 7v4l-5 6M12 11l5 6"/></svg> },
  { href: '/admin/webhooks', label: 'Webhooks', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M18 8A6 6 0 006 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M10.3 21a1.94 1.94 0 003.4 0"/></svg> },
  { href: '/admin/reconciliation', label: 'Reconciliation', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11"/></svg> },
  { href: '/admin/reconciliation/cases', label: 'Recon Cases', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><circle cx="12" cy="12" r="9"/><path d="M12 8v4m0 4h.01"/></svg> },
  { href: '/admin/recovery-actions', label: 'Recovery Actions', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg> },
  { href: '/admin/blockchain-deposits', label: 'Deposits Monitor', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M12 2v14M8 12l4 4 4-4"/><rect x="3" y="19" width="18" height="2" rx="1"/></svg> },
  { href: '/admin/blockchain-payouts', label: 'Payouts Monitor', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M12 22V8M8 12l4-4 4 4"/><rect x="3" y="3" width="18" height="2" rx="1"/></svg> },
  { href: '/admin/reconciliation-ops', label: 'Recon Operations', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M3 6h18M9 6V4h6v2"/><path d="M5 6v14h14V6"/><path d="M9 10h6M9 14h4"/></svg> },
  { href: '/admin/compliance', label: 'Compliance', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M12 3l7 3v6c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6l7-3z"/></svg> },
  { href: '/admin/finance', label: 'Finance Dashboard', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/></svg> },
  { href: '/admin/ledger', label: 'Ledger Explorer', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M9 21V9"/></svg> },
  { href: '/admin/wallets', label: 'Wallets', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18"/><circle cx="16" cy="14" r="1.2" fill="currentColor" stroke="none"/></svg> },
  { href: '/admin/wallet-addresses', label: 'Wallet Addresses', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><rect x="2" y="5" width="20" height="14" rx="2"/><circle cx="12" cy="12" r="3"/><path d="M2 10h4M18 10h4"/></svg> },
  { href: '/admin/deposit-requests', label: 'Deposits', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M12 3v12M8 11l4 4 4-4"/><path d="M3 17v2a2 2 0 002 2h14a2 2 0 002-2v-2"/></svg> },
  { href: '/admin/withdraw-requests', label: 'Withdrawals', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M12 21V9M8 13l4-4 4 4"/><path d="M3 7V5a2 2 0 012-2h14a2 2 0 012 2v2"/></svg> },
  { href: '/admin/payments', label: 'Payment Methods', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20"/></svg> },
  { href: '/admin/subscriptions', label: 'Subscriptions', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M8 4v3"/><path d="M12 14.5l1.5 1.5 3-3"/></svg> },
  { href: '/admin/subscription-catalog', label: 'Sub. Catalog', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M4 6h16M4 10h16M4 14h8M4 18h8"/><circle cx="18" cy="16" r="3"/><path d="M18 14v2l1 1"/></svg> },
  { href: '/admin/subscription-management', label: 'Sub. Management', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M12 6v12M6 12h12"/><circle cx="12" cy="12" r="9"/></svg> },
  { href: '/admin/kyc', label: 'KYC', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M12 3l7 3v6c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6l7-3z"/><path d="M9 12l2 2 4-4"/></svg> },
  { href: '/admin/reports', label: 'Reports', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M4 19V9M10 19V5M16 19v-7M4 19h16"/></svg> },
  { href: '/admin/support', label: 'Support', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/></svg> },
  { href: '/admin/referrals', label: 'Referrals', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/><path d="M16 3.13a4 4 0 010 7.75"/></svg> },
  { href: '/admin/notifications', label: 'Broadcasts', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M6 8a6 6 0 0112 0c0 5 2 6 2 6H4s2-1 2-6z"/><path d="M9.5 21a2.5 2.5 0 005 0"/></svg> },
  { href: '/admin/settings', label: 'Settings', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 00.34 1.87l.06.06a2 2 0 11-2.83 2.83M4.6 15a1.7 1.7 0 01-.34 1.87M12 3v2M12 19v2M3 12h2M19 12h2"/></svg> },
  { href: '/admin/roles', label: 'Roles & Admins', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M12 3l7 3v6c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6l7-3z"/></svg> },
  { href: '/admin/governance', label: 'Governance', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><circle cx="12" cy="8" r="4"/><path d="M4 20c0-4 3.6-7 8-7s8 3 8 7"/><circle cx="12" cy="8" r="1.5" fill="currentColor" stroke="none"/></svg> },
  { href: '/admin/logs', label: 'Activity Logs', icon: <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 3"/></svg> },
]

interface SearchResult {
  type: 'user' | 'exchange' | 'wallet'
  id: string
  title: string
  subtitle: string
  badge: string
  url: string
}

export default function AdminLayout({ children }: { children: React.ReactNode }) {
  const [sidebarOpen, setSidebarOpen] = useState(false)
  const [searchQuery, setSearchQuery] = useState('')
  const [searchResults, setSearchResults] = useState<SearchResult[]>([])
  const [isSearching, setIsSearching] = useState(false)
  const [showResults, setShowResults] = useState(false)
  const searchRef = useRef<HTMLDivElement>(null)
  const router = useRouter()
  const pathname = usePathname()
  const { isError, isLoading } = useProfile()
  const { isAdmin, user } = useAuthStore()
  const logout = useLogout()

  // Debounced search function
  const performSearch = useRef(
    debounce(async (query: string) => {
      if (!query.trim()) {
        setSearchResults([])
        setShowResults(false)
        return
      }

      try {
        setIsSearching(true)
        const res = await AdminDashboardApi.search(query)
        setSearchResults(res.data.data || [])
        setShowResults(true)
      } catch (error) {
        console.error('Search error:', error)
        setSearchResults([])
      } finally {
        setIsSearching(false)
      }
    }, 300)
  ).current

  const handleSearchChange = (e: React.ChangeEvent<HTMLInputElement>) => {
    const value = e.currentTarget.value
    setSearchQuery(value)
    performSearch(value)
  }

  const handleSearchResultClick = (url: string) => {
    setSearchQuery('')
    setSearchResults([])
    setShowResults(false)
    router.push(url)
  }

  // Close search results when clicking outside
  useEffect(() => {
    const handleClickOutside = (e: MouseEvent) => {
      if (searchRef.current && !searchRef.current.contains(e.target as Node)) {
        setShowResults(false)
      }
    }

    document.addEventListener('mousedown', handleClickOutside)
    return () => document.removeEventListener('mousedown', handleClickOutside)
  }, [])

  useEffect(() => {
    if (isError) router.replace('/auth')
    if (!isLoading && !isError && !isAdmin) router.replace('/dashboard')
  }, [isError, isLoading, isAdmin, router])

  if (isLoading || (!isAdmin && !isError)) {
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
    <>
      <header className="sticky top-0 z-30 bg-white border-b border-paper2">
        <div className="flex items-center gap-4 px-4 lg:px-8 h-16">
          <button onClick={() => setSidebarOpen(true)} className="lg:hidden p-2 -ml-2" aria-label="Open menu">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round"><path d="M3 6h18M3 12h18M3 18h18"/></svg>
          </button>
          <Link href="/admin/dashboard" className="flex items-center gap-2 shrink-0">
            <span className="w-8 h-8 rounded-sm bg-ink flex items-center justify-center">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#C9A227" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M7 8l-4 4 4 4M17 8l4 4-4 4M14 4l-4 16"/></svg>
            </span>
            <span className="font-display font-bold text-lg tracking-tight hidden sm:block">AGIO <span className="text-muted font-normal text-sm">Admin</span></span>
          </Link>
          <div ref={searchRef} className="flex-1 max-w-md hidden md:flex flex-col items-start">
            <div className="w-full flex items-center gap-2 bg-paper rounded-md px-3 h-10 border border-paper2 focus-within:border-gold">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="1.8"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
              <input
                type="text"
                placeholder="Search users, transactions, references…"
                value={searchQuery}
                onChange={handleSearchChange}
                onFocus={() => searchQuery && setShowResults(true)}
                className="bg-transparent outline-none text-sm w-full placeholder:text-muted"
              />
              {isSearching && (
                <div className="w-4 h-4 rounded-full border-2 border-paper2 border-t-gold animate-spin" />
              )}
            </div>
            {showResults && searchResults.length > 0 && (
              <div className="w-full mt-2 bg-white border border-paper2 rounded-md shadow-lg overflow-hidden z-50">
                {searchResults.map((result) => (
                  <button
                    key={`${result.type}-${result.id}`}
                    onClick={() => handleSearchResultClick(result.url)}
                    className="w-full px-3 py-2.5 flex items-center justify-between text-left hover:bg-paper transition-colors border-b border-paper2 last:border-0"
                  >
                    <div className="flex-1 min-w-0">
                      <div className="text-sm font-medium text-ink truncate">{result.title}</div>
                      <div className="text-xs text-muted truncate">{result.subtitle}</div>
                    </div>
                    <div className="ml-2 text-xs font-mono text-muted shrink-0">{result.badge}</div>
                  </button>
                ))}
              </div>
            )}
            {showResults && searchQuery && searchResults.length === 0 && !isSearching && (
              <div className="w-full mt-2 bg-white border border-paper2 rounded-md shadow-lg p-3 text-center">
                <p className="text-sm text-muted">No results found</p>
              </div>
            )}
          </div>
          <div className="ml-auto flex items-center gap-1 sm:gap-3">
            <Link href="/admin/notifications" className="p-2 rounded-md hover:bg-paper relative block" aria-label="Notifications">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#12212B" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round"><path d="M6 8a6 6 0 0112 0c0 5 2 6 2 6H4s2-1 2-6z"/><path d="M9.5 21a2.5 2.5 0 005 0"/></svg>
              <span className="absolute top-1 right-1 w-3.5 h-3.5 rounded-full bg-brick text-white text-[9px] font-mono flex items-center justify-center">0</span>
            </Link>
            <div className="w-px h-6 bg-paper2 hidden sm:block"></div>
            <div className="flex items-center gap-2 pl-1 pr-2 py-1 rounded-md hover:bg-paper cursor-pointer">
              <div className="w-8 h-8 rounded-full bg-gold text-ink flex items-center justify-center font-display text-sm font-semibold">{user?.name?.[0]?.toUpperCase() || 'A'}</div>
              <div className="hidden sm:block leading-tight"><p className="text-sm font-medium">{user?.name || 'Admin'}</p><p className="text-[11px] text-muted">Super Admin</p></div>
            </div>
          </div>
        </div>
      </header>

      <div className="flex">
        <aside className={`fixed lg:sticky top-16 left-0 z-20 w-64 h-[calc(100vh-4rem)] bg-ink flex flex-col overflow-y-auto transition-transform ${sidebarOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0'}`}>
          <nav className="flex-1 py-4 px-3 space-y-0.5 text-sm">
            <p className="px-3 text-[10px] tracking-[0.15em] text-paper/40 uppercase mb-1.5 mt-4">Overview</p>
            {ADMIN_NAV.slice(0, 1).map((n) => {
              const active = pathname === n.href || pathname.startsWith(n.href + '/')
              return (
                <Link key={n.href} href={n.href} onClick={() => setSidebarOpen(false)}
                  className={`flex items-center gap-3 px-3 py-2.5 rounded-md border-l-2 ${active ? 'bg-ink2 text-white border-gold' : 'border-transparent text-paper/80 hover:bg-ink2 hover:text-white transition-colors'}`}>
                  {n.icon}{n.label}
                </Link>
              )
            })}
            <p className="px-3 text-[10px] tracking-[0.15em] text-paper/40 uppercase mb-1.5 mt-4">Operations</p>
            {ADMIN_NAV.slice(1, 6).map((n) => {
              const active = pathname === n.href || pathname.startsWith(n.href + '/')
              return (
                <Link key={n.href} href={n.href} onClick={() => setSidebarOpen(false)}
                  className={`flex items-center gap-3 px-3 py-2.5 rounded-md border-l-2 ${active ? 'bg-ink2 text-white border-gold' : 'border-transparent text-paper/80 hover:bg-ink2 hover:text-white transition-colors'}`}>
                  {n.icon}{n.label}
                </Link>
              )
            })}
            <p className="px-3 text-[10px] tracking-[0.15em] text-paper/40 uppercase mb-1.5 mt-4">Exchange Platform</p>
            {ADMIN_NAV.slice(6, 19).map((n) => {
              const active = pathname === n.href || pathname.startsWith(n.href + '/')
              return (
                <Link key={n.href} href={n.href} onClick={() => setSidebarOpen(false)}
                  className={`flex items-center gap-3 px-3 py-2.5 rounded-md border-l-2 ${active ? 'bg-ink2 text-white border-gold' : 'border-transparent text-paper/80 hover:bg-ink2 hover:text-white transition-colors'}`}>
                  {n.icon}{n.label}
                </Link>
              )
            })}
            <p className="px-3 text-[10px] tracking-[0.15em] text-paper/40 uppercase mb-1.5 mt-4">Accounts &amp; Finance</p>
            {ADMIN_NAV.slice(19, 30).map((n) => {
              const active = pathname === n.href || pathname.startsWith(n.href + '/')
              return (
                <Link key={n.href} href={n.href} onClick={() => setSidebarOpen(false)}
                  className={`flex items-center gap-3 px-3 py-2.5 rounded-md border-l-2 ${active ? 'bg-ink2 text-white border-gold' : 'border-transparent text-paper/80 hover:bg-ink2 hover:text-white transition-colors'}`}>
                  {n.icon}{n.label}
                </Link>
              )
            })}
            <p className="px-3 text-[10px] tracking-[0.15em] text-paper/40 uppercase mb-1.5 mt-4">Insights</p>
            {ADMIN_NAV.slice(30, 33).map((n) => {
              const active = pathname === n.href || pathname.startsWith(n.href + '/')
              return (
                <Link key={n.href} href={n.href} onClick={() => setSidebarOpen(false)}
                  className={`flex items-center gap-3 px-3 py-2.5 rounded-md border-l-2 ${active ? 'bg-ink2 text-white border-gold' : 'border-transparent text-paper/80 hover:bg-ink2 hover:text-white transition-colors'}`}>
                  {n.icon}{n.label}
                </Link>
              )
            })}
            <p className="px-3 text-[10px] tracking-[0.15em] text-paper/40 uppercase mb-1.5 mt-4">System</p>
            {ADMIN_NAV.slice(33).map((n) => {
              const active = pathname === n.href || pathname.startsWith(n.href + '/')
              return (
                <Link key={n.href} href={n.href} onClick={() => setSidebarOpen(false)}
                  className={`flex items-center gap-3 px-3 py-2.5 rounded-md border-l-2 ${active ? 'bg-ink2 text-white border-gold' : 'border-transparent text-paper/80 hover:bg-ink2 hover:text-white transition-colors'}`}>
                  {n.icon}{n.label}
                </Link>
              )
            })}
          </nav>
          <div className="p-3 border-t border-ink2">
            <button onClick={() => logout.mutate()}
              className="w-full flex items-center gap-3 px-3 py-2.5 rounded-md text-paper/70 hover:bg-ink2 hover:text-white transition-colors">
              <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4"/><path d="M16 17l5-5-5-5"/><path d="M21 12H9"/></svg>
              Log out
            </button>
          </div>
        </aside>

        {sidebarOpen && (
          <div className="fixed inset-0 bg-black/40 z-10 lg:hidden" onClick={() => setSidebarOpen(false)} />
        )}

        <main className="flex-1 min-w-0 px-4 sm:px-6 lg:px-8 py-6 pb-14">
          {children}
        </main>
      </div>
    </>
  )
}
