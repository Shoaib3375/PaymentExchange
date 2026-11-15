'use client'

import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { MarketApi } from '@/lib/api'
import type { PartnerProvider } from '@/lib/types'

// Fallback initial partners matching the official partners in design
export const DEFAULT_PARTNERS: PartnerProvider[] = [
  {
    id: 1,
    identifier: 'changenow',
    legal_name: 'ChangeNOW',
    website_url: 'https://changenow.io',
    logo_url: 'https://changenow.io/images/logo-round.svg',
    logo_svg: '<svg viewBox="0 0 170 32" fill="none" xmlns="http://www.w3.org/2000/svg" class="h-6 md:h-7 w-auto"><text x="0" y="24" fill="#FFFFFF" font-family="system-ui, -apple-system, sans-serif" font-weight="600" font-size="24" letter-spacing="-0.5">Change</text><text x="96" y="24" fill="#00DF89" font-family="system-ui, -apple-system, sans-serif" font-weight="700" font-size="24" letter-spacing="-0.5">NOW</text></svg>',
    sort_order: 1,
  },
  {
    id: 2,
    identifier: 'changelly',
    legal_name: 'changelly',
    website_url: 'https://changelly.com',
    logo_url: 'https://changelly.com/logo.svg',
    logo_svg: '<svg viewBox="0 0 160 32" fill="none" xmlns="http://www.w3.org/2000/svg" class="h-6 md:h-7 w-auto"><rect x="0" y="4" width="24" height="24" rx="6" fill="#28B665"/><path d="M16 8L8 14.5L10 18L13.5 17L12 20.5L15.5 22.5L16 8Z" fill="#FFFFFF"/><circle cx="14" cy="11" r="1.5" fill="#28B665"/><text x="32" y="23" fill="#FFFFFF" font-family="system-ui, -apple-system, sans-serif" font-weight="600" font-size="22" letter-spacing="-0.3">changelly</text></svg>',
    sort_order: 2,
  },
  {
    id: 3,
    identifier: 'simpleswap',
    legal_name: 'SimpleSwap',
    website_url: 'https://simpleswap.io',
    logo_url: 'https://simpleswap.io/static/images/logo.svg',
    logo_svg: '<svg viewBox="0 0 165 32" fill="none" xmlns="http://www.w3.org/2000/svg" class="h-6 md:h-7 w-auto"><path d="M4 14L14 4C16.5 1.5 20.5 1.5 23 4L13 14C10.5 16.5 6.5 16.5 4 14Z" fill="#1375D6"/><path d="M10 20L20 10C22.5 7.5 26.5 7.5 29 10L19 20C16.5 22.5 12.5 22.5 10 20Z" fill="#0051B3"/><text x="36" y="23" fill="#FFFFFF" font-family="system-ui, -apple-system, sans-serif" font-weight="600" font-size="21" letter-spacing="-0.3">SimpleSwap</text></svg>',
    sort_order: 3,
  },
  {
    id: 4,
    identifier: 'nexchange',
    legal_name: 'n.exchange',
    website_url: 'https://n.exchange',
    logo_url: 'https://n.exchange/static/img/logo.svg',
    logo_svg: '<svg viewBox="0 0 160 32" fill="none" xmlns="http://www.w3.org/2000/svg" class="h-6 md:h-7 w-auto"><path d="M4 6V26H10V14.5L18 26H24V6H18V17.5L10 6H4Z" fill="url(#nex-grad-landing)"/><text x="32" y="23" fill="#FFFFFF" font-family="system-ui, -apple-system, sans-serif" font-weight="600" font-size="22" letter-spacing="-0.3">n.exchange</text><defs><linearGradient id="nex-grad-landing" x1="4" y1="6" x2="24" y2="26" gradientUnits="userSpaceOnUse"><stop stop-color="#4F46E5"/><stop offset="1" stop-color="#2563EB"/></linearGradient></defs></svg>',
    sort_order: 4,
  },
  {
    id: 5,
    identifier: 'stealthex',
    legal_name: 'StealthEX',
    website_url: 'https://stealthex.io',
    logo_url: 'https://stealthex.io/images/logo.svg',
    logo_svg: '<svg viewBox="0 0 155 32" fill="none" xmlns="http://www.w3.org/2000/svg" class="h-6 md:h-7 w-auto"><text x="0" y="23" fill="#FFFFFF" font-family="system-ui, -apple-system, sans-serif" font-weight="700" font-size="22" letter-spacing="-0.4">Stealth</text><path d="M96 6H120L114 26H90L96 6Z" fill="#FFFFFF"/><text x="96" y="23" fill="#000000" font-family="system-ui, -apple-system, sans-serif" font-weight="900" font-size="20">EX</text><path d="M124 11L130 16L124 21" stroke="#FFFFFF" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/></svg>',
    sort_order: 5,
  },
  {
    id: 6,
    identifier: 'godex',
    legal_name: 'GODEX',
    website_url: 'https://godex.io',
    logo_url: 'https://godex.io/img/logo.svg',
    logo_svg: '<svg viewBox="0 0 140 32" fill="none" xmlns="http://www.w3.org/2000/svg" class="h-6 md:h-7 w-auto"><text x="0" y="24" fill="#FFFFFF" font-family="system-ui, -apple-system, sans-serif" font-weight="800" font-size="24" letter-spacing="1">GODE</text><path d="M88 6L102 26M102 6L88 26" stroke="#0099FF" stroke-width="5" stroke-linecap="round"/></svg>',
    sort_order: 6,
  },
  {
    id: 7,
    identifier: 'exolix',
    legal_name: 'EXOLIX',
    website_url: 'https://exolix.com',
    logo_url: 'https://exolix.com/static/images/logo.svg',
    logo_svg: '<svg viewBox="0 0 140 32" fill="none" xmlns="http://www.w3.org/2000/svg" class="h-6 md:h-7 w-auto"><text x="0" y="24" fill="#FFFFFF" font-family="system-ui, -apple-system, sans-serif" font-weight="800" font-size="24" letter-spacing="1">EX</text><path d="M48 10L55 17L62 10" stroke="#00D2B4" stroke-width="4" stroke-linecap="round"/><path d="M48 22L55 15L62 22" stroke="#FF5555" stroke-width="4" stroke-linecap="round"/><text x="68" y="24" fill="#FFFFFF" font-family="system-ui, -apple-system, sans-serif" font-weight="800" font-size="24" letter-spacing="1">LIX</text></svg>',
    sort_order: 7,
  },
  {
    id: 8,
    identifier: 'alfacash',
    legal_name: 'alfacash',
    website_url: 'https://alfacash.com',
    logo_url: 'https://alfacash.com/static/images/logo.svg',
    logo_svg: '<svg viewBox="0 0 150 32" fill="none" xmlns="http://www.w3.org/2000/svg" class="h-6 md:h-7 w-auto"><path d="M4 26C7 16 13 8 22 6C17 14 13 20 10 26H4Z" fill="#00DF89"/><path d="M12 26C15 18 19 12 25 10C21 16 18 21 16 26H12Z" fill="#00B36B"/><text x="32" y="23" fill="#FFFFFF" font-family="system-ui, -apple-system, sans-serif" font-weight="600" font-size="22" letter-spacing="-0.3">alfacash</text></svg>',
    sort_order: 8,
  },
]

