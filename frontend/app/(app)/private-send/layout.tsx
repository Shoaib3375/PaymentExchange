import type { Metadata } from 'next'

// Not indexed and not linked from the user sidebar (owner decision 16).
export const metadata: Metadata = {
  title: 'Private send',
  robots: { index: false, follow: false },
}

export default function PrivateSendAppLayout({ children }: { children: React.ReactNode }) {
  return children
}
