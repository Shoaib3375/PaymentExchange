/**
 * All customer-facing Private Send copy lives here so one test can scan it.
 * Rule: no claim of anonymity. The product reduces on-chain linkability. It does not make anyone untraceable.
 * The only sentence that may contain the stem "anonym" is PRIVACY_NOTICE (it denies the claim).
 */
export const PRIVACY_NOTICE = 'Private routing reduces on-chain linkability. It does not guarantee anonymity.'

export const PAGE_TITLE = 'Send privately'
export const PAGE_INTRO =
  'Send crypto to another address through a private transfer. The recipient receives the exact amount you choose. You see the full fee before you confirm.'

export const UNAVAILABLE = 'Private send is not available right now.'
export const GUESTS_DISABLED = 'Sign in to use private send.'

export const CREATE_UNKNOWN_TITLE = 'We could not confirm your transfer'
export const CREATE_UNKNOWN_BODY = 'We could not confirm the transfer. Do not send funds. Support will contact you.'

export const PROVIDER_REVIEW_BODY = 'Provider verification is in progress. Contact support if this takes long.'

export const SEND_EXACT = 'Send exactly this amount, on this network only. Funds sent on another network can be lost.'
export const REGION_ADVISORY = 'Region checks are advisory. Availability can change.'

export const STATE_LABELS: Record<string, string> = {
  create_requested: 'Creating your transfer',
  create_unknown: 'Not confirmed',
  create_failed: 'Could not be created',
  awaiting_deposit: 'Waiting for your deposit',
  expired: 'Deposit window ended',
  deposit_detected: 'Deposit detected',
  processing: 'Processing',
  provider_review: 'Provider review',
  payout_pending: 'Payout in progress',
  completed: 'Completed',
  failed: 'Did not complete',
  refund_pending: 'Refund pending',
  refunded: 'Refunded',
  abandoned: 'Closed',
}

export const STATE_MESSAGES: Record<string, string> = {
  create_requested: 'We are creating your transfer. Do not send funds yet.',
  create_unknown: CREATE_UNKNOWN_BODY,
  create_failed: 'The provider could not create this transfer. No deposit address was issued. Request a new quote.',
  awaiting_deposit: 'Send the deposit below. We check for it automatically.',
  expired: 'The deposit window has ended. Do not send funds to this address.',
  deposit_detected: 'Your deposit was seen. The transfer is being prepared.',
  processing: 'The transfer is being processed.',
  provider_review: PROVIDER_REVIEW_BODY,
  payout_pending: 'The payout to the recipient is in progress.',
  completed: 'The recipient has been paid.',
  failed: 'The transfer did not complete. A refund may follow. Contact support if you need help.',
  refund_pending: 'A refund is being prepared.',
  refunded: 'The deposit was refunded.',
  abandoned: 'This transfer was closed. Do not send funds to this address.',
}

export const FEE_WARNING = 'The fee for this amount is higher than usual. Check it before you continue.'
export const FEE_BLOCKED = 'The fee for this amount is too high, so we cannot offer it. Try a larger amount.'
export const FEE_ACK_LABEL = 'I have seen the fee and accept it'
export const TERMS_LABEL = 'I understand this transfer cannot be reversed once the payout is made, and that it is subject to compliance screening and review.'

export const PAGE_SUBTITLE = 'Choose how much the recipient gets. We show what you need to send before you confirm.'
export const COMPLIANCE_NOTE = 'Transfers are subject to compliance screening and review.'
export const SAME_ASSET_NOTE = 'The recipient receives the same asset on the same network.'
export const LABEL_RECIPIENT_GETS = 'Recipient gets'
export const LABEL_YOU_SEND = 'You need to send'
export const LABEL_PAYIN = 'Deposit address (pay-in)'
export const LABEL_RECIPIENT = 'Recipient'
export const HOW_IT_WORKS: ReadonlyArray<readonly [string, string]> = [
  ['Choose asset and amount', 'Pick the asset and enter what the recipient should get.'],
  ['Enter recipient address', 'Paste the address on the same network.'],
  ['Confirm and send', 'Send the shown amount to the deposit address we give you.'],
]
export const QUOTE_EXPIRED_NOTE = 'This quote has expired. Refresh it to see the current amount.'
export const PROVIDER_DOWN = 'The routing provider is not responding. Try again in a few minutes.'
export const STALE_STATUS = 'Status may be out of date. We keep trying to refresh it.'
export const PAUSED = 'Private send is paused. Try again later.'
export const NOT_FOUND_TRANSFER = 'We could not find this transfer. If you opened it without signing in, use the browser where you created it.'
export const TRANSFER_UNAVAILABLE = 'Transfer status is temporarily unavailable. Try again in a few minutes.'
