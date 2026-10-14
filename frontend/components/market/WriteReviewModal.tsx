'use client'

import { useState } from 'react'
import { useAuthStore } from '@/lib/stores/authStore'
import { MarketApi } from '@/lib/api'

interface WriteReviewModalProps {
  providerIdentifier: string
  providerName: string
  isOpen: boolean
  onClose: () => void
  onSuccess?: () => void
}

export default function WriteReviewModal({
  providerIdentifier,
  providerName,
  isOpen,
  onClose,
  onSuccess,
}: WriteReviewModalProps) {
  const { user } = useAuthStore()
  const [rating, setRating] = useState(5)
  const [speedRating, setSpeedRating] = useState(5)
  const [rateAccuracyRating, setRateAccuracyRating] = useState(5)
  const [reliabilityRating, setReliabilityRating] = useState(5)
  const [title, setTitle] = useState('')
  const [reviewText, setReviewText] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState<string | null>(null)

  if (!isOpen) return null

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault()
    if (!user) {
      setError('Please log in to write a review.')
      return
    }
    if (!title.trim() || !reviewText.trim()) {
      setError('Please enter a review title and comment.')
      return
    }

    setSubmitting(true)
    setError(null)
    try {
      await MarketApi.submitReview(providerIdentifier, {
        rating,
        speed_rating: speedRating,
        rate_accuracy_rating: rateAccuracyRating,
        reliability_rating: reliabilityRating,
        title: title.trim(),
        review_text: reviewText.trim(),
      })
      onSuccess?.()
      onClose()
    } catch (err: any) {
      setError(err?.response?.data?.message || 'Failed to submit review.')
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-ink/70 backdrop-blur-sm">
      <div className="bg-white dark:bg-ink2 border border-paper2 dark:border-paper2/10 rounded-2xl w-full max-w-lg shadow-xl overflow-hidden animate-in fade-in zoom-in-95 duration-150">
        <div className="px-6 py-4 border-b border-paper2 dark:border-paper2/10 flex items-center justify-between">
          <div>
            <h3 className="font-display font-bold text-base text-ink dark:text-paper">
              Review {providerName}
            </h3>
            <p className="text-xs text-muted">Share your verified exchange experience</p>
          </div>
          <button
            onClick={onClose}
            className="text-muted hover:text-ink dark:hover:text-paper p-1"
          >
            ✕
          </button>
        </div>

        <form onSubmit={handleSubmit} className="p-6 space-y-4">
          {error && (
            <div className="p-3 bg-brick/10 border border-brick/30 text-brick rounded-lg text-xs">
              {error}
            </div>
          )}

          {/* Overall Rating */}
          <div>
            <label className="block text-xs font-medium text-muted mb-1">Overall Rating</label>
            <div className="flex items-center gap-2">
              {[1, 2, 3, 4, 5].map(star => (
                <button
                  key={star}
                  type="button"
                  onClick={() => setRating(star)}
                  className={`text-2xl transition-transform hover:scale-110 ${
                    star <= rating ? 'text-gold' : 'text-paper2 dark:text-muted/40'
                  }`}
                >
                  ★
                </button>
              ))}
              <span className="text-xs font-mono font-semibold ml-2 text-ink dark:text-paper">
                {rating} / 5
              </span>
            </div>
          </div>

          {/* Sub-scores */}
          <div className="grid grid-cols-3 gap-3 p-3 bg-paper/50 dark:bg-ink/40 rounded-xl text-xs">
            <div>
              <span className="block text-muted text-[11px] mb-1">Speed</span>
              <select
                value={speedRating}
                onChange={e => setSpeedRating(Number(e.target.value))}
                className="w-full bg-white dark:bg-ink2 border border-paper2 dark:border-paper2/20 rounded p-1 text-xs"
              >
                {[5, 4, 3, 2, 1].map(n => (
                  <option key={n} value={n}>
                    {n} Stars
                  </option>
                ))}
              </select>
            </div>
            <div>
              <span className="block text-muted text-[11px] mb-1">Rate Accuracy</span>
              <select
                value={rateAccuracyRating}
                onChange={e => setRateAccuracyRating(Number(e.target.value))}
                className="w-full bg-white dark:bg-ink2 border border-paper2 dark:border-paper2/20 rounded p-1 text-xs"
              >
                {[5, 4, 3, 2, 1].map(n => (
                  <option key={n} value={n}>
                    {n} Stars
                  </option>
                ))}
              </select>
            </div>
            <div>
              <span className="block text-muted text-[11px] mb-1">Reliability</span>
              <select
                value={reliabilityRating}
                onChange={e => setReliabilityRating(Number(e.target.value))}
                className="w-full bg-white dark:bg-ink2 border border-paper2 dark:border-paper2/20 rounded p-1 text-xs"
              >
                {[5, 4, 3, 2, 1].map(n => (
                  <option key={n} value={n}>
                    {n} Stars
                  </option>
                ))}
              </select>
            </div>
          </div>

          {/* Title */}
          <div>
            <label className="block text-xs font-medium text-muted mb-1">Review Headline</label>
            <input
              type="text"
              value={title}
              onChange={e => setTitle(e.target.value)}
              placeholder="e.g. Fast swap, settled in 12 mins with accurate rate"
              className="w-full px-3 py-2 bg-white dark:bg-ink border border-paper2 dark:border-paper2/20 rounded-lg text-xs text-ink dark:text-paper placeholder-muted focus:outline-none focus:ring-1 focus:ring-gold"
              required
            />
          </div>

          {/* Review Text */}
          <div>
            <label className="block text-xs font-medium text-muted mb-1">Your Feedback</label>
            <textarea
              rows={4}
              value={reviewText}
              onChange={e => setReviewText(e.target.value)}
              placeholder="Describe your execution speed, deposit confirmation, or AML/KYC experience..."
              className="w-full px-3 py-2 bg-white dark:bg-ink border border-paper2 dark:border-paper2/20 rounded-lg text-xs text-ink dark:text-paper placeholder-muted focus:outline-none focus:ring-1 focus:ring-gold resize-none"
              required
            />
          </div>

          <div className="flex items-center justify-end gap-3 pt-2">
            <button
              type="button"
              onClick={onClose}
              className="px-4 py-2 rounded-lg text-xs text-muted hover:text-ink dark:hover:text-paper font-medium"
            >
              Cancel
            </button>
            <button
              type="submit"
              disabled={submitting}
              className="px-5 py-2 rounded-lg text-xs font-semibold bg-gold text-ink hover:opacity-90 transition-opacity disabled:opacity-50"
            >
              {submitting ? 'Submitting...' : 'Post Review'}
            </button>
          </div>
        </form>
      </div>
    </div>
  )
}
