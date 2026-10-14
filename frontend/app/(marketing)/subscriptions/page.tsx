import type { Metadata } from 'next'
import Link from 'next/link'
import LandingFooter from '../LandingFooter'

export const revalidate = 300

export const metadata: Metadata = {
  title: 'Pay for Global Subscriptions in BDT',
  description: 'Pay for ChatGPT Plus, Claude Pro, Netflix, Spotify and more using bKash, Nagad, or bank transfer. No foreign card needed.',
  alternates: { canonical: 'https://agio.example.com/subscriptions' },
  openGraph: { title: 'AGIO Subscriptions', url: 'https://agio.example.com/subscriptions', images: ['/og/landing.png'] },
}

const SERVICES = [
  { abbr: 'GPT', name: 'ChatGPT Plus', provider: 'OpenAI', usd: 20, bg: 'bg-emerald text-white', plans: ['Monthly — $20 / ৳2,200'] },
  { abbr: 'C', name: 'Claude Pro', provider: 'Anthropic', usd: 20, bg: 'bg-gold text-ink', plans: ['Monthly — $20 / ৳2,200'] },
  { abbr: 'N', name: 'Netflix', provider: 'Netflix', usd: 15.49, bg: 'bg-brick text-white', plans: ['Standard — $15.49 / ৳1,700', 'Premium — $22.99 / ৳2,530'] },
  { abbr: 'S', name: 'Spotify', provider: 'Spotify', usd: 10.99, bg: 'bg-emerald text-white', plans: ['Individual — $10.99 / ৳1,210'] },
  { abbr: 'M365', name: 'Microsoft 365', provider: 'Microsoft', usd: 9.99, bg: 'bg-ink2 text-white', plans: ['Personal — $9.99 / ৳1,100', 'Family — $12.99 / ৳1,430'] },
  { abbr: 'YT', name: 'YouTube Premium', provider: 'Google', usd: 13.99, bg: 'bg-brick text-white', plans: ['Individual — $13.99 / ৳1,540'] },
  { abbr: 'MJ', name: 'Midjourney', provider: 'Midjourney', usd: 10, bg: 'bg-ink text-gold', plans: ['Basic — $10 / ৳1,100', 'Standard — $30 / ৳3,300'] },
  { abbr: 'GH', name: 'GitHub Copilot', provider: 'GitHub', usd: 10, bg: 'bg-ink2 text-white', plans: ['Individual — $10 / ৳1,100'] },
]

const jsonLd = {
  '@context': 'https://schema.org',
  '@type': 'ItemList',
  name: 'AGIO Subscription Payment Services',
  itemListElement: SERVICES.map((s, i) => ({
    '@type': 'ListItem',
    position: i + 1,
    item: { '@type': 'Product', name: s.name, offers: { '@type': 'Offer', price: s.usd, priceCurrency: 'USD' } },
  })),
}

export default function SubscriptionsPage() {
  return (
    <div className="text-ink antialiased min-h-screen">
      <script type="application/ld+json" dangerouslySetInnerHTML={{ __html: JSON.stringify(jsonLd) }} />

      <header className="sticky top-0 z-30 bg-paper/95 backdrop-blur border-b border-paper2">
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center gap-6">
          <Link href="/" className="flex items-center gap-2 shrink-0">
            <span className="w-8 h-8 rounded-sm bg-ink flex items-center justify-center">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#C9A227" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M7 8l-4 4 4 4M17 8l4 4-4 4M14 4l-4 16"/></svg>
            </span>
            <span className="font-display font-bold text-lg tracking-tight">AGIO</span>
          </Link>
          <div className="ml-auto flex items-center gap-3">
            <Link href="/auth" className="text-sm font-medium px-4 py-2 hover:text-gold">Log in</Link>
            <Link href="/auth" className="text-sm font-medium bg-ink text-white px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors">Open free account</Link>
          </div>
        </div>
      </header>

      <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-16">
        <div className="max-w-2xl mb-12">
          <span className="stamp text-emerald">Subscriptions</span>
          <h1 className="font-display text-4xl font-semibold tracking-tight mt-4">Pay for global subscriptions without a foreign card</h1>
          <p className="text-muted mt-4 leading-relaxed text-lg">Pay in BDT through bKash, Nagad, or bank transfer. We settle the charge in USD on your behalf — usually within 30 minutes.</p>
        </div>

        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4 mb-16">
          {SERVICES.map((s) => (
            <div key={s.name} className="feature-card bg-white border border-paper2 rounded-lg p-5">
              <div className="flex items-center gap-3 mb-4">
                <span className={`w-10 h-10 rounded-lg ${s.bg} flex items-center justify-center font-display font-semibold text-sm shrink-0`}>{s.abbr}</span>
                <div>
                  <p className="font-display font-semibold text-sm">{s.name}</p>
                  <p className="text-xs text-muted">{s.provider}</p>
                </div>
              </div>
              <ul className="space-y-1.5">
                {s.plans.map((p) => (
                  <li key={p} className="text-xs font-mono text-muted flex items-center gap-1.5">
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="#1F7A5C" strokeWidth="2.5"><path d="M20 6L9 17l-5-5"/></svg>
                    {p}
                  </li>
                ))}
              </ul>
              <Link href="/auth" className="mt-4 w-full block text-center bg-ink text-white text-xs font-medium py-2 rounded-md hover:bg-ink2 transition-colors">Pay now</Link>
            </div>
          ))}
        </div>

        <div className="bg-white border border-paper2 rounded-lg p-8 max-w-2xl">
          <h2 className="font-display font-semibold text-xl mb-6">How it works</h2>
          <div className="space-y-5">
            {[
              { n: '1', text: 'Pick a service and plan — the BDT amount is shown up front.' },
              { n: '2', text: 'Pay with bKash, Nagad, or a local bank transfer — no card needed.' },
              { n: '3', text: 'We charge it in USD and activate your account — usually within 30 minutes.' },
            ].map((s) => (
              <div key={s.n} className="flex items-start gap-3">
                <span className="w-8 h-8 rounded-full bg-emerald/10 text-emerald flex items-center justify-center font-mono text-xs font-semibold shrink-0">{s.n}</span>
                <p className="text-sm text-muted">{s.text}</p>
              </div>
            ))}
          </div>
        </div>

        <p className="text-xs text-muted mt-8 max-w-2xl leading-relaxed">
          AGIO is an independent payment facilitator and is not affiliated with, endorsed by, or sponsored by OpenAI, Anthropic, Netflix, Spotify, Microsoft, or any other provider listed. Brand names are used for identification purposes only.
        </p>
      </div>
      <LandingFooter />
    </div>
  )
}
