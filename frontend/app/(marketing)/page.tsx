import type { Metadata } from 'next'
import Link from 'next/link'
import type { Currency, ExchangePair, PartnerProvider } from '@/lib/types'
import GuestExchangeWizard from './GuestExchangeWizard'
import LandingNav from './LandingNav'
import LandingFooter from './LandingFooter'
import AuthCheck from './AuthCheck'
import CurrencyChip from '@/components/shared/CurrencyChip'
import PairCard from '@/components/shared/PairCard'
import { PartnerTicker, PartnershipCta } from '@/components/landing/PartnerStrip'

export const revalidate = 300

export const metadata: Metadata = {
  title: 'PaymentExchange — Instant USDT & USDC Conversion',
  description:
    'Convert USDT to USDC and back instantly via real liquidity providers. Transparent fees, live quotes, on-chain settlement. KYC-compliant, no hidden spreads.',
  alternates: { canonical: 'https://paymentexchange.io/' },
  openGraph: {
    title: 'PaymentExchange — Instant USDT & USDC Conversion',
    url: 'https://paymentexchange.io/',
    images: ['/og/landing.png'],
  },
}

async function getPartners(): Promise<PartnerProvider[]> {
  const base = process.env.API_BASE_URL_INTERNAL ?? process.env.NEXT_PUBLIC_API_BASE_URL ?? 'http://app:8000/api/v1'
  try {
    const res = await fetch(`${base}/partners`, {
      next: { revalidate: 60 },
    })
    if (!res.ok) return []
    const json = await res.json()
    return (json.data ?? []) as PartnerProvider[]
  } catch (e) {
    console.error('[getPartners] failed:', e)
    return []
  }
}

async function getCurrencies(): Promise<Currency[]> {
  const base = process.env.API_BASE_URL_INTERNAL ?? process.env.NEXT_PUBLIC_API_BASE_URL ?? 'http://app:8000/api/v1'
  try {
    const res = await fetch(`${base}/currencies`, {
      // No Next.js data cache — Laravel already caches this response.
      // Using Next.js cache on top caused images to show as null after
      // the backfill ran because the stale cached response was served.
      cache: 'no-store',
    })
    if (!res.ok) throw new Error(`API ${res.status}`)
    const json = await res.json()
    const data = json.data ?? json
    return Array.isArray(data) ? (data as Currency[]) : []
  } catch (e) {
    console.error('[getCurrencies] failed:', e)
    return []
  }
}

async function getPopularPairs(): Promise<ExchangePair[]> {
  const base = process.env.API_BASE_URL_INTERNAL ?? process.env.NEXT_PUBLIC_API_BASE_URL ?? 'http://app:8000/api/v1'
  try {
    const res = await fetch(`${base}/exchange-pairs/popular`, {
      next: { revalidate: 300 },
    })
    if (!res.ok) return []
    const json = await res.json()
    return (json.data ?? []) as ExchangePair[]
  } catch {
    return []
  }
}

