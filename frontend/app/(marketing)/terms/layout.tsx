import type { Metadata } from 'next'

export const metadata: Metadata = {
  title: 'Terms & Conditions — PaymentExchange',
  description: 'Review the official terms and conditions governing the use of PaymentExchange, fiat currency conversion, wallet features, and cryptocurrency exchange liquidity.',
  alternates: { canonical: 'https://paymentexchange.io/terms' },
  openGraph: {
    title: 'Terms & Conditions | PaymentExchange',
    description: 'Official legal terms and service conditions for PaymentExchange.',
    url: 'https://paymentexchange.io/terms',
    siteName: 'PaymentExchange',
    type: 'website',
  },
}

export default function TermsLayout({ children }: { children: React.ReactNode }) {
  return <>{children}</>
}