interface PartnerTickerProps {
  initialPartners?: PartnerProvider[]
}

/**
 * ── 1. Partner Ticker Track ──────────────────────────────────────────────────
 * Replaces the old class="ticker-track py-2.5" rate ticker inside the landing page.
 * Displays only the seamless scrolling partner logos with hover-pause.
 */
export function PartnerTicker({ initialPartners = [] }: PartnerTickerProps) {
  const { data: partners = [] } = useQuery<PartnerProvider[]>({
    queryKey: ['landing-partners'],
    queryFn: async () => {
      const res = await MarketApi.partners()
      const list = res.data?.data ?? res.data ?? []
      return Array.isArray(list) && list.length > 0 ? list : DEFAULT_PARTNERS
    },
    initialData: initialPartners.length > 0 ? initialPartners : DEFAULT_PARTNERS,
    staleTime: 60 * 1000,
  })

  const partnerList = partners.length > 0 ? partners : DEFAULT_PARTNERS
  const tickerPartners = [...partnerList, ...partnerList]

  return (
    <div className="w-full overflow-hidden select-none [mask-image:_linear-gradient(to_right,transparent_0,_black_128px,_black_calc(100%-128px),transparent_100%)]">
      <div className="ticker-track py-3 sm:py-3.5 flex items-center hover:[animation-play-state:paused]">
        {tickerPartners.map((p, index) => {
          const hasSvg = Boolean(p.logo_svg)
          const hasUrl = Boolean(p.logo_url)

          return (
            <div
              key={`${p.identifier || p.id}-${index}`}
              className="shrink-0 px-6 sm:px-10 flex items-center justify-center transition-all duration-300 hover:scale-105"
            >
              {p.website_url ? (
                <a
                  href={p.website_url}
                  target="_blank"
                  rel="noopener noreferrer"
                  title={`Visit ${p.legal_name}`}
                  className="flex items-center group cursor-pointer opacity-85 hover:opacity-100 transition-opacity"
                >
                  {hasSvg ? (
                    <div
                      className="flex items-center justify-center h-7 md:h-8"
                      dangerouslySetInnerHTML={{ __html: p.logo_svg! }}
                    />
                  ) : hasUrl ? (
                    <img
                      src={p.logo_url!}
                      alt={p.legal_name}
                      className="h-6 md:h-7 w-auto max-w-[150px] object-contain brightness-95 group-hover:brightness-110 transition-all"
                    />
                  ) : (
                    <span className="font-display font-bold text-white text-base md:text-lg tracking-wide group-hover:text-gold transition-colors">
                      {p.legal_name}
                    </span>
                  )}
                </a>
              ) : (
                <div className="flex items-center opacity-85 hover:opacity-100 transition-opacity">
                  {hasSvg ? (
                    <div
                      className="flex items-center justify-center h-7 md:h-8"
                      dangerouslySetInnerHTML={{ __html: p.logo_svg! }}
                    />
                  ) : hasUrl ? (
                    <img
                      src={p.logo_url!}
                      alt={p.legal_name}
                      className="h-6 md:h-7 w-auto max-w-[150px] object-contain brightness-95"
                    />
                  ) : (
                    <span className="font-display font-bold text-white text-base md:text-lg tracking-wide">
                      {p.legal_name}
                    </span>
                  )}
                </div>
              )}
            </div>
          )
        })}
      </div>
    </div>
  )
}

