import { render, screen, fireEvent } from '@testing-library/react'
import { GuestManualReviewNotice } from '@/components/shared/GuestManualReviewNotice'
import {
  GUEST_MANUAL_REVIEW_MESSAGES,
  GUEST_MANUAL_REVIEW_FALLBACK_MESSAGE,
  guestManualReviewMessage,
  isGuestManualReview,
} from '@/lib/guestManualReview'

const ORDER_ID = '7d6a2f0e-1b0c-4d57-9a43-5f4a1c2b3e10'

describe('GuestManualReviewNotice', () => {
  it('shows the pending-verification message, the full order reference and says not to send funds', () => {
    render(<GuestManualReviewNotice orderId={ORDER_ID} messageKey="guest_order.manual_review.provider_unavailable" />)
    expect(screen.getByText('Pending verification')).toBeInTheDocument()
    expect(screen.getByText(GUEST_MANUAL_REVIEW_MESSAGES['guest_order.manual_review.provider_unavailable'])).toBeInTheDocument()
    expect(screen.getByText(/Do not send any funds/i)).toBeInTheDocument()
    expect(screen.getByTestId('guest-manual-review-reference')).toHaveTextContent(ORDER_ID)
  })

  it('has no deposit address, copy box, amount-to-send or deposit call to action', () => {
    const { container } = render(<GuestManualReviewNotice orderId={ORDER_ID} messageKey="guest_order.manual_review.no_deposit_address" onCancel={() => {}} />)
    const text = container.textContent ?? ''
    expect(text).not.toMatch(/deposit address:/i)
    expect(text).not.toMatch(/send exactly/i)
    expect(text).not.toMatch(/amount to send/i)
    expect(text).not.toMatch(/copy/i)
    expect(screen.queryByRole('button', { name: /deposit|send|pay/i })).toBeNull()
  })

  it('offers the existing cancel action and calls it', () => {
    const onCancel = jest.fn()
    render(<GuestManualReviewNotice orderId={ORDER_ID} onCancel={onCancel} />)
    fireEvent.click(screen.getByRole('button', { name: 'Cancel this order' }))
    expect(onCancel).toHaveBeenCalledTimes(1)
  })

  it('disables cancel while cancelling', () => {
    render(<GuestManualReviewNotice orderId={ORDER_ID} onCancel={() => {}} cancelling />)
    expect(screen.getByRole('button', { name: 'Cancelling…' })).toBeDisabled()
  })

  it('falls back to a safe message for an unknown message key', () => {
    expect(guestManualReviewMessage('guest_order.manual_review.something_new')).toBe(GUEST_MANUAL_REVIEW_FALLBACK_MESSAGE)
    expect(guestManualReviewMessage(null)).toBe(GUEST_MANUAL_REVIEW_FALLBACK_MESSAGE)
  })

  it('has a message for every backend reason key', () => {
    for (const key of [
      'guest_order.manual_review.no_deposit_address',
      'guest_order.manual_review.provider_verification_required',
      'guest_order.manual_review.provider_unavailable',
    ]) {
      expect(GUEST_MANUAL_REVIEW_MESSAGES[key]).toBeTruthy()
    }
  })
})

describe('isGuestManualReview', () => {
  it('is false when the field is absent (flag off) or false, true only when the API says true', () => {
    expect(isGuestManualReview(undefined)).toBe(false)
    expect(isGuestManualReview(null)).toBe(false)
    expect(isGuestManualReview({})).toBe(false)
    expect(isGuestManualReview({ manual_review: false })).toBe(false)
    expect(isGuestManualReview({ manual_review: true })).toBe(true)
  })
})
