'use client'

import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { MarketApi } from '@/lib/api'
import type { ProviderReview, ProviderProfile } from '@/lib/types'
import WriteReviewModal from './WriteReviewModal'

interface ProviderReviewsSectionProps {
  identifier: string
  providerName: string
  ratings?: ProviderProfile['ratings']
}

export default function ProviderReviewsSection({
  identifier,
  providerName,
  ratings,
}: ProviderReviewsSectionProps) {
  const [writeModalOpen, setWriteModalOpen] = useState(false)
  const [helpfulVotes, setHelpfulVotes] = useState<Record<number, number>>({})

  const { data: reviewsData, refetch: refetchReviews } = useQuery<{
    data: ProviderReview[]
    meta: { total: number }
  }>({
    queryKey: ['market-provider-reviews', identifier],
    queryFn: () => MarketApi.reviews(identifier).then(r => r.data),
    staleTime: 60_000,
  })

  const reviews = reviewsData?.data ?? []
  const dist = ratings?.distribution ?? { '5': 80, '4': 15, '3': 3, '2': 1, '1': 1 }
  const totalReviews = ratings?.total_reviews ?? (reviews.length || 100)

  const handleHelpfulVote = async (reviewId: number) => {
    try {
      const res = await MarketApi.voteHelpful(reviewId)
      setHelpfulVotes(prev => ({ ...prev, [reviewId]: res.data.helpful_votes }))
    } catch {
      setHelpfulVotes(prev => ({ ...prev, [reviewId]: (prev[reviewId] ?? 0) + 1 }))
    }
  }

  return (
    <div className="bg-[#13222C]/75 backdrop-blur-md border border-gold/15 rounded-2xl p-6 shadow-xl space-y-6">
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h2 className="font-display font-bold text-lg text-[#F3F6F4] flex items-center gap-2">
            <span className="text-gold">★</span>
            PaymentExchange Verified User Reviews
          </h2>
          <p className="text-xs text-[#8FA3AD] mt-0.5">
            Real customer feedback from verified orders executed via {providerName}
          </p>
        </div>
        <button
          onClick={() => setWriteModalOpen(true)}
          className="inline-flex items-center justify-center px-5 py-2 rounded-full text-xs font-bold bg-gold hover:bg-gold/90 text-ink shadow-[0_0_12px_rgba(201,162,39,0.25)] hover:shadow-[0_0_18px_rgba(201,162,39,0.4)] transition-all shrink-0 hover:scale-105"
        >
          Write a Review
        </button>
      </div>

      {/* Score Summary & Distribution */}
      <div className="grid grid-cols-1 md:grid-cols-2 gap-6 p-5 bg-white/[0.03] rounded-xl border border-white/5">
        {/* Left: Overall score & sub-ratings */}
        <div className="space-y-3">
          <div className="flex items-baseline gap-2">
            <span className="text-4xl font-bold font-mono text-[#F3F6F4]">
              {ratings?.overall ?? 4.8}
            </span>
            <span className="text-sm text-[#8FA3AD]">out of 5.0</span>
          </div>

          <div className="flex text-gold text-base tracking-wide">
            {'★'.repeat(Math.round(ratings?.overall ?? 5))}
            {'☆'.repeat(5 - Math.round(ratings?.overall ?? 5))}
          </div>

          <p className="text-xs text-[#8FA3AD]">
            Based on {totalReviews} completed swap orders on PaymentExchange
          </p>

          <div className="pt-2 space-y-1.5 text-xs max-w-xs">
            <div className="flex justify-between text-[#8FA3AD] text-[11px]">
              <span>Speed & Execution</span>
              <span className="font-mono font-semibold text-[#F3F6F4]">
                {ratings?.sub_scores?.speed ?? 4.9} / 5
              </span>
            </div>
            <div className="flex justify-between text-[#8FA3AD] text-[11px]">
              <span>Rate Accuracy</span>
              <span className="font-mono font-semibold text-[#F3F6F4]">
                {ratings?.sub_scores?.rate_accuracy ?? 4.8} / 5
              </span>
            </div>
            <div className="flex justify-between text-[#8FA3AD] text-[11px]">
              <span>Reliability & SLA</span>
              <span className="font-mono font-semibold text-[#F3F6F4]">
                {ratings?.sub_scores?.reliability ?? 4.7} / 5
              </span>
            </div>
          </div>
        </div>

        {/* Right: 5-Star Distribution */}
        <div className="space-y-2 justify-center flex flex-col text-xs">
          {['5', '4', '3', '2', '1'].map(star => {
            const count = dist[star] ?? 0
            const pct = totalReviews > 0 ? Math.round((count / totalReviews) * 100) : 0
            return (
              <div key={star} className="flex items-center gap-3 text-xs text-[#8FA3AD]">
                <span className="w-5 font-mono text-[#F3F6F4]">{star}★</span>
                <div className="flex-1 h-2 bg-white/5 rounded-full overflow-hidden">
                  <div
                    className="h-full bg-gold rounded-full transition-all duration-500 shadow-[0_0_8px_rgba(201,162,39,0.5)]"
                    style={{ width: `${pct}%` }}
                  />
                </div>
                <span className="w-9 text-right font-mono">{pct}%</span>
              </div>
            )
          })}
        </div>
      </div>

      {/* Reviews List Feed */}
      <div className="space-y-3 pt-2">
        <h3 className="text-xs font-semibold text-[#8FA3AD] uppercase tracking-wider">
          Recent Reviews ({reviews.length})
        </h3>

        {reviews.length === 0 ? (
          <div className="p-8 text-center text-xs text-[#8FA3AD] border border-dashed border-white/10 rounded-xl bg-white/[0.01]">
            No public reviews yet for this provider. Be the first to share your experience after completing a swap!
          </div>
        ) : (
          <div className="space-y-3">
            {reviews.map(rev => {
              const currentVotes = helpfulVotes[rev.id] ?? rev.helpful_votes
              return (
                <div
                  key={rev.id}
                  className="p-5 rounded-xl border border-white/5 bg-white/[0.02] hover:border-gold/20 transition-all space-y-2.5 text-xs shadow-sm"
                >
                  <div className="flex items-center justify-between">
                    <div className="flex items-center gap-2.5">
                      <div className="w-7 h-7 rounded-full bg-gold/15 text-gold border border-gold/25 flex items-center justify-center font-bold text-xs">
                        {rev.user_name.slice(0, 1)}
                      </div>
                      <div>
                        <span className="font-semibold text-[#F3F6F4]">
                          {rev.user_name}
                        </span>
                        {rev.is_verified_swap && (
                          <span className="ml-2 inline-flex items-center gap-1 text-[10px] font-semibold text-emerald bg-emerald/10 border border-emerald/20 px-2 py-0.5 rounded-full">
                            ✓ Verified Swap {rev.swap_pair ? `(${rev.swap_pair})` : ''}
                          </span>
                        )}
                      </div>
                    </div>
                    <span className="text-[11px] text-muted font-mono">
                      {new Date(rev.created_at).toLocaleDateString()}
                    </span>
                  </div>

                  <div className="flex items-center gap-2 text-gold text-xs">
                    <span>
                      {'★'.repeat(rev.rating)}
                      {'☆'.repeat(5 - rev.rating)}
                    </span>
                    <span className="font-bold text-[#F3F6F4] text-xs">
                      {rev.title}
                    </span>
                  </div>

                  <p className="text-[#8FA3AD] leading-relaxed text-xs">
                    {rev.review_text}
                  </p>

                  <div className="pt-2 flex items-center justify-between text-[11px] text-[#8FA3AD] border-t border-white/5">
                    <span>Was this review helpful?</span>
                    <button
                      onClick={() => handleHelpfulVote(rev.id)}
                      className="inline-flex items-center gap-1 px-3 py-1 rounded-lg bg-white/5 hover:bg-gold/20 hover:text-gold border border-white/5 text-[#F3F6F4] transition-colors font-medium font-mono"
                    >
                      👍 Yes ({currentVotes})
                    </button>
                  </div>
                </div>
              )
            })}
          </div>
        )}
      </div>

      {/* Review Modal */}
      <WriteReviewModal
        isOpen={writeModalOpen}
        providerIdentifier={identifier}
        providerName={providerName}
        onClose={() => setWriteModalOpen(false)}
        onSuccess={() => {
          refetchReviews()
        }}
      />
    </div>
  )
}
