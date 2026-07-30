import type { Metadata } from 'next'

export const metadata: Metadata = {
  title: { default: 'AGIO — Exchange currency at the real rate', template: '%s | AGIO' },
  description: 'Buy, sell, and hold 12 fiat and crypto currencies with fees shown before you confirm. No hidden spread.',
  alternates: { canonical: 'https://agio.example.com/' },
  openGraph: {
    siteName: 'AGIO',
    type: 'website',
    images: [{ url: '/og/landing.png', width: 1200, height: 630 }],
  },
  twitter: { card: 'summary_large_image', images: ['/og/landing.png'] },
}

const jsonLd = {
  '@context': 'https://schema.org',
  '@type': 'FinancialService',
  name: 'AGIO Exchange',
  url: 'https://agio.example.com',
  description: 'Licensed money service business offering currency exchange at transparent rates.',
  serviceType: 'Currency Exchange',
}

export default function MarketingLayout({ children }: { children: React.ReactNode }) {
  return (
    <>
      <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: JSON.stringify(jsonLd) }} />
      {children}
    </>
  )
}