export default async function LandingPage() {
  const currencies = await getCurrencies()
  const popularPairs = await getPopularPairs()
  const partners = await getPartners()

  // Show only stablecoins + top cryptos prominently; cap at 12
  const featured = currencies
    .filter(c => c.status === 'active')
    .sort((a, b) => {
      const priority: Record<string, number> = { USDT: 0, USDC: 1, BTC: 2, ETH: 3 }
      return (priority[a.code] ?? 99) - (priority[b.code] ?? 99)
    })
    .slice(0, 12)

  const stablecoins = currencies.filter(c => c.type === 'stablecoin' && c.status === 'active').slice(0, 6)

  return (
    <div className="text-ink antialiased bg-paper">
      <LandingNav />

      {/* ── HERO ──────────────────────────────────────────────────────────── */}
      <section className="relative overflow-hidden bg-ink">
        {/* Grid background */}
        <div className="absolute inset-0 opacity-[0.04]" style={{ backgroundImage: 'linear-gradient(rgba(255,255,255,.1) 1px,transparent 1px),linear-gradient(90deg,rgba(255,255,255,.1) 1px,transparent 1px)', backgroundSize: '40px 40px' }} />

      <div className="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-16 pb-20 lg:pt-24 lg:pb-28">
        <AuthCheck
          guestContent={<GuestExchangeWizard currencies={currencies} />}
          currencies={currencies}
        />
      </div>

        {/* Live Partner Liquidity Providers Ticker (replaces rate ticker at bottom of hero) */}
        <div className="border-t border-ink2 overflow-hidden bg-ink">
          <PartnerTicker initialPartners={partners} />
        </div>
      </section>

      {/* ── PARTNERSHIP SECTION (Separate section below) ─────────────────────── */}
      <PartnershipCta />

      {/* ── STATS ─────────────────────────────────────────────────────────── */}
      <section className="border-b border-paper2 bg-white">
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-12 grid grid-cols-2 lg:grid-cols-4 gap-8">
          {[
            { val: '30s', label: 'Quote to locked rate' },
            { val: '1M+', label: 'Currency pairs available' },
            { val: '99.9%', label: 'Platform uptime' },
            { val: '$5,000', label: 'Max single transaction' },
          ].map(s => (
            <div key={s.label}>
              <p className="font-display text-3xl font-bold text-ink">{s.val}</p>
              <p className="text-xs text-muted uppercase tracking-wide mt-1">{s.label}</p>
            </div>
          ))}
        </div>
      </section>

      {/* ── HOW IT WORKS ─────────────────────────────────────────────────── */}
      <section id="how-it-works" className="bg-white border-b border-paper2">
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-20">
          <div className="max-w-xl mb-14">
            <span className="stamp text-gold">The flow</span>
            <h2 className="font-display text-3xl font-bold tracking-tight mt-3">Quote → Confirm → Receive</h2>
            <p className="text-muted mt-3 leading-relaxed">A single linear flow — no back-and-forth, no waiting for manual approval.</p>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6 relative">
            {/* Connector line desktop */}
            <div className="hidden lg:block absolute top-8 left-[12.5%] right-[12.5%] h-px bg-paper2" />

            {[
              {
                n: '01', color: 'bg-gold/10 text-gold border-gold/20',
                title: 'Request a live quote',
                desc: 'Pick USDT or USDC, choose the network (TRC-20, ERC-20, BEP-20), enter the amount. A real executable rate is fetched from ChangeNOW in under 30 seconds.',
              },
              {
                n: '02', color: 'bg-blue-50 text-blue-700 border-blue-100',
                title: 'Accept & lock the rate',
                desc: 'You have 30 seconds to accept. Once you confirm, the rate is locked. No re-pricing, no slippage after acceptance.',
              },
              {
                n: '03', color: 'bg-emerald/10 text-emerald border-emerald/20',
                title: 'Send your deposit',
                desc: 'You receive a unique deposit address for your sell asset. Send the exact amount. The platform watches the blockchain for confirmation.',
              },
              {
                n: '04', color: 'bg-ink/5 text-ink border-paper2',
                title: 'Receive on-chain',
                desc: 'Once confirmed, ChangeNOW executes the conversion and sends the buy asset directly to your destination wallet. Tracked end-to-end.',
              },
            ].map(s => (
              <div key={s.n} className="relative">
                <div className={`inline-flex w-14 h-14 rounded-xl border items-center justify-center font-display font-bold text-lg mb-5 relative z-10 ${s.color}`}>
                  {s.n}
                </div>
                <h3 className="font-display font-semibold mb-2 leading-snug">{s.title}</h3>
                <p className="text-sm text-muted leading-relaxed">{s.desc}</p>
              </div>
            ))}
          </div>
        </div>
      </section>

      {/* ── NETWORKS ─────────────────────────────────────────────────────── */}
      <section className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-20">
        <div className="grid grid-cols-1 lg:grid-cols-2 gap-14 items-center">
          <div>
            <span className="stamp text-emerald">Supported networks</span>
            <h2 className="font-display text-3xl font-bold tracking-tight mt-3">One platform, every chain</h2>
            <p className="text-muted mt-3 leading-relaxed max-w-md">
              Send and receive USDT and USDC on TRC-20 (Tron), ERC-20 (Ethereum), and BEP-20 (BNB Chain). Cross-chain conversions work seamlessly — send on Tron, receive on Ethereum.
            </p>
            <div className="mt-6 space-y-3">
              {[
                { name: 'TRON (TRC-20)', fee: '~1 USDT', time: '~1 min', badge: 'Low cost', badgeColor: 'text-emerald bg-emerald/10' },
                { name: 'Ethereum (ERC-20)', fee: '~5 USDT', time: '~3 min', badge: 'Widest support', badgeColor: 'text-blue-700 bg-blue-50' },
                { name: 'BNB Smart Chain (BEP-20)', fee: '~2 USDT', time: '~1 min', badge: 'Coming soon', badgeColor: 'text-muted bg-paper2' },
              ].map(n => (
                <div key={n.name} className="flex items-center gap-4 bg-white border border-paper2 rounded-xl p-4">
                  <div className="w-10 h-10 rounded-lg bg-ink flex items-center justify-center shrink-0">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#C9A227" strokeWidth="1.8"><circle cx="12" cy="5" r="2"/><circle cx="5" cy="19" r="2"/><circle cx="19" cy="19" r="2"/><path d="M12 7v4l-5 6M12 11l5 6"/></svg>
                  </div>
                  <div className="flex-1 min-w-0">
                    <p className="font-semibold text-sm">{n.name}</p>
                    <p className="text-xs text-muted">Fee ~{n.fee} · {n.time}</p>
                  </div>
                  <span className={`text-[11px] font-medium px-2.5 py-1 rounded-full shrink-0 ${n.badgeColor}`}>{n.badge}</span>
                </div>
              ))}
            </div>
          </div>

          {/* Visual exchange card */}
          <div className="bg-ink rounded-2xl p-8 space-y-5">
            <p className="text-paper/50 text-xs font-mono uppercase tracking-widest">Example conversion</p>
            <div className="flex items-center gap-4">
              <div className="bg-ink2 rounded-xl p-4 flex-1 text-center">
                <p className="text-paper/50 text-xs mb-1">You send</p>
                <p className="text-2xl font-bold font-mono text-paper">1,000</p>
                <p className="text-gold text-sm font-mono font-semibold mt-0.5">USDT · TRC-20</p>
              </div>
              <div className="text-paper/30">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
              </div>
              <div className="bg-ink2 rounded-xl p-4 flex-1 text-center">
                <p className="text-paper/50 text-xs mb-1">You receive</p>
                <p className="text-2xl font-bold font-mono text-emerald">996.70</p>
                <p className="text-gold text-sm font-mono font-semibold mt-0.5">USDC · ERC-20</p>
              </div>
            </div>
            <div className="bg-ink2 rounded-xl p-4 space-y-2 font-mono text-xs">
              {[
                ['Rate', '1 USDT = 0.99867 USDC'],
                ['Platform fee', '2.00 USDT (0.20%)'],
                ['Network cost', '1.30 USDT'],
                ['Settlement', 'On-chain via ChangeNOW'],
              ].map(([k, v]) => (
                <div key={k} className="flex justify-between">
                  <span className="text-paper/40">{k}</span>
                  <span className="text-paper/80">{v}</span>
                </div>
              ))}
            </div>
            <div className="flex items-center gap-2 text-xs text-paper/40">
              <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><circle cx="12" cy="12" r="10"/><path d="M12 8v4l3 3"/></svg>
              Quote valid for 30 seconds after request
            </div>
          </div>
        </div>
      </section>

      {/* ── CURRENCIES ───────────────────────────────────────────────────── */}
      {featured.length > 0 && (
        <section id="currencies" className="bg-white border-y border-paper2">
          <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-20">
            <div className="flex flex-col sm:flex-row sm:items-end justify-between gap-4 mb-10">
              <div>
                <span className="stamp text-gold">Currencies</span>
                <h2 className="font-display text-3xl font-bold tracking-tight mt-3">
                  {currencies.filter(c => c.status === 'active').length}+ assets, all networks
                </h2>
                <p className="text-muted mt-2">Synced live from ChangeNOW. New pairs added automatically.</p>
              </div>
              <Link href="/currencies" className="shrink-0 text-sm font-medium text-emerald hover:underline">
                See all currencies →
              </Link>
            </div>
            <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3">
              {featured.map(c => <CurrencyChip key={c.code} currency={c} />)}
            </div>
          </div>
        </section>
      )}

      {/* ── POPULAR PAIRS ────────────────────────────────────────────────── */}
      {popularPairs.length > 0 && (
        <section className="bg-paper border-b border-paper2">
          <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-20">
            <div className="flex flex-col sm:flex-row sm:items-end justify-between gap-4 mb-10">
              <div>
                <span className="stamp text-emerald">Live exchange pairs</span>
                <h2 className="font-display text-3xl font-bold tracking-tight mt-3">Popular pairs right now</h2>
                <p className="text-muted mt-2">Verified available via live provider APIs. Rates update every 5 minutes.</p>
              </div>
              <Link href="/pairs" className="shrink-0 text-sm font-medium text-emerald hover:underline flex items-center gap-1.5">
                Browse all pairs
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M9 18l6-6-6-6"/></svg>
              </Link>
            </div>
            <div className="flex items-center gap-4 mb-6 text-xs text-muted">
              <span className="font-medium">Liquidity via:</span>
              {[{id:'changenow',label:'ChangeNOW',color:'#3B82F6'},{id:'changelly',label:'Changelly',color:'#F59E0B'},{id:'simpleswap',label:'SimpleSwap',color:'#10B981'}].map(p => (
                <span key={p.id} className="flex items-center gap-1.5">
                  <span className="w-2 h-2 rounded-full" style={{background:p.color}} />{p.label}
                </span>
              ))}
            </div>
            <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 gap-3">
              {popularPairs.slice(0, 10).map(pair => (
                <PairCard key={pair.id} pair={pair} href="/exchange" />
              ))}
            </div>
            <div className="mt-8 text-center">
              <Link href="/pairs" className="inline-flex items-center gap-2 bg-ink text-paper font-semibold px-6 py-3 rounded-lg hover:bg-ink2 transition-colors text-sm">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
                Browse all exchange pairs
              </Link>
            </div>
          </div>
        </section>
      )}

      {/* ── FEATURES ─────────────────────────────────────────────────────── */}
      <section id="features" className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-20">
        <div className="max-w-xl mb-12">
          <span className="stamp text-gold">Why PaymentExchange</span>
          <h2 className="font-display text-3xl font-bold tracking-tight mt-3">Built for the serious operator</h2>
          <p className="text-muted mt-3 leading-relaxed">Not a toy swap. A production-grade platform with double-entry accounting, provider circuit breakers, and mandatory compliance controls.</p>
        </div>
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5">
          {[
            {
              color: 'bg-gold/10 text-gold',
              icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M13 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V9z"/><path d="M13 2v7h7"/></svg>,
              title: 'Live executable quotes',
              desc: 'Rates come from real provider APIs (ChangeNOW), not internal calculations. The quote you see is the price that executes.',
            },
            {
              color: 'bg-emerald/10 text-emerald',
              icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2h11"/></svg>,
              title: 'Rate locked on accept',
              desc: 'Once you click Accept, the rate is frozen. No slippage, no re-pricing at execution time. Your 996.70 USDC is exactly what you receive.',
            },
            {
              color: 'bg-blue-50 text-blue-700',
              icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M10 13a5 5 0 007.54.54l3-3a5 5 0 00-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 00-7.54-.54l-3 3a5 5 0 007.07 7.07l1.71-1.71"/></svg>,
              title: 'On-chain verification',
              desc: 'Every deposit is detected on the blockchain. Confirmation count tracked per network. No manual "I sent it" — the chain confirms it.',
            },
            {
              color: 'bg-ink/5 text-ink',
              icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M4 6h16M4 12h10M4 18h16"/></svg>,
              title: 'Double-entry ledger',
              desc: 'Every financial move produces a balanced journal entry. Platform P&L, customer liabilities, provider receivables — all tracked separately.',
            },
            {
              color: 'bg-orange-50 text-orange-700',
              icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M12 3l7 3v6c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6l7-3z"/></svg>,
              title: 'KYC & sanctions screening',
              desc: 'Configurable jurisdiction rules. Sanctions checks per transaction. Manual review workflow for flagged cases. No blind spot.',
            },
            {
              color: 'bg-brick/10 text-brick',
              icon: <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 3"/></svg>,
              title: 'Provider circuit breaker',
              desc: 'If ChangeNOW fails, the circuit breaker trips automatically and new orders are paused. Reconciliation catches any gaps after recovery.',
            },
          ].map(f => (
            <div key={f.title} className="bg-white border border-paper2 rounded-xl p-6 hover:border-gold/30 transition-colors">
              <span className={`w-10 h-10 rounded-lg ${f.color} flex items-center justify-center mb-4`}>{f.icon}</span>
              <h3 className="font-display font-semibold mb-2">{f.title}</h3>
              <p className="text-sm text-muted leading-relaxed">{f.desc}</p>
            </div>
          ))}
        </div>
      </section>

      {/* ── COMPLIANCE ───────────────────────────────────────────────────── */}
      <section id="compliance" className="bg-ink text-paper">
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-20">
          <div className="grid grid-cols-1 lg:grid-cols-2 gap-12 items-center">
            <div>
              <span className="stamp text-gold">Compliance-first</span>
              <h2 className="font-display text-3xl font-bold tracking-tight mt-3">
                Never designed to avoid KYC
              </h2>
              <p className="text-paper/60 mt-3 leading-relaxed">
                Every KYC level, daily limit, and country restriction is configurable — not hardcoded. The platform enforces controls before execution, not after the fact.
              </p>
              <div className="mt-8 space-y-4">
                {[
                  { title: 'Jurisdiction engine', desc: 'Per-country, per-product, per-asset rules. Block or allow with KYC level requirements.' },
                  { title: 'Sanctions screening', desc: 'Every user and wallet address screened. Matches create a risk case for manual review.' },
                  { title: 'Daily & monthly limits', desc: 'Configurable per jurisdiction. Applied automatically before quote acceptance.' },
                  { title: 'Audit trail', desc: 'Every order state transition, admin action, and webhook event is immutably logged.' },
                ].map(item => (
                  <div key={item.title} className="flex items-start gap-3">
                    <span className="w-5 h-5 rounded-full bg-gold/20 flex items-center justify-center shrink-0 mt-0.5">
                      <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="#C9A227" strokeWidth="3"><path d="M20 6L9 17l-5-5"/></svg>
                    </span>
                    <div>
                      <p className="text-sm font-semibold text-paper">{item.title}</p>
                      <p className="text-xs text-paper/50 mt-0.5">{item.desc}</p>
                    </div>
                  </div>
                ))}
              </div>
            </div>

            {/* Compliance status card */}
            <div className="bg-ink2 rounded-2xl p-6 space-y-3 border border-paper/10">
              <p className="text-xs font-mono text-paper/40 uppercase tracking-widest mb-2">Platform controls active</p>
              {[
                { label: 'Jurisdiction rules', status: 'Enforced', ok: true },
                { label: 'Sanctions screening', status: 'Active (stub → real provider)', ok: true },
                { label: 'KYC gate on exchange', status: 'Configurable per currency', ok: true },
                { label: 'Quote TTL', status: '30 seconds', ok: true },
                { label: 'Webhook signature verify', status: 'HMAC-SHA256', ok: true },
                { label: 'Idempotency keys', status: 'All financial operations', ok: true },
                { label: 'Double-entry ledger', status: 'Balanced entries enforced', ok: true },
              ].map(row => (
                <div key={row.label} className="flex items-center justify-between py-2 border-b border-paper/5 last:border-0">
                  <span className="text-xs text-paper/60">{row.label}</span>
                  <div className="flex items-center gap-1.5">
                    <span className={`w-1.5 h-1.5 rounded-full ${row.ok ? 'bg-emerald' : 'bg-brick'}`} />
                    <span className="text-[11px] font-mono text-paper/70">{row.status}</span>
                  </div>
                </div>
              ))}
            </div>
          </div>
        </div>
      </section>

      {/* ── PRICING ──────────────────────────────────────────────────────── */}
      <section id="pricing" className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-20">
        <div className="grid grid-cols-1 lg:grid-cols-5 gap-10 items-center">
          <div className="lg:col-span-2">
            <span className="stamp text-emerald">Transparent pricing</span>
            <h2 className="font-display text-3xl font-bold tracking-tight mt-3">One fee number. No footnotes.</h2>
            <p className="text-muted mt-3 leading-relaxed">
              Platform fee is shown in the quote before you confirm. Provider fees and network costs are itemised separately so you know exactly what you're paying.
            </p>
            <div className="mt-6 bg-paper border border-paper2 rounded-xl p-4 space-y-2 font-mono text-xs">
              <p className="text-[10px] text-muted uppercase tracking-widest mb-1">Quote breakdown</p>
              {[
                ['Sell amount', '1,000.00 USDT'],
                ['Platform fee (0.20%)', '− 2.00 USDT'],
                ['Network cost (TRC-20)', '− 1.30 USDT'],
                ['Provider fee', '− 0.00 USDT'],
              ].map(([k, v]) => (
                <div key={k} className="flex justify-between text-muted">
                  <span>{k}</span><span>{v}</span>
                </div>
              ))}
              <div className="flex justify-between font-semibold text-ink border-t border-paper2 pt-2 mt-1">
                <span>You receive</span><span className="text-emerald">996.70 USDC</span>
              </div>
            </div>
          </div>
          <div className="lg:col-span-3 bg-white border border-paper2 rounded-xl overflow-hidden">
            <div className="bg-paper border-b border-paper2 px-5 py-3">
              <p className="text-xs font-semibold text-muted uppercase tracking-wider">Fee schedule by monthly volume</p>
            </div>
            <table className="w-full text-sm">
              <thead>
                <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
                  <th className="font-medium px-5 py-3">Monthly volume</th>
                  <th className="font-medium px-5 py-3">Platform fee</th>
                  <th className="font-medium px-5 py-3">Effective rate</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-paper2 font-mono">
                <tr className="hover:bg-paper/50"><td className="px-5 py-3">Up to $5,000</td><td className="px-5 py-3">0.20%</td><td className="px-5 py-3">Standard</td></tr>
                <tr className="hover:bg-paper/50"><td className="px-5 py-3">$5,000 – $25,000</td><td className="px-5 py-3">0.15%</td><td className="px-5 py-3">Reduced</td></tr>
                <tr className="hover:bg-paper/50"><td className="px-5 py-3">$25,000+</td><td className="px-5 py-3 text-emerald font-semibold">0.10%</td><td className="px-5 py-3 text-emerald">Premium</td></tr>
              </tbody>
            </table>
            <div className="px-5 py-3 bg-paper/30 border-t border-paper2">
              <p className="text-xs text-muted">Network fees are charged at cost and vary by blockchain. All fees shown in the quote before you confirm.</p>
            </div>
          </div>
        </div>
      </section>

      {/* ── PROMO VIDEO ─────────────────────────────────────────────────── */}
      <section className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-20">
        <div className="max-w-xl mb-10">
          <span className="stamp text-gold">Platform overview</span>
          <h2 className="font-display text-3xl font-bold tracking-tight mt-3">See AGIO in action</h2>
          <p className="text-muted mt-3 leading-relaxed">
            35 seconds. Live quote engine, circuit-breaker routing, order lifecycle,
            subscription payments and the full observability stack.
          </p>
        </div>

        {/* 16:9 video stage */}
        <div
          className="relative w-full rounded-2xl overflow-hidden border border-paper2 shadow-2xl bg-[#0D1B2A]"
          style={{ aspectRatio: '16/9' }}
        >
          {/* live badge */}
          <div className="absolute top-3 left-4 z-10 flex items-center gap-2 pointer-events-none">
            <span className="w-1.5 h-1.5 rounded-full bg-gold animate-pulse" />
            <span className="text-[10px] font-mono text-gold/70 uppercase tracking-widest select-none">
              Platform demo
            </span>
          </div>

          <iframe
            src="/promo.html"
            title="AGIO platform overview"
            className="w-full h-full border-0 block"
            loading="lazy"
            allow="autoplay"
            scrolling="no"
          />
        </div>
      </section>

      {/* ── SUBSCRIPTIONS ────────────────────────────────────────────── */}
      <section id="subscriptions" className="bg-white border-b border-paper2">
        <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-20">
          <div className="flex flex-col sm:flex-row sm:items-end justify-between gap-4 mb-10">
            <div>
              <span className="stamp text-gold">Global subscriptions</span>
              <h2 className="font-display text-3xl font-bold tracking-tight mt-3">
                Pay for ChatGPT, Netflix & more in BDT
              </h2>
              <p className="text-muted mt-2 max-w-xl">
                No foreign card needed. Pay via bKash, Nagad, or bank transfer — we settle in USD on your behalf, usually within 30 minutes.
              </p>
            </div>
            <Link href="/subscriptions" className="shrink-0 text-sm font-medium text-emerald hover:underline flex items-center gap-1.5">
              See all services
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M9 18l6-6-6-6"/></svg>
            </Link>
          </div>

          <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-4">
            {[
              { abbr: 'GPT', name: 'ChatGPT Plus',     price: '$20 / ৳2,200',  bg: 'bg-emerald/10 text-emerald' },
              { abbr: 'C',   name: 'Claude Pro',        price: '$20 / ৳2,200',  bg: 'bg-gold/10 text-goldDark'   },
              { abbr: 'N',   name: 'Netflix',           price: 'from ৳1,700',   bg: 'bg-brick/10 text-brick'     },
              { abbr: 'S',   name: 'Spotify',           price: '$10.99 / ৳1,210', bg: 'bg-emerald/10 text-emerald' },
              { abbr: 'M365',name: 'Microsoft 365',     price: 'from ৳1,100',   bg: 'bg-ink/5 text-ink'          },
              { abbr: 'YT',  name: 'YouTube Premium',   price: '$13.99 / ৳1,540', bg: 'bg-brick/10 text-brick'   },
              { abbr: 'MJ',  name: 'Midjourney',        price: 'from ৳1,100',   bg: 'bg-ink/5 text-ink'          },
              { abbr: 'GH',  name: 'GitHub Copilot',    price: '$10 / ৳1,100',  bg: 'bg-emerald/10 text-emerald' },
            ].map((s) => (
              <Link
                key={s.name}
                href="/subscriptions"
                className="bg-white border border-paper2 rounded-xl p-4 hover:border-gold/40 hover:shadow-sm transition-all group"
              >
                <div className="flex items-center gap-3 mb-3">
                  <span className={`w-9 h-9 rounded-lg ${s.bg} flex items-center justify-center font-display font-bold text-xs shrink-0`}>
                    {s.abbr}
                  </span>
                  <p className="font-semibold text-sm text-ink leading-tight">{s.name}</p>
                </div>
                <p className="text-xs font-mono text-muted">{s.price}</p>
                <p className="text-[11px] text-emerald font-medium mt-2 group-hover:underline">Pay in BDT →</p>
              </Link>
            ))}
          </div>

          <div className="mt-8 flex flex-wrap gap-3 items-center">
            <span className="text-xs text-muted">Accepted payment:</span>
            {['bKash', 'Nagad', 'Bank Transfer'].map((m) => (
              <span key={m} className="text-xs font-medium bg-paper border border-paper2 px-3 py-1 rounded-full text-ink">
                {m}
              </span>
            ))}
            <span className="text-xs text-muted ml-2">· Usually activated within 30 minutes</span>
          </div>
        </div>
      </section>

      {/* ── CTA ──────────────────────────────────────────────────────────── */}
      <section className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pb-20">
        <div className="bg-ink rounded-2xl px-6 sm:px-14 py-14 text-center relative overflow-hidden">
          {/* Decorative */}
          <div className="absolute inset-0 opacity-[0.03]" style={{ backgroundImage: 'radial-gradient(circle at 20% 50%, #C9A227 0%, transparent 60%), radial-gradient(circle at 80% 50%, #1F7A5C 0%, transparent 60%)' }} />
          <div className="relative">
            <span className="inline-flex items-center gap-2 text-gold text-xs font-mono bg-gold/10 border border-gold/20 px-3 py-1 rounded-full mb-5">
              <span className="w-1.5 h-1.5 rounded-full bg-gold animate-pulse" />
              Live platform — real quotes
            </span>
            <h2 className="font-display text-3xl sm:text-4xl font-bold tracking-tight text-paper max-w-2xl mx-auto">
              Ready to exchange? Get a live quote in 30 seconds.
            </h2>
            <p className="text-paper/50 mt-3 max-w-md mx-auto text-sm">
              No commitment to create an account. KYC takes under 5 minutes. Start with USDT → USDC on TRC-20.
            </p>
            <div className="flex flex-col sm:flex-row gap-3 justify-center mt-8">
              <Link href="/auth" className="bg-gold text-ink font-semibold px-8 py-3.5 rounded-lg hover:opacity-90 transition-opacity">
                Open free account
              </Link>
              <Link href="/exchange" className="border border-paper/20 text-paper font-medium px-8 py-3.5 rounded-lg hover:bg-ink2 transition-colors">
                Try without account
              </Link>
            </div>
          </div>
        </div>
      </section>

      {/* ── FOOTER ───────────────────────────────────────────────────────── */}
      <LandingFooter />
    </div>
  )
}
