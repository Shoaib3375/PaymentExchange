import type { Order } from '@/lib/types'

/**
 * Guest manual-review (pending verification) strings, keyed by the stable
 * `manual_review_message_key` returned by the API (only present when the backend flag
 * fintech.guest.manual_review.enabled is on). No i18n framework exists in this app, so the
 * wording lives here, one place, for later translation.
 */
export const GUEST_MANUAL_REVIEW_TITLE = 'Pending verification'
export const GUEST_MANUAL_REVIEW_DO_NOT_SEND = 'Do not send any funds for this order.'
export const GUEST_MANUAL_REVIEW_REFERENCE_LABEL = 'Order reference'
export const GUEST_MANUAL_REVIEW_SUPPORT_HINT =
  'Keep this reference. If you need help, contact support and quote it. Nothing is charged until a deposit address is issued.'

export const GUEST_MANUAL_REVIEW_MESSAGES: Record<string, string> = {
  'guest_order.manual_review.no_deposit_address':
    'We could not issue a deposit address for this order yet. It is waiting for a manual check.',
  'guest_order.manual_review.provider_verification_required':
    'The exchange provider needs to verify this order before it can issue a deposit address.',
  'guest_order.manual_review.provider_unavailable':
    'The exchange provider is not available for this order right now, so no deposit address was issued.',
}

export const GUEST_MANUAL_REVIEW_FALLBACK_MESSAGE =
  GUEST_MANUAL_REVIEW_MESSAGES['guest_order.manual_review.no_deposit_address']

export function guestManualReviewMessage(key?: string | null): string {
  return (key && GUEST_MANUAL_REVIEW_MESSAGES[key]) || GUEST_MANUAL_REVIEW_FALLBACK_MESSAGE
}

/** True only when the API says so; absent field (flag off) is always false. */
export function isGuestManualReview(order: Pick<Order, 'manual_review'> | null | undefined): boolean {
  return order?.manual_review === true
}
