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
    <div className="min-h-screen bg-[#0B1319] text-[#F3F6F4] antialiased flex flex-col relative selection:bg-gold selection:text-ink">
      {/* Subtle luxury ambient glow */}
      <div className="absolute top-0 left-1/2 -translate-x-1/2 w-full max-w-6xl h-80 bg-gradient-to-b from-gold/5 via-emerald/5 to-transparent blur-3xl pointer-events-none" />
      <LandingNav />
      <main className="relative z-10 flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-8 sm:py-10">
        {children}
      </main>
      <LandingFooter />
    </div>
  )
}
