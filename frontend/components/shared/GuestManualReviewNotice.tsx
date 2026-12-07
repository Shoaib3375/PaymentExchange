'use client'

import {
  GUEST_MANUAL_REVIEW_DO_NOT_SEND,
  GUEST_MANUAL_REVIEW_REFERENCE_LABEL,
  GUEST_MANUAL_REVIEW_SUPPORT_HINT,
  GUEST_MANUAL_REVIEW_TITLE,
  guestManualReviewMessage,
} from '@/lib/guestManualReview'

/**
 * Shown instead of deposit instructions when a guest order is in manual review.
 * It never renders an address, an amount-to-send box or any deposit call to action.
 */
export function GuestManualReviewNotice({
  orderId, messageKey, onCancel, cancelling,
}: {
  orderId: string
  messageKey?: string | null
  onCancel?: () => void
  cancelling?: boolean
}) {
  return (
    <div role="status" data-testid="guest-manual-review"
      style={{ margin: '6px', padding: 16, background: 'var(--sd-gold-soft)', border: '1px solid rgba(232,184,48,.3)', borderRadius: 14 }}>
      <p style={{ margin: '0 0 6px', fontSize: 15, fontWeight: 800, color: 'var(--sd-gold)' }}>{GUEST_MANUAL_REVIEW_TITLE}</p>
      <p style={{ margin: '0 0 10px', fontSize: 13.5, color: 'var(--sd-text)', lineHeight: 1.45 }}>{guestManualReviewMessage(messageKey)}</p>
      <p style={{ margin: '0 0 12px', fontSize: 14, fontWeight: 700, color: 'var(--sd-err)' }}>{GUEST_MANUAL_REVIEW_DO_NOT_SEND}</p>
      <p style={{ margin: '0 0 4px', fontSize: 11, color: 'var(--sd-faint)' }}>{GUEST_MANUAL_REVIEW_REFERENCE_LABEL}</p>
      <p data-testid="guest-manual-review-reference"
        style={{ margin: '0 0 10px', fontFamily: 'monospace', fontWeight: 700, color: 'var(--sd-text)', fontSize: 13, overflowWrap: 'anywhere' }}>{orderId}</p>
      <p style={{ margin: 0, fontSize: 12.5, color: 'var(--sd-muted)', lineHeight: 1.4 }}>{GUEST_MANUAL_REVIEW_SUPPORT_HINT}</p>
      {onCancel && (
        <button type="button" onClick={onCancel} disabled={cancelling}
          style={{ width: '100%', marginTop: 12, padding: '11px 0', borderRadius: 14, border: '1px solid rgba(255,123,114,.35)', background: 'transparent', color: 'var(--sd-err)', fontSize: 14, fontWeight: 700, cursor: cancelling ? 'not-allowed' : 'pointer' }}>
          {cancelling ? 'Cancelling…' : 'Cancel this order'}
        </button>
      )}
    </div>
  )
}
