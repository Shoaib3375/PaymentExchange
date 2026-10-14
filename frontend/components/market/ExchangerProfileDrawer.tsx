'use client'

import { useState, useEffect } from 'react'
import Link from 'next/link'
import { useQuery } from '@tanstack/react-query'
import { MarketApi } from '@/lib/api'
import type { ProviderProfile, ProviderReview } from '@/lib/types'
import WriteReviewModal from './WriteReviewModal'

interface ExchangerProfileDrawerProps {
  identifier: string | null
  isOpen: boolean
  onClose: () => void
}

export default function ExchangerProfileDrawer({
  identifier,
  isOpen,
  onClose,
}: ExchangerProfileDrawerProps) {
  const [writeModalOpen, setWriteModalOpen] = useState(false)
  const [helpfulVotes, setHelpfulVotes] = useState<Record<number, number>>({})

  // Fetch full provider profile details
  const { data: profile, isLoading: profileLoading, refetch: refetchProfile } = useQuery<ProviderProfile>({
    queryKey: ['market-provider-profile', identifier],
    queryFn: () =>
      MarketApi.exchangerProfile(identifier!).then(r => r.data.data ?? r.data),
    enabled: Boolean(isOpen && identifier),
    staleTime: 60_000,
  })

  // Fetch provider user reviews
  const { data: reviewsData, refetch: refetchReviews } = useQuery<{
    data: ProviderReview[]
    meta: { total: number }
  }>({
    queryKey: ['market-provider-reviews', identifier],
    queryFn: () =>
      MarketApi.reviews(identifier!).then(r => r.data),
    enabled: Boolean(isOpen && identifier),
    staleTime: 60_000,
  })

  const reviews = reviewsData?.data ?? []

  const handleHelpfulVote = async (reviewId: number) => {
    try {
      const res = await MarketApi.voteHelpful(reviewId)
      setHelpfulVotes(prev => ({ ...prev, [reviewId]: res.data.helpful_votes }))
    } catch {
      // optimistic fallback
      setHelpfulVotes(prev => ({ ...prev, [reviewId]: (prev[reviewId] ?? 0) + 1 }))
    }
  }

  // Close on ESC key
  useEffect(() => {
    const handleKeyDown = (e: KeyboardEvent) => {
      if (e.key === 'Escape') onClose()
    }
    if (isOpen) {
      window.addEventListener('keydown', handleKeyDown)
    }
    return () => window.removeEventListener('keydown', handleKeyDown)
  }, [isOpen, onClose])

  if (!isOpen || !identifier) return null

  const ratings = profile?.ratings
  const dist = ratings?.distribution ?? { '5': 80, '4': 15, '3': 3, '2': 1, '1': 1 }
  const totalReviews = ratings?.total_reviews ?? 100

  return (
    <>
      <div className="fixed inset-0 z-50 overflow-hidden">
        {/* Backdrop */}
        <div
          className="absolute inset-0 bg-ink/60 backdrop-blur-sm transition-opacity"
          onClick={onClose}
        />

        <div className="fixed inset-y-0 right-0 max-w-full flex pl-10">
          <div className="w-screen max-w-2xl bg-paper dark:bg-ink text-ink dark:text-paper shadow-2xl flex flex-col overflow-y-auto">
            {/* Header */}
            <div className="sticky top-0 z-10 bg-white/95 dark:bg-ink2/95 backdrop-blur border-b border-paper2 dark:border-paper2/10 px-6 py-4 flex items-center justify-between">
              <div className="flex items-center gap-3">
                {profile?.logo_url ? (
                  <img
                    src={profile.logo_url}
                    alt=""
                    className="w-10 h-10 rounded-full object-contain p-1 bg-white border border-paper2 dark:border-paper2/10 shadow-sm"
                  />
                ) : (
                  <div className="w-10 h-10 rounded-full bg-gold/10 text-gold border border-gold/20 flex items-center justify-center font-bold font-mono">
                    {profile?.name?.slice(0, 2) ?? 'EX'}
                  </div>
                )}
                <div>
                  <div className="flex items-center gap-2">
                    <h2 className="font-display font-bold text-lg">{profile?.name ?? identifier}</h2>
                    <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-emerald/10 text-emerald border border-emerald/20 uppercase tracking-wider">
                      {profile?.status ?? 'Active Partner'}
                    </span>
                  </div>
                  <p className="text-xs text-muted">
                    {profile?.jurisdiction} · Founded {profile?.founded_year}
                  </p>
                </div>
              </div>

              <div className="flex items-center gap-3">
                <Link
                  href={`/exchange?provider=${encodeURIComponent(identifier)}`}
                  className="hidden sm:inline-flex items-center px-4 py-2 rounded-xl text-xs font-semibold bg-gold text-ink hover:opacity-90 transition-opacity shadow-sm"
                >
                  Swap with {profile?.name ?? 'Provider'}
                </Link>
                <button
                  onClick={onClose}
                  className="p-2 rounded-lg text-muted hover:text-ink dark:hover:text-paper hover:bg-paper2 dark:hover:bg-ink2 transition-colors"
                >
                  ✕
                </button>
              </div>
            </div>

            {/* Content body */}
            <div className="p-6 space-y-6 flex-1">
              {profileLoading ? (
                <div className="space-y-4 animate-pulse">
                  <div className="h-28 bg-white dark:bg-ink2 rounded-2xl" />
                  <div className="h-44 bg-white dark:bg-ink2 rounded-2xl" />
                  <div className="h-64 bg-white dark:bg-ink2 rounded-2xl" />
                </div>
              ) : (
                <>
                  {/* ── 1. SPEED & AVERAGE TIME BREAKDOWN ────────────────────── */}
                  <div className="bg-white dark:bg-ink2/60 border border-paper2 dark:border-paper2/10 rounded-2xl p-5 shadow-sm space-y-4">
                    <div className="flex items-center justify-between">
                      <h3 className="font-display font-semibold text-sm flex items-center gap-2">
                        <span className="w-2 h-2 rounded-full bg-emerald" />
                        Speed & Processing Performance
                      </h3>
                      <span className="text-xs font-mono font-bold text-emerald bg-emerald/10 px-2.5 py-0.5 rounded-full border border-emerald/20">
                        {profile?.speed?.on_time_success_rate ?? 99.4}% on-time SLA
                      </span>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                      <div className="p-3 bg-paper/50 dark:bg-ink/40 rounded-xl border border-paper2/50 dark:border-paper2/5">
                        <p className="text-[11px] text-muted">Average Swap Time</p>
                        <p className="text-lg font-bold font-mono text-ink dark:text-paper mt-0.5">
                          ~{profile?.speed?.avg_time_minutes ?? 15} min
                        </p>
                        <p className="text-[10px] text-muted mt-1">Total end-to-end</p>
                      </div>

                      <div className="p-3 bg-paper/50 dark:bg-ink/40 rounded-xl border border-paper2/50 dark:border-paper2/5">
                        <p className="text-[11px] text-muted">Deposit Detection</p>
                        <p className="text-lg font-bold font-mono text-ink dark:text-paper mt-0.5">
                          ~{profile?.speed?.deposit_detection_minutes ?? 4} min
                        </p>
                        <p className="text-[10px] text-muted mt-1">Mempool confirmation</p>
                      </div>

                      <div className="p-3 bg-paper/50 dark:bg-ink/40 rounded-xl border border-paper2/50 dark:border-paper2/5">
                        <p className="text-[11px] text-muted">Payout Dispatch</p>
                        <p className="text-lg font-bold font-mono text-ink dark:text-paper mt-0.5">
                          ~{profile?.speed?.payout_dispatch_minutes ?? 2.5} min
                        </p>
                        <p className="text-[10px] text-muted mt-1">Instant on-chain settlement</p>
                      </div>
                    </div>
                  </div>

                  {/* ── 2. AML / KYC CHECK POLICY ───────────────────────────── */}
                  <div className="bg-white dark:bg-ink2/60 border border-paper2 dark:border-paper2/10 rounded-2xl p-5 shadow-sm space-y-3">
                    <div className="flex items-center justify-between">
                      <h3 className="font-display font-semibold text-sm flex items-center gap-2">
                        <svg className="w-4 h-4 text-gold" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                          <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z" />
                        </svg>
                        AML / KYC Check Policy
                      </h3>
                      <span className="text-xs font-semibold text-gold bg-gold/10 px-2.5 py-0.5 rounded-full border border-gold/20">
                        {profile?.aml_kyc?.policy_type ?? 'Automated Risk-Based'}
                      </span>
                    </div>

                    <div className="p-3.5 bg-paper/50 dark:bg-ink/40 rounded-xl border border-paper2/50 dark:border-paper2/5 text-xs space-y-2">
                      <div className="flex items-center gap-2 text-ink dark:text-paper font-semibold">
                        <span>🛡️ No-KYC Limit:</span>
                        <span className="text-emerald font-mono">
                          Up to ${profile?.aml_kyc?.no_kyc_threshold_usd?.toLocaleString() ?? '2,000'} equivalent
                        </span>
                      </div>
                      <p className="text-muted leading-relaxed">
                        {profile?.aml_kyc?.summary}
                      </p>
                    </div>

                    {/* Trigger Rules & Requirements */}
                    <div className="space-y-2 text-xs">
                      <p className="font-semibold text-ink dark:text-paper text-[11px] uppercase tracking-wider text-muted">
                        When KYC is triggered:
                      </p>
                      <ul className="space-y-1.5 text-muted pl-1">
                        {profile?.aml_kyc?.triggers?.map((trig, idx) => (
                          <li key={idx} className="flex items-start gap-2">
                            <span className="text-gold">•</span>
                            <span>{trig}</span>
                          </li>
                        ))}
                      </ul>

                      <div className="pt-2">
                        <p className="font-semibold text-ink dark:text-paper text-[11px] uppercase tracking-wider text-muted mb-1.5">
                          Restricted Jurisdictions:
                        </p>
                        <div className="flex flex-wrap gap-1.5">
                          {profile?.aml_kyc?.restricted_countries?.map(country => (
                            <span
                              key={country}
                              className="px-2 py-0.5 rounded bg-paper2/60 dark:bg-ink text-[10px] font-mono font-medium text-muted"
                            >
                              {country}
                            </span>
                          ))}
                        </div>
                      </div>
                    </div>
                  </div>

                  {/* ── 3. PLATFORM USER REVIEWS & RATINGS ───────────────────── */}
                  <div className="bg-white dark:bg-ink2/60 border border-paper2 dark:border-paper2/10 rounded-2xl p-5 shadow-sm space-y-5">
                    <div className="flex items-center justify-between">
                      <div>
                        <h3 className="font-display font-semibold text-sm flex items-center gap-2">
                          <span className="text-gold">★</span>
                          PaymentExchange User Reviews
                        </h3>
                        <p className="text-xs text-muted">
                          Feedback verified from real completed swaps on PaymentExchange
                        </p>
                      </div>
                      <button
                        onClick={() => setWriteModalOpen(true)}
                        className="px-3.5 py-1.5 rounded-xl text-xs font-semibold bg-ink dark:bg-paper text-white dark:text-ink hover:opacity-90 transition-opacity"
                      >
                        Write a Review
                      </button>
                    </div>

                    {/* Score summary block */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 p-4 bg-paper/50 dark:bg-ink/40 rounded-xl border border-paper2/50 dark:border-paper2/5">
                      {/* Left: Overall score & sub-scores */}
                      <div className="space-y-2">
                        <div className="flex items-baseline gap-2">
                          <span className="text-3xl font-bold font-mono text-ink dark:text-paper">
                            {ratings?.overall ?? 4.8}
                          </span>
                          <span className="text-xs text-muted font-sans">out of 5.0</span>
                        </div>
                        <div className="flex text-gold text-sm tracking-wide">
                          {'★'.repeat(Math.round(ratings?.overall ?? 5))}
                          {'☆'.repeat(5 - Math.round(ratings?.overall ?? 5))}
                        </div>
                        <p className="text-xs text-muted">
                          Based on {ratings?.total_reviews ?? 142} orders
                        </p>

                        <div className="pt-2 space-y-1 text-xs">
                          <div className="flex justify-between text-muted text-[11px]">
                            <span>Speed</span>
                            <span className="font-mono font-semibold text-ink dark:text-paper">
                              {ratings?.sub_scores?.speed ?? 4.9} / 5
                            </span>
                          </div>
                          <div className="flex justify-between text-muted text-[11px]">
                            <span>Rate Accuracy</span>
                            <span className="font-mono font-semibold text-ink dark:text-paper">
                              {ratings?.sub_scores?.rate_accuracy ?? 4.8} / 5
                            </span>
                          </div>
                          <div className="flex justify-between text-muted text-[11px]">
                            <span>Reliability</span>
                            <span className="font-mono font-semibold text-ink dark:text-paper">
                              {ratings?.sub_scores?.reliability ?? 4.7} / 5
                            </span>
                          </div>
                        </div>
                      </div>

                      {/* Right: Star distribution bars */}
                      <div className="space-y-1.5 justify-center flex flex-col text-xs">
                        {['5', '4', '3', '2', '1'].map(star => {
                          const count = dist[star] ?? 0
                          const pct = totalReviews > 0 ? Math.round((count / totalReviews) * 100) : 0
                          return (
                            <div key={star} className="flex items-center gap-2 text-[11px] text-muted">
                              <span className="w-3 font-mono">{star}★</span>
                              <div className="flex-1 h-2 bg-paper2 dark:bg-ink rounded-full overflow-hidden">
                                <div
                                  className="h-full bg-gold rounded-full"
                                  style={{ width: `${pct}%` }}
                                />
                              </div>
                              <span className="w-7 text-right font-mono">{pct}%</span>
                            </div>
                          )
                        })}
                      </div>
                    </div>

                    {/* Reviews List Feed */}
                    <div className="space-y-3 pt-2">
                      <h4 className="text-xs font-semibold text-muted uppercase tracking-wider">
                        Recent Verified Reviews ({reviews.length})
                      </h4>

                      {reviews.length === 0 ? (
                        <p className="text-xs text-muted text-center py-6">
                          No reviews yet for this provider. Be the first to share your swap experience!
                        </p>
                      ) : (
                        reviews.map(rev => {
                          const currentVotes = helpfulVotes[rev.id] ?? rev.helpful_votes
                          return (
                            <div
                              key={rev.id}
                              className="p-4 rounded-xl border border-paper2 dark:border-paper2/10 bg-white dark:bg-ink space-y-2 text-xs"
                            >
                              <div className="flex items-center justify-between">
                                <div className="flex items-center gap-2">
                                  <div className="w-6 h-6 rounded-full bg-gold/10 text-gold flex items-center justify-center font-bold text-[10px]">
                                    {rev.user_name.slice(0, 1)}
                                  </div>
                                  <span className="font-semibold text-ink dark:text-paper">
                                    {rev.user_name}
                                  </span>
                                  {rev.is_verified_swap && (
                                    <span className="inline-flex items-center gap-1 text-[10px] font-semibold text-emerald bg-emerald/10 border border-emerald/20 px-2 py-0.5 rounded-full">
                                      ✓ Verified Swap {rev.swap_pair ? `(${rev.swap_pair})` : ''}
                                    </span>
                                  )}
                                </div>
                                <span className="text-[11px] text-muted">
                                  {new Date(rev.created_at).toLocaleDateString()}
                                </span>
                              </div>

                              <div className="flex items-center gap-1 text-gold text-xs">
                                {'★'.repeat(rev.rating)}
                                {'☆'.repeat(5 - rev.rating)}
                                <span className="font-bold text-ink dark:text-paper ml-1 text-xs">
                                  {rev.title}
                                </span>
                              </div>

                              <p className="text-muted leading-relaxed text-xs">
                                {rev.review_text}
                              </p>

                              <div className="pt-2 flex items-center justify-between text-[11px] text-muted border-t border-paper2/50 dark:border-paper2/5">
                                <span>Was this review helpful?</span>
                                <button
                                  onClick={() => handleHelpfulVote(rev.id)}
                                  className="inline-flex items-center gap-1 px-2.5 py-1 rounded bg-paper/50 dark:bg-ink2 hover:bg-paper2 transition-colors font-medium text-ink dark:text-paper"
                                >
                                  👍 Yes ({currentVotes})
                                </button>
                              </div>
                            </div>
                          )
                        })
                      )}
                    </div>
                  </div>
                </>
              )}
            </div>

            {/* Bottom CTA sticky */}
            <div className="sticky bottom-0 bg-white dark:bg-ink2 border-t border-paper2 dark:border-paper2/10 p-4">
              <Link
                href={`/exchange?provider=${encodeURIComponent(identifier)}`}
                className="w-full inline-flex items-center justify-center py-3 rounded-xl font-semibold bg-gold text-ink text-sm hover:opacity-90 transition-opacity shadow"
              >
                Exchange Now with {profile?.name ?? 'this Provider'}
              </Link>
            </div>
          </div>
        </div>
      </div>

      {/* Review Authoring Modal */}
      <WriteReviewModal
        isOpen={writeModalOpen}
        providerIdentifier={identifier}
        providerName={profile?.name ?? identifier}
        onClose={() => setWriteModalOpen(false)}
        onSuccess={() => {
          refetchReviews()
          refetchProfile()
        }}
      />
    </>
  )
}
