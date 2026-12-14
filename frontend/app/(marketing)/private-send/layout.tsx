import type { Metadata } from 'next'
import { PrivateSendShell } from '@/components/private-send/PrivateSendShell'

// Not indexed and not linked from any navigation (owner decision 16).
export const metadata: Metadata = {
  title: 'Send privately',
  robots: { index: false, follow: false },
}

export default function PrivateSendLayout({ children }: { children: React.ReactNode }) {
  return <PrivateSendShell>{children}</PrivateSendShell>
}
