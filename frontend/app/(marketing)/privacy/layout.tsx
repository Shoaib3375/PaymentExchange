import type { Metadata } from 'next'

export const metadata: Metadata = {
  title: 'Privacy Policy — PaymentExchange',
  description: 'Understand how PaymentExchange processes, protects, and handles personal data, transaction records, identity verification, and third-party liquidity provider sharing.',
  alternates: { canonical: 'https://paymentexchange.io/privacy' },
  openGraph: {
    title: 'Privacy Policy | PaymentExchange',
    description: 'Data protection and privacy practices for PaymentExchange users and visitors.',
    url: 'https://paymentexchange.io/privacy',
    siteName: 'PaymentExchange',
    type: 'website',
  },
}

export default function PrivacyLayout({ children }: { children: React.ReactNode }) {
  return <>{children}</>
}
