import { errorKind, isNetworkError, messageFor, NETWORK_ERROR } from '@/lib/privateSend/errors'

const err = (status: number, code?: string) => ({ response: { status, data: code ? { code, message: 'x' } : {} } })

describe('errorKind', () => {
  it.each([
    [err(503, 'PRIVATE_SEND_DISABLED'), 'unavailable'],
    [err(503, 'PRIVATE_SEND_UNAVAILABLE'), 'unavailable'],
    [err(404), 'unavailable'],
    [err(503, 'PRIVATE_SEND_PROVIDER_UNAVAILABLE'), 'provider_down'],
    [err(410, 'PRIVATE_SEND_QUOTE_EXPIRED'), 'quote_stale'],
    [err(409, 'PRIVATE_SEND_QUOTE_ALREADY_USED'), 'quote_stale'],
    [err(422, 'PRIVATE_SEND_CREATE_REFUSED'), 'quote_stale'],
    [err(422, 'PRIVATE_SEND_RECIPIENT_INVALID'), 'recipient_invalid'],
    [err(422, 'PRIVATE_SEND_MEMO_REQUIRED'), 'memo_required'],
    [err(403, 'PRIVATE_SEND_GUESTS_DISABLED'), 'guests_disabled'],
    [err(403, 'JURISDICTION_BLOCKED'), 'blocked_region'],
    [err(429), 'rate_limited'],
    [err(503), 'generic'],
    [err(500), 'generic'],
    [{ isAxiosError: true, request: {} }, 'network'],
    [new Error('x'), 'generic'],
  ])('maps %j to %s', (e, kind) => {
    expect(errorKind(e)).toBe(kind)
  })

  it('detects a request with no response', () => {
    expect(isNetworkError({ isAxiosError: true, request: {} })).toBe(true)
    expect(isNetworkError(err(500))).toBe(false)
    expect(messageFor({ isAxiosError: true, request: {} })).toBe(NETWORK_ERROR)
  })
})
