import type { Metadata } from 'next'

// Not indexed, not in the sitemap, not linked from any navigation (owner decision 16).
export const metadata: Metadata = {
  title: 'Private send',
  robots: { index: false, follow: false },
}

export default function PrivateSendLayout({ children }: { children: React.ReactNode }) {
  return <div className="min-h-screen bg-[#0B1319] text-[#F3F6F4]">{children}</div>
}
