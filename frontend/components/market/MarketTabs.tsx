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
    <div className="flex items-center gap-6">
      {tabs.map(tab => {
        const isActive = currentTab === tab.id
        return (
          <Link
            key={tab.id}
            href={tab.href}
            className={`text-xl sm:text-2xl font-bold font-display tracking-tight transition-colors ${
              isActive
                ? 'text-ink dark:text-paper font-extrabold'
                : 'text-muted/60 dark:text-muted hover:text-ink dark:hover:text-paper'
            }`}
          >
            {tab.label}
          </Link>
        )
      })}
    </div>
  )
}
