import { act, renderHook } from '@testing-library/react'
import { ASSETS, FEE_OK, quote } from './fixtures'

const quoteFn = jest.fn()
jest.mock('@/lib/privateSend/api', () => {
  const actual = jest.requireActual('@/lib/privateSend/api')
  return { ...actual, PrivateSendApi: { quote: (...a: unknown[]) => quoteFn(...a) } }
})

import { useQuoteSession } from '@/lib/privateSend/useQuoteSession'
import { getToken } from '@/lib/privateSend/tokenStore'

const flush = async (ms: number) => {
  await act(async () => {
    jest.advanceTimersByTime(ms)
  })
}

beforeEach(() => {
  jest.useFakeTimers()
  window.sessionStorage.clear()
  quoteFn.mockReset().mockImplementation(async (b: { receive_amount: string }) => quote({ receive_amount: b.receive_amount }))
})
afterEach(() => jest.useRealTimers())

describe('useQuoteSession', () => {
  it('does not call the API for an empty or invalid amount', async () => {
    const { result } = renderHook(() => useQuoteSession(ASSETS.data))
    expect(result.current.status).toBe('idle')
    act(() => result.current.setAmount('1'))
    await flush(1000)
    expect(result.current.status).toBe('invalid')
    expect(result.current.error).toBe('The minimum is 5 USDT.')
    expect(quoteFn).not.toHaveBeenCalled()
  })

  it('asks once after the debounce and saves the guest token', async () => {
    const { result } = renderHook(() => useQuoteSession(ASSETS.data))
    act(() => result.current.setAmount('100'))
    expect(result.current.status).toBe('loading')
    await flush(699)
    expect(quoteFn).not.toHaveBeenCalled()
    await flush(1)
    expect(quoteFn).toHaveBeenCalledTimes(1)
    expect(quoteFn).toHaveBeenCalledWith({ asset: 'USDT', network: 'TRX', receive_amount: '100' })
    expect(result.current.status).toBe('ready')
    expect(result.current.quote?.deposit_amount).toBe('101.01000000')
    expect(getToken('quote-1')).toBe('guest-token-1')
  })

  it('ignores an answer for an amount that was replaced while in flight', async () => {
    let resolveFirst: (q: unknown) => void = () => {}
    quoteFn.mockReset()
    quoteFn.mockImplementationOnce(() => new Promise((r) => (resolveFirst = r)))
    quoteFn.mockImplementationOnce(async () => quote({ id: 'quote-2', receive_amount: '200.00000000' }))
    const { result } = renderHook(() => useQuoteSession(ASSETS.data))
    act(() => result.current.setAmount('100'))
    await flush(700)
    act(() => result.current.setAmount('200'))
    await flush(700)
    await act(async () => resolveFirst(quote({ id: 'quote-1' })))
    expect(result.current.quote?.id).toBe('quote-2')
  })

  it('flips to expired without a new call and refreshes on request', async () => {
    const { result } = renderHook(() => useQuoteSession(ASSETS.data))
    act(() => result.current.setAmount('100'))
    await flush(700)
    expect(result.current.secondsLeft).toBeGreaterThan(100)
    await flush(121_000)
    expect(result.current.status).toBe('expired')
    expect(quoteFn).toHaveBeenCalledTimes(1)
    quoteFn.mockResolvedValueOnce(quote({ id: 'quote-3', access_token: 'guest-token-3' }))
    await act(async () => result.current.refresh())
    expect(quoteFn).toHaveBeenCalledTimes(2)
    expect(result.current.status).toBe('ready')
    expect(getToken('quote-3')).toBe('guest-token-3')
  })

  it('reports a blocked fee with its numbers', async () => {
    quoteFn.mockRejectedValue({
      response: { status: 422, data: { code: 'PRIVATE_SEND_FEE_TOO_HIGH', message: 'x', fee: { ...FEE_OK, percent: '181.5', level: 'block' } } },
    })
    const { result } = renderHook(() => useQuoteSession(ASSETS.data))
    act(() => result.current.setAmount('5'))
    await flush(700)
    expect(result.current.status).toBe('blocked')
    expect(result.current.blockedFee?.percent).toBe('181.5')
  })

  it('treats a provider outage as an error with its kind', async () => {
    quoteFn.mockRejectedValue({ response: { status: 503, data: { code: 'PRIVATE_SEND_PROVIDER_UNAVAILABLE', message: 'x' } } })
    const { result } = renderHook(() => useQuoteSession(ASSETS.data))
    act(() => result.current.setAmount('100'))
    await flush(700)
    expect(result.current.status).toBe('error')
    expect(result.current.kind).toBe('provider_down')
  })
})