/**
 * ── 2. Partnership CTA Section ───────────────────────────────────────────────
 * Separate section below the ticker with the centered 'CONTACT US FOR PARTNERSHIP ->' button.
 * Clicking opens an interactive partnership inquiry modal.
 */
export function PartnershipCta() {
  const [modalOpen, setModalOpen] = useState(false)
  const [inquirySent, setInquirySent] = useState(false)
  const [inquiryForm, setInquiryForm] = useState({
    companyName: '',
    contactEmail: '',
    telegram: '',
    message: '',
  })

  const handleInquirySubmit = (e: React.FormEvent) => {
    e.preventDefault()
    setInquirySent(true)
  }

  return (
    <section className="bg-[#0b1014] border-t border-[#18232b] border-b border-[#18232b] py-6 sm:py-8 px-4 flex justify-center items-center relative overflow-hidden">
      {/* Background ambient glow */}
      <div className="absolute inset-0 bg-radial-gradient pointer-events-none opacity-30" />

      {/* Button: CONTACT US FOR PARTNERSHIP → */}
      <button
        onClick={() => setModalOpen(true)}
        className="group relative inline-flex items-center gap-2 px-5 py-2 sm:px-6 sm:py-2.5 rounded-sm border border-[#00d2ff]/40 bg-[#00d2ff]/5 text-[#00d2ff] hover:bg-[#00d2ff]/15 hover:border-[#00d2ff] text-[11px] sm:text-xs font-mono font-semibold tracking-wider uppercase transition-all duration-200 shadow-sm hover:shadow-[0_0_20px_rgba(0,210,255,0.25)]"
      >
        <span>CONTACT US FOR PARTNERSHIP</span>
        <span className="transition-transform duration-200 group-hover:translate-x-1">→</span>
      </button>

      {/* Partnership Inquiry Modal */}
      {modalOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/75 backdrop-blur-xs animate-in fade-in duration-150">
          <div className="relative w-full max-w-lg bg-[#11191f] border border-[#21303a] rounded-xl p-6 sm:p-7 shadow-2xl text-left text-paper">
            {/* Close button */}
            <button
              onClick={() => {
                setModalOpen(false)
                setInquirySent(false)
              }}
              className="absolute top-4 right-4 text-paper/50 hover:text-white p-1 rounded-md transition-colors"
              aria-label="Close"
            >
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                <path d="M18 6L6 18M6 6l12 12" />
              </svg>
            </button>

            {inquirySent ? (
              <div className="text-center py-8 space-y-3">
                <div className="w-12 h-12 rounded-full bg-emerald-500/20 text-emerald-400 flex items-center justify-center mx-auto text-xl">
                  ✓
                </div>
                <h3 className="font-display text-xl font-bold text-white">Inquiry Received</h3>
                <p className="text-xs text-muted max-w-sm mx-auto leading-relaxed">
                  Thank you for your interest in partnering with PaymentExchange. Our institutional partnership team will review your application and respond within 24 hours.
                </p>
                <button
                  onClick={() => {
                    setModalOpen(false)
                    setInquirySent(false)
                  }}
                  className="mt-4 px-6 py-2 bg-gold text-ink text-xs font-semibold rounded-md hover:bg-gold/90 transition-colors"
                >
                  Close
                </button>
              </div>
            ) : (
              <form onSubmit={handleInquirySubmit} className="space-y-4">
                <div>
                  <span className="text-[10px] font-mono font-bold tracking-widest text-gold uppercase">Ecosystem Partners</span>
                  <h3 className="font-display text-xl font-bold text-white mt-0.5">Partner With PaymentExchange</h3>
                  <p className="text-xs text-muted mt-1 leading-relaxed">
                    Connect your liquidity engine, exchange routing protocol, or fintech infrastructure with our high-volume instant swap network.
                  </p>
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1">
                  <div>
                    <label className="text-xs font-medium text-paper/80 mb-1 block">Company / Exchange Name</label>
                    <input
                      required
                      value={inquiryForm.companyName}
                      onChange={(e) => setInquiryForm((f) => ({ ...f, companyName: e.target.value }))}
                      placeholder="e.g. AcmeSwap"
                      className="w-full bg-[#18232b] border border-[#263742] rounded-md px-3 py-2 text-xs text-white placeholder:text-muted focus:outline-none focus:border-gold"
                    />
                  </div>
                  <div>
                    <label className="text-xs font-medium text-paper/80 mb-1 block">Work Email</label>
                    <input
                      required
                      type="email"
                      value={inquiryForm.contactEmail}
                      onChange={(e) => setInquiryForm((f) => ({ ...f, contactEmail: e.target.value }))}
                      placeholder="partnerships@company.com"
                      className="w-full bg-[#18232b] border border-[#263742] rounded-md px-3 py-2 text-xs text-white placeholder:text-muted focus:outline-none focus:border-gold"
                    />
                  </div>
                </div>

                <div>
                  <label className="text-xs font-medium text-paper/80 mb-1 block">Telegram / Contact Handle (Optional)</label>
                  <input
                    value={inquiryForm.telegram}
                    onChange={(e) => setInquiryForm((f) => ({ ...f, telegram: e.target.value }))}
                    placeholder="@handle on Telegram / Signal"
                    className="w-full bg-[#18232b] border border-[#263742] rounded-md px-3 py-2 text-xs text-white placeholder:text-muted focus:outline-none focus:border-gold"
                  />
                </div>

                <div>
                  <label className="text-xs font-medium text-paper/80 mb-1 block">Partnership Proposal / Integration Details</label>
                  <textarea
                    rows={3}
                    required
                    value={inquiryForm.message}
                    onChange={(e) => setInquiryForm((f) => ({ ...f, message: e.target.value }))}
                    placeholder="Tell us about your supported pairs, liquidity volume, or API integration..."
                    className="w-full bg-[#18232b] border border-[#263742] rounded-md px-3 py-2 text-xs text-white placeholder:text-muted resize-none focus:outline-none focus:border-gold"
                  />
                </div>

                <div className="pt-2 flex items-center justify-between gap-3">
                  <span className="text-[11px] text-muted">
                    Direct inquiries: <a href="mailto:partners@paymentexchange.io" className="text-gold hover:underline">partners@paymentexchange.io</a>
                  </span>
                  <div className="flex gap-2">
                    <button
                      type="button"
                      onClick={() => setModalOpen(false)}
                      className="px-4 py-2 border border-[#263742] text-xs font-medium rounded-md hover:bg-[#18232b] text-paper/70 transition-colors"
                    >
                      Cancel
                    </button>
                    <button
                      type="submit"
                      className="px-5 py-2 bg-cyan-500 hover:bg-cyan-400 text-ink text-xs font-bold rounded-md transition-colors"
                    >
                      Submit Proposal
                    </button>
                  </div>
                </div>
              </form>
            )}
          </div>
        </div>
      )}
    </section>
  )
}

export default PartnerTicker
