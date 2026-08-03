import type { Metadata } from 'next'
import Link from 'next/link'
import type { Currency } from '@/lib/types'
import GuestExchangeWizard from './GuestExchangeWizard'
import LandingNav from './LandingNav'

export const revalidate = 300 // ISR every 5 min

export const metadata: Metadata = {
  title: 'AGIO — Exchange currency at the rate on the board',
  description: 'Buy, sell, and hold 12 fiat and crypto currencies with fees shown before you confirm. No hidden spread.',
  alternates: { canonical: 'https://agio.example.com/' },
  openGraph: { title: 'AGIO — Exchange currency at the rate on the board', url: 'https://agio.example.com/', images: ['/og/landing.png'] },
}

async function getCurrencies(): Promise<Currency[]> {
  try {
    const res = await fetch(`${process.env.API_BASE_URL_INTERNAL}/currencies`, { next: { revalidate: 300 } })
    if (!res.ok) throw new Error()
    const json = await res.json()
    const data = json.data ?? json
    return Array.isArray(data) ? data : []
  } catch {
    return []
  }
}

export default async function LandingPage() {
  const currencies = await getCurrencies()

  const FALLBACK_TICKS = [
    { pair: 'USD / EUR', rate: '0.9241', dir: '▲', pct: '0.12%', color: 'text-emerald' },
    { pair: 'GBP / USD', rate: '1.2718', dir: '▼', pct: '0.08%', color: 'text-brick' },
    { pair: 'USD / JPY', rate: '157.42', dir: '▲', pct: '0.31%', color: 'text-emerald' },
    { pair: 'BTC / USD', rate: '64,120', dir: '▲', pct: '1.84%', color: 'text-emerald' },
    { pair: 'ETH / USD', rate: '3,412',  dir: '▲', pct: '0.92%', color: 'text-emerald' },
    { pair: 'EUR / GBP', rate: '0.8412', dir: '▼', pct: '0.04%', color: 'text-brick' },
    { pair: 'USD / AED', rate: '3.6725', dir: '—', pct: '0.00%', color: 'text-gold' },
  ]

  const ticks = currencies.length
    ? currencies.slice(0, 7).map((c) => ({ pair: `USD / ${c.code}`, rate: String(c.rate_to_base), dir: '▲', pct: '0.00%', color: 'text-emerald' }))
    : FALLBACK_TICKS

  const TickRow = () => (
    <div className="flex items-center">
      {ticks.map((t) => (
        <span key={t.pair} className="tick">
          {t.pair} <b className={t.color}>{t.rate}</b>{' '}
          <i className={`${t.color} not-italic`}>{t.dir} {t.pct}</i>
        </span>
      ))}
    </div>
  )

  const CURR_CHIPS = [
    { sym: '$', code: 'USD' }, { sym: '€', code: 'EUR' }, { sym: '£', code: 'GBP' },
    { sym: '¥', code: 'JPY' }, { sym: '₿', code: 'BTC' }, { sym: 'Ξ', code: 'ETH' },
    { sym: '₹', code: 'INR' }, { sym: '৳', code: 'BDT' }, { sym: 'AED', code: 'AED' },
    { sym: 'CHF', code: 'CHF' }, { sym: 'C$', code: 'CAD' },
  ]

  return (
    <div className="text-ink antialiased">
      <LandingNav />

      {/* HERO */}
      <section className="relative overflow-hidden">
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-14 pb-16 lg:pt-20 lg:pb-24 grid grid-cols-1 lg:grid-cols-2 gap-12 items-center">
          <div>
            <span className="stamp text-emerald mb-5">Licensed money service business</span>
            <h1 className="font-display text-4xl sm:text-5xl font-semibold tracking-tight leading-[1.08] mt-4">
              Exchange currency at the rate on the board — not the rate they hope you won&apos;t check.
            </h1>
            <p className="text-muted text-lg mt-5 max-w-lg leading-relaxed">
              Buy, sell, and hold 12 fiat and crypto currencies with fees shown before you confirm. Don&apos;t want an account yet? Exchange by document verification instead — no login needed, except for BDT.
            </p>
            <div className="flex flex-col sm:flex-row gap-3 mt-8">
              <Link href="/auth" className="text-center bg-emerald text-white font-medium px-6 py-3.5 rounded-md hover:bg-emerald/90 transition-colors">Open a free account</Link>
              <a href="#how" className="text-center border border-ink/20 font-medium px-6 py-3.5 rounded-md hover:bg-ink hover:text-white transition-colors">See how it works</a>
            </div>
            <div className="flex flex-wrap items-center gap-x-6 gap-y-2 mt-8 text-xs text-muted font-mono">
              {['No account required', '2-minute setup', 'Bank-grade security'].map((t) => (
                <span key={t} className="flex items-center gap-1.5">
                  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#1F7A5C" strokeWidth="2.2"><path d="M20 6L9 17l-5-5"/></svg>
                  {t}
                </span>
              ))}
            </div>
          </div>

          {/* Guest Exchange Wizard — client island */}
          <div className="relative">
            <GuestExchangeWizard currencies={currencies} />
            <div className="hidden sm:flex absolute -bottom-5 -left-5 bg-white border border-paper2 rounded-lg p-3.5 items-center gap-3 shadow-lg">
              <span className="w-9 h-9 rounded-full bg-gold/10 text-goldDark flex items-center justify-center shrink-0">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M12 3l7 3v6c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6l7-3z"/><path d="M9 12l2 2 4-4"/></svg>
              </span>
              <div>
                <p className="text-xs font-medium">No login required</p>
                <p className="text-[11px] text-muted font-mono">Verify by document instead</p>
              </div>
            </div>
          </div>
        </div>

        {/* Rate ticker — baked in at build, hydrated client-side */}
        <div className="bg-ink overflow-hidden border-y border-ink2">
          <div className="ticker-track py-2"><TickRow /><TickRow /></div>
        </div>
      </section>

      {/* STATS */}
      <section className="border-b border-paper2 bg-white">
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-10 grid grid-cols-2 lg:grid-cols-4 gap-6">
          {[
            { val: '$2.4B+', label: 'Exchanged annually' },
            { val: '180K+', label: 'Verified users' },
            { val: '12', label: 'Currencies supported' },
            { val: '99.98%', label: 'Platform uptime' },
          ].map((s) => (
            <div key={s.label}>
              <p className="font-display text-3xl font-semibold font-tab">{s.val}</p>
              <p className="text-xs text-muted uppercase tracking-wide mt-1">{s.label}</p>
            </div>
          ))}
        </div>
      </section>

      {/* FEATURES */}
      <section id="features" className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-20">
        <div className="max-w-xl mb-12">
          <span className="stamp text-gold">Why AGIO</span>
          <h2 className="font-display text-3xl font-semibold tracking-tight mt-4">Built like a ledger, not a black box</h2>
          <p className="text-muted mt-3 leading-relaxed">Every rate, fee, and reserve figure is visible before you commit.</p>
        </div>
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5">
          {[
            { color: 'bg-emerald/10 text-emerald', title: 'Instant settlement', desc: 'Card and mobile wallet exchanges settle immediately. Bank transfers clear in 1–2 business days.' },
            { color: 'bg-gold/10 text-goldDark', title: 'Bank-grade security', desc: 'Funds held in segregated reserve accounts. 2FA, encryption, and continuous monitoring by default.' },
            { color: 'bg-brick/10 text-brick', title: 'Transparent fees', desc: 'The fee is shown as a number, not buried in a marked-up rate. Calculate before you commit — always.' },
            { color: 'bg-ink/10 text-ink', title: 'Multi-currency wallets', desc: 'Hold USD, EUR, GBP, JPY, BTC and more in one account. Move between them without leaving the app.' },
            { color: 'bg-emerald/10 text-emerald', title: 'Human support', desc: 'Support tickets are answered by people who can see your transaction, not a script.' },
            { color: 'bg-gold/10 text-goldDark', title: 'Compliant by design', desc: 'KYC verification keeps the platform safe for everyone and unlocks higher limits as you go.' },
          ].map((f) => (
            <div key={f.title} className="feature-card bg-white border border-paper2 rounded-lg p-6">
              <span className={`w-10 h-10 rounded-md ${f.color} flex items-center justify-center mb-4`}>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 3"/></svg>
              </span>
              <h3 className="font-display font-semibold mb-1.5">{f.title}</h3>
              <p className="text-sm text-muted leading-relaxed">{f.desc}</p>
            </div>
          ))}
        </div>
      </section>

      {/* HOW IT WORKS */}
      <section id="how" className="bg-white border-y border-paper2">
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-20">
          <div className="max-w-xl mb-14">
            <span className="stamp text-emerald">How it works</span>
            <h2 className="font-display text-3xl font-semibold tracking-tight mt-4">Three steps, no branch visit</h2>
          </div>
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-8 relative">
            <div className="hidden sm:block step-line absolute top-6 left-[16.5%] right-[16.5%]" />
            {[
              { n: '01', title: 'Create & verify', desc: 'Sign up in two minutes, then upload an ID for KYC — most accounts are approved same-day.' },
              { n: '02', title: 'Fund your wallet', desc: 'Deposit by bank transfer, card, or mobile wallet. Funds land directly in your AGIO wallet.' },
              { n: '03', title: 'Exchange instantly', desc: 'Pick a pair, see the exact rate and fee, and confirm. Your new balance updates immediately.' },
            ].map((s) => (
              <div key={s.n} className="relative">
                <span className="w-12 h-12 rounded-full bg-ink text-gold font-display font-semibold flex items-center justify-center relative z-10 mb-5">{s.n}</span>
                <h3 className="font-display font-semibold mb-1.5">{s.title}</h3>
                <p className="text-sm text-muted leading-relaxed">{s.desc}</p>
              </div>
            ))}
          </div>
        </div>
      </section>

      {/* CURRENCIES */}
      <section id="currencies" className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-20">
        <div className="flex flex-col sm:flex-row sm:items-end justify-between gap-4 mb-10">
          <div className="max-w-xl">
            <span className="stamp text-gold">Currencies</span>
            <h2 className="font-display text-3xl font-semibold tracking-tight mt-4">Fiat and crypto, side by side</h2>
          </div>
          <p className="text-sm text-muted">More added quarterly based on demand.</p>
        </div>
        <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
          {CURR_CHIPS.map((c) => (
            <div key={c.code} className="curr-chip bg-white border border-paper2 rounded-lg p-4 text-center">
              <p className="font-display font-semibold text-lg">{c.sym}</p>
              <p className="text-xs font-mono mt-1">{c.code}</p>
            </div>
          ))}
          <div className="curr-chip border border-dashed border-paper2 rounded-lg p-4 text-center flex flex-col items-center justify-center text-muted">
            <p className="text-lg leading-none">+</p><p className="text-[11px] font-mono mt-1">More soon</p>
          </div>
        </div>
      </section>

      {/* SUBSCRIPTIONS TEASER */}
      <section id="subscriptions" className="bg-white border-y border-paper2">
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-20">
          <div className="flex flex-col lg:flex-row lg:items-end justify-between gap-6 mb-10">
            <div className="max-w-xl">
              <span className="stamp text-emerald">New</span>
              <h2 className="font-display text-3xl font-semibold tracking-tight mt-4">Pay for global subscriptions without a foreign card</h2>
              <p className="text-muted mt-3 leading-relaxed">ChatGPT Plus, Claude Pro, Netflix, and more — pay in BDT through bKash, Nagad, or bank transfer.</p>
            </div>
            <Link href="/subscriptions" className="shrink-0 inline-flex items-center gap-2 bg-ink text-white font-medium px-6 py-3 rounded-md hover:bg-ink2 transition-colors">
              Browse subscriptions
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
            </Link>
          </div>
          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 mb-8">
            {[
              { abbr: 'GPT', name: 'ChatGPT Plus', bg: 'bg-emerald text-white' },
              { abbr: 'C', name: 'Claude Pro', bg: 'bg-gold text-ink' },
              { abbr: 'N', name: 'Netflix', bg: 'bg-brick text-white' },
              { abbr: 'S', name: 'Spotify', bg: 'bg-emerald text-white' },
              { abbr: 'M365', name: 'Microsoft 365', bg: 'bg-ink2 text-white' },
            ].map((s) => (
              <div key={s.name} className="curr-chip bg-paper border border-paper2 rounded-lg p-4 text-center">
                <span className={`w-9 h-9 rounded-lg ${s.bg} flex items-center justify-center font-display font-semibold text-xs mx-auto mb-2`}>{s.abbr}</span>
                <p className="text-xs font-medium">{s.name}</p>
              </div>
            ))}
            <div className="curr-chip bg-paper border border-dashed border-paper2 rounded-lg p-4 text-center flex flex-col items-center justify-center text-muted">
              <p className="text-lg leading-none">+10</p><p className="text-[11px] font-mono mt-1">more</p>
            </div>
          </div>
        </div>
      </section>

      {/* SECURITY */}
      <section id="security" className="bg-ink text-paper">
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-20">
          <div className="max-w-xl mb-12">
            <span className="stamp text-gold">Security &amp; trust</span>
            <h2 className="font-display text-3xl font-semibold tracking-tight mt-4">Held to the standard of a bank counter, not a startup</h2>
            <p className="text-paper/60 mt-3 leading-relaxed">Every reserve is segregated, every session is logged, and every large exchange is reviewed by a person before it settles.</p>
          </div>
          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6">
            {[
              { title: 'End-to-end encryption', desc: 'TLS in transit, AES-256 at rest for every wallet and document.' },
              { title: 'Segregated reserves', desc: 'Customer funds are never commingled with operating capital.' },
              { title: '2FA on every account', desc: 'Login and withdrawal confirmation via authenticator app or SMS.' },
              { title: 'Full audit trail', desc: 'Every rate, fee, and admin action on your account is logged and reviewable.' },
            ].map((s) => (
              <div key={s.title}>
                <span className="w-11 h-11 rounded-md bg-ink2 flex items-center justify-center mb-4 text-gold">
                  <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><rect x="3" y="11" width="18" height="10" rx="2"/><path d="M7 11V7a5 5 0 0110 0v4"/></svg>
                </span>
                <h3 className="font-display font-semibold mb-1.5">{s.title}</h3>
                <p className="text-sm text-paper/60 leading-relaxed">{s.desc}</p>
              </div>
            ))}
          </div>
        </div>
      </section>

      {/* PRICING */}
      <section id="pricing" className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-20">
        <div className="grid grid-cols-1 lg:grid-cols-5 gap-10 items-center">
          <div className="lg:col-span-2">
            <span className="stamp text-emerald">Pricing</span>
            <h2 className="font-display text-3xl font-semibold tracking-tight mt-4">One fee line. No footnotes.</h2>
            <p className="text-muted mt-3 leading-relaxed">Fees scale down as your monthly volume grows — automatically, no negotiation required.</p>
          </div>
          <div className="lg:col-span-3 bg-white border border-paper2 rounded-lg overflow-hidden">
            <table className="w-full text-sm">
              <thead>
                <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
                  <th className="font-medium px-5 py-3">Monthly volume</th>
                  <th className="font-medium px-5 py-3">Buy fee</th>
                  <th className="font-medium px-5 py-3">Sell fee</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-paper2 font-mono">
                <tr><td className="px-5 py-3">Up to 5,000 USD</td><td className="px-5 py-3">1.5%</td><td className="px-5 py-3">1.2%</td></tr>
                <tr><td className="px-5 py-3">5,000 – 25,000 USD</td><td className="px-5 py-3">1.1%</td><td className="px-5 py-3">0.9%</td></tr>
                <tr><td className="px-5 py-3">25,000 USD+</td><td className="px-5 py-3 text-emerald">0.8%</td><td className="px-5 py-3 text-emerald">0.6%</td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      {/* CTA */}
      <section className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pb-20">
        <div className="bg-ink rounded-xl px-6 sm:px-12 py-12 sm:py-16 text-center relative overflow-hidden">
          <h2 className="font-display text-3xl sm:text-4xl font-semibold tracking-tight text-paper max-w-2xl mx-auto">Open an account and see today&apos;s rate for yourself</h2>
          <p className="text-paper/60 mt-3 max-w-md mx-auto">No commitment, no card required to sign up. Verification takes minutes.</p>
          <Link href="/auth" className="inline-block mt-8 bg-gold text-ink font-semibold px-8 py-3.5 rounded-md hover:bg-goldDark hover:text-white transition-colors">Open a free account</Link>
        </div>
      </section>

      {/* FOOTER */}
      <footer className="border-t border-paper2">
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-14 grid grid-cols-2 sm:grid-cols-4 gap-8">
          <div className="col-span-2 sm:col-span-1">
            <div className="flex items-center gap-2 mb-3">
              <span className="w-7 h-7 rounded-sm bg-ink flex items-center justify-center">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#C9A227" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M7 8l-4 4 4 4M17 8l4 4-4 4M14 4l-4 16"/></svg>
              </span>
              <span className="font-display font-bold">AGIO</span>
            </div>
            <p className="text-xs text-muted leading-relaxed">Currency exchange, shown at cost.</p>
          </div>
          {[
            { title: 'Product', links: [{ label: 'Wallets', href: '/wallets' }, { label: 'Exchange', href: '/exchange' }, { label: 'Subscriptions', href: '/subscriptions' }, { label: 'Pricing', href: '#pricing' }] },
            { title: 'Company', links: [{ label: 'About', href: '#' }, { label: 'Security', href: '#security' }, { label: 'Careers', href: '#' }, { label: 'Support', href: '/support' }] },
            { title: 'Legal', links: [{ label: 'Terms', href: '#' }, { label: 'Privacy', href: '#' }, { label: 'Compliance', href: '#' }] },
          ].map((col) => (
            <div key={col.title}>
              <p className="text-xs font-semibold uppercase tracking-wide mb-3">{col.title}</p>
              <ul className="space-y-2 text-sm text-muted">
                {col.links.map((l) => <li key={l.label}><Link href={l.href} className="hover:text-ink">{l.label}</Link></li>)}
              </ul>
            </div>
          ))}
        </div>
        <div className="border-t border-paper2 py-5">
          <p className="text-center text-xs text-muted font-mono">© 2026 AGIO Exchange Ltd. · All balances shown are illustrative.</p>
        </div>
      </footer>
    </div>
  )
}
