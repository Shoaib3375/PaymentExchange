'use client'
import Link from 'next/link'

const SETTINGS_SECTIONS = [
  {
    href: '/settings/security',
    icon: (
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7">
        <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
        <path d="M9 12l2 2 4-4"/>
      </svg>
    ),
    title: 'Security',
    description: 'Two-factor authentication, login sessions, password management',
  },
  {
    href: '/profile',
    icon: (
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7">
        <circle cx="12" cy="8" r="4"/>
        <path d="M4 21c0-4 4-6 8-6s8 2 8 6"/>
      </svg>
    ),
    title: 'Profile',
    description: 'Name, email, country, avatar and account information',
  },
  {
    href: '/kyc',
    icon: (
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7">
        <rect x="3" y="4" width="18" height="16" rx="2"/>
        <circle cx="9" cy="10" r="2"/>
        <path d="M15 8h2M15 12h2M9 16h8"/>
      </svg>
    ),
    title: 'Identity Verification (KYC)',
    description: 'Upload identity documents to unlock higher limits',
  },
  {
    href: '/notifications',
    icon: (
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7">
        <path d="M6 8a6 6 0 0112 0c0 5 2 6 2 6H4s2-1 2-6z"/>
        <path d="M9.5 21a2.5 2.5 0 005 0"/>
      </svg>
    ),
    title: 'Notifications',
    description: 'Manage alerts for transactions, security events and updates',
  },
  {
    href: '/payment-methods',
    icon: (
      <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7">
        <rect x="2" y="5" width="20" height="14" rx="2"/>
        <path d="M2 10h20"/>
        <circle cx="16" cy="14" r="1.2" fill="currentColor" stroke="none"/>
      </svg>
    ),
    title: 'Payment Providers',
    description: 'Configure your preferred deposit and withdrawal methods',
  },
]

export default function SettingsPage() {
  return (
    <div className="max-w-2xl space-y-6">
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Settings</h1>
        <p className="text-sm text-muted mt-0.5">Manage your account preferences and security settings.</p>
      </div>

      <div className="space-y-3">
        {SETTINGS_SECTIONS.map((s) => (
          <Link
            key={s.href}
            href={s.href}
            className="flex items-center gap-4 bg-white border border-paper2 rounded-lg px-5 py-4 hover:border-gold/40 hover:shadow-sm transition-all group"
          >
            <div className="w-10 h-10 rounded-lg bg-paper2 flex items-center justify-center shrink-0 text-muted group-hover:bg-gold/10 group-hover:text-gold transition-colors">
              {s.icon}
            </div>
            <div className="flex-1 min-w-0">
              <p className="font-semibold text-sm text-ink">{s.title}</p>
              <p className="text-xs text-muted mt-0.5 truncate">{s.description}</p>
            </div>
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="shrink-0 text-muted group-hover:text-gold transition-colors">
              <path d="M9 18l6-6-6-6"/>
            </svg>
          </Link>
        ))}
      </div>
    </div>
  )
}
