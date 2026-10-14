import type { Metadata } from 'next'
import LandingNav from '../LandingNav'
import LandingFooter from '../LandingFooter'

export const metadata: Metadata = {
  title: 'Crypto Market & Exchanger Rates Comparison | PaymentExchange',
  description:
    'Live cryptocurrency prices, top trading pairs, and side-by-side exchanger rate comparisons across leading liquidity providers. Compare rates, execution speed, and AML/KYC policies.',
  alternates: { canonical: 'https://paymentexchange.io/market' },
  openGraph: {
    title: 'Crypto Market & Exchanger Rates Comparison | PaymentExchange',
    description:
      'Compare cryptocurrency market prices, exchange rates, and provider execution speed side-by-side.',
    url: 'https://paymentexchange.io/market',
    images: ['/og/landing.png'],
  },
}

export default function MarketLayout({ children }: { children: React.ReactNode }) {
  return (
    <div className="min-h-screen bg-paper dark:bg-ink text-ink dark:text-paper antialiased flex flex-col">
      <LandingNav />
      <main className="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-8 sm:py-10">
        {children}
      </main>
      <LandingFooter />
    </div>
  )
}
