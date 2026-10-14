import Link from 'next/link'

interface LandingFooterProps {
  className?: string
}

export default function LandingFooter({ className = '' }: LandingFooterProps) {
  const footerSections = [
    {
      title: 'Platform',
      links: [
        { label: 'Instant Exchange', href: '/exchange' },
        { label: 'My Orders', href: '/orders' },
        { label: 'Multi-Currency Wallets', href: '/wallets' },
        { label: 'Fund Wallet', href: '/funding' },
        { label: 'Supported Currencies', href: '/currencies' },
        { label: 'Live Pairs', href: '/pairs' },
      ],
    },
    {
      title: 'Resources',
      links: [
        { label: 'How It Works', href: '/#how-it-works' },
        { label: 'Rates & Pricing', href: '/#pricing' },
        { label: 'Global Subscriptions', href: '/subscriptions' },
        { label: 'Customer Support', href: '/support' },
      ],
    },
    {
      title: 'Legal & Compliance',
      links: [
        { label: 'Terms & Conditions', href: '/terms' },
        { label: 'Privacy Policy', href: '/privacy' },
        { label: 'KYC & AML Verification', href: '/terms#section-5' },
        { label: 'Customer Funds & Custody', href: '/terms#section-9' },
        { label: 'Refunds & Cancellations', href: '/terms#section-10' },
        { label: 'Complaints & Disputes', href: '/terms#section-19' },
      ],
    },
  ]

  return (
    <footer className={`border-t border-paper2 bg-white ${className}`}>
      <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-14">
        <div className="grid grid-cols-1 md:grid-cols-5 gap-10">
          {/* Brand Info */}
          <div className="md:col-span-2">
            <Link href="/" className="inline-flex items-center gap-2 mb-4 group">
              <span className="w-8 h-8 rounded-lg bg-ink flex items-center justify-center transition-transform group-hover:scale-105">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#C9A227" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round">
                  <path d="M7 8l-4 4 4 4M17 8l4 4-4 4M14 4l-4 16" />
                </svg>
              </span>
              <span className="font-display font-bold text-lg text-ink">
                Payment<span className="text-gold">Exchange</span>
              </span>
            </Link>

            <p className="text-xs text-muted leading-relaxed max-w-sm mb-4">
              Next-generation fiat and cryptocurrency exchange platform. Instant, non-custodial crypto conversions routed via premier liquidity partners with transparent live rates and automated settlement.
            </p>

            <div className="flex flex-wrap items-center gap-1.5 mb-5">
              <span className="text-[10px] font-mono uppercase text-muted/70 mr-1">Supported Protocols:</span>
              {['TRC20', 'ERC20', 'BEP20', 'Polygon', 'Arbitrum'].map(n => (
                <span key={n} className="text-[10px] font-mono bg-paper border border-paper2 px-2 py-0.5 rounded text-muted font-medium">
                  {n}
                </span>
              ))}
            </div>

            <div className="text-[11px] text-muted space-y-1 font-mono">
              <p>Official Website: <a href="https://paymentexchange.io" target="_blank" rel="noopener noreferrer" className="text-emerald hover:underline">https://paymentexchange.io</a></p>
              <p>Contact Support: <a href="mailto:support@paymentexchange.io" className="text-emerald hover:underline">support@paymentexchange.io</a></p>
            </div>
          </div>

          {/* Links Columns */}
          {footerSections.map(col => (
            <div key={col.title}>
              <p className="text-xs font-semibold uppercase tracking-wider text-ink mb-4 font-mono">
                {col.title}
              </p>
              <ul className="space-y-2.5 text-xs text-muted">
                {col.links.map(l => (
                  <li key={l.label}>
                    <Link href={l.href} className="hover:text-gold transition-colors block py-0.5">
                      {l.label}
                    </Link>
                  </li>
                ))}
              </ul>
            </div>
          ))}
        </div>

        {/* Bottom Bar */}
        <div className="mt-12 pt-6 border-t border-paper2 flex flex-col sm:flex-row items-center justify-between gap-4 text-xs text-muted">
          <p className="font-mono text-[11px]">
            &copy; {new Date().getFullYear()} PaymentExchange. All rights reserved.
          </p>
          <div className="flex items-center gap-4 text-[11px]">
            <Link href="/terms" className="hover:text-ink transition-colors">Terms of Service</Link>
            <span className="text-paper2">&bull;</span>
            <Link href="/privacy" className="hover:text-ink transition-colors">Privacy Policy</Link>
            <span className="text-paper2">&bull;</span>
            <span className="text-muted/60">ChangeNOW &amp; SimpleSwap Liquidity</span>
          </div>
        </div>
      </div>
    </footer>
  )
}
