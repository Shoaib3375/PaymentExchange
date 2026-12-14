import { apiError, apiStatus } from './api'

/** Customer-safe text per stable API error code. Never shows server text that could echo an address. */
const MESSAGES: Record<string, string> = {
  PRIVATE_SEND_DISABLED: 'Private send is paused. Try again later.',
  PRIVATE_SEND_UNAVAILABLE: 'Private send is not available right now.',
  PRIVATE_SEND_PROVIDER_UNAVAILABLE: 'The provider is not available. Try again in a few minutes.',
  PRIVATE_SEND_GUESTS_DISABLED: 'Sign in to use private send.',
  JURISDICTION_BLOCKED: 'Private send is not available in your region.',
  PRIVATE_SEND_COMPLIANCE_HOLD: 'This transfer cannot be processed right now.',
  PRIVATE_SEND_ASSET_UNSUPPORTED: 'This asset is not available for private send.',
  PRIVATE_SEND_AMOUNT_TOO_SMALL: 'The amount is below the minimum for this asset.',
  PRIVATE_SEND_AMOUNT_TOO_LARGE: 'The amount is above the maximum for this asset.',
  PRIVATE_SEND_AMOUNT_INVALID: 'Enter a positive amount with at most 8 decimal places.',
  PRIVATE_SEND_FEE_TOO_HIGH: 'The fee for this amount is too high. Try a larger amount.',
  PRIVATE_SEND_FEE_NOT_ACKNOWLEDGED: 'Please confirm that you accept the fee.',
  PRIVATE_SEND_RECIPIENT_INVALID: 'The recipient address is not valid for this network.',
  PRIVATE_SEND_MEMO_REQUIRED: 'This network needs a memo or tag.',
  PRIVATE_SEND_QUOTE_EXPIRED: 'The quote expired. Get a new quote.',
  PRIVATE_SEND_QUOTE_ALREADY_USED: 'This quote was already used. Get a new quote.',
  PRIVATE_SEND_QUOTE_MODE_MISMATCH: 'The quote is out of date. Get a new quote.',
  PRIVATE_SEND_CREATE_REFUSED: 'The provider could not create this transfer. Get a new quote.',
  PRIVATE_SEND_LIVE_CREATE_LOCKED: 'Private send is not open for transfers yet.',
  PRIVATE_SEND_VALIDATION_FAILED: 'Check the values you entered.',
  NOT_FOUND: 'We could not find that. Check the link and try again.',
}

export const NETWORK_ERROR = 'We could not confirm the request. Check your connection and try again.'
export const GENERIC_ERROR = 'Something went wrong. Please try again.'

export function messageFor(e: unknown): string {
  const body = apiError(e)
  if (body && MESSAGES[body.code]) return MESSAGES[body.code]
  const status = apiStatus(e)
  if (status === 404) return MESSAGES.PRIVATE_SEND_UNAVAILABLE
  if (status === 429) return 'Too many requests. Wait a moment and try again.'
  if (isNetworkError(e)) return NETWORK_ERROR
  return GENERIC_ERROR
}

/** True when the error means "feature is off or not open to this visitor". */
export function isUnavailable(e: unknown): boolean {
  const status = apiStatus(e)
  const code = apiError(e)?.code
  return status === 404 || code === 'PRIVATE_SEND_UNAVAILABLE' || code === 'PRIVATE_SEND_DISABLED'
}

export type ErrorKind =
  | 'unavailable'
  | 'provider_down'
  | 'rate_limited'
  | 'quote_stale'
  | 'recipient_invalid'
  | 'memo_required'
  | 'guests_disabled'
  | 'blocked_region'
  | 'network'
  | 'generic'

/** True when the request got no response at all (offline, dropped connection, timeout). */
export function isNetworkError(e: unknown): boolean {
  const r = e as { response?: unknown; isAxiosError?: boolean; request?: unknown; code?: string }
  return !r?.response && Boolean(r?.isAxiosError || r?.request || r?.code)
}

/** Groups the stable API codes into the few cases the UI reacts to differently. */
export function errorKind(e: unknown): ErrorKind {
  const code = apiError(e)?.code
  const status = apiStatus(e)
  switch (code) {
    case 'PRIVATE_SEND_UNAVAILABLE':
    case 'PRIVATE_SEND_DISABLED':
      return 'unavailable'
    case 'PRIVATE_SEND_PROVIDER_UNAVAILABLE':
      return 'provider_down'
    case 'PRIVATE_SEND_QUOTE_EXPIRED':
    case 'PRIVATE_SEND_QUOTE_ALREADY_USED':
    case 'PRIVATE_SEND_QUOTE_MODE_MISMATCH':
    case 'PRIVATE_SEND_CREATE_REFUSED':
      return 'quote_stale'
    case 'PRIVATE_SEND_RECIPIENT_INVALID':
      return 'recipient_invalid'
    case 'PRIVATE_SEND_MEMO_REQUIRED':
      return 'memo_required'
    case 'PRIVATE_SEND_GUESTS_DISABLED':
      return 'guests_disabled'
    case 'JURISDICTION_BLOCKED':
      return 'blocked_region'
  }
  if (status === 404) return 'unavailable'
  if (status === 429) return 'rate_limited'
  if (isNetworkError(e)) return 'network'
  return 'generic'
}
