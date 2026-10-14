'use client'

import Link from 'next/link'
import { usePathname } from 'next/navigation'

interface MarketTabsProps {
  activeTab?: 'coins' | 'pairs' | 'exchangers'
}

export default function MarketTabs({ activeTab }: MarketTabsProps) {
  const pathname = usePathname()

  const currentTab = activeTab || (
    pathname?.includes('/pairs')
      ? 'pairs'
      : pathname?.includes('/exchangers')
      ? 'exchangers'
      : 'coins'
  )

  const tabs = [
    { id: 'coins', label: 'Coins', href: '/market' },
    { id: 'pairs', label: 'Pairs', href: '/market/pairs' },
    { id: 'exchangers', label: 'Exchangers', href: '/market/exchangers' },
  ]

  return (
    <div className="flex items-center gap-6 sm:gap-8 border-b border-white/5 pb-1">
      {tabs.map(tab => {
        const isActive = currentTab === tab.id
        return (
          <Link
            key={tab.id}
            href={tab.href}
            className={`text-xl sm:text-2xl font-bold font-display tracking-tight transition-all relative pb-2.5 ${
              isActive
                ? 'text-[#F3F6F4] font-extrabold'
                : 'text-[#8FA3AD] hover:text-[#F3F6F4]'
            }`}
          >
            {tab.label}
            {isActive && (
              <span className="absolute bottom-0 left-0 right-0 h-[2.5px] bg-gradient-to-r from-gold via-gold/80 to-gold rounded-full shadow-[0_0_10px_rgba(201,162,39,0.5)]" />
            )}
          </Link>
        )
      })}
    </div>
  )
}
