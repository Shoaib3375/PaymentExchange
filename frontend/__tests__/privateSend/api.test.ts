import fs from 'fs'
import path from 'path'

const get = jest.fn()
const post = jest.fn()
jest.mock('@/lib/privateSend/client', () => ({ psHttp: { get: (...a: unknown[]) => get(...a), post: (...a: unknown[]) => post(...a) } }))

import { PrivateSendApi, apiError, apiStatus } from '@/lib/privateSend/api'
import { GENERIC_ERROR, isUnavailable, messageFor } from '@/lib/privateSend/errors'

beforeEach(() => {
  get.mockReset().mockResolvedValue({ data: { ok: true } })
  post.mockReset().mockResolvedValue({ data: { ok: true } })
})

describe('PrivateSendApi', () => {
  it('uses the private-send paths', async () => {
    await PrivateSendApi.assets()
    await PrivateSendApi.quote({ asset: 'USDT', network: 'TRX', receive_amount: '100.00' })
    await PrivateSendApi.listTransfers()
    expect(get).toHaveBeenCalledWith('/private-send/assets')
    expect(post).toHaveBeenCalledWith('/private-send/quote', { asset: 'USDT', network: 'TRX', receive_amount: '100.00' })
    expect(get).toHaveBeenCalledWith('/private-send/transfers')
  })

  it('sends the cursor only when one is given', async () => {
    await PrivateSendApi.listTransfers('abc')
    expect(get).toHaveBeenLastCalledWith('/private-send/transfers', { params: { cursor: 'abc' } })
    await PrivateSendApi.listTransfers(null)
    expect(get).toHaveBeenLastCalledWith('/private-send/transfers')
  })
  it('sends the guest token header only when a token is given', async () => {
    const body = { quote_id: 'q', recipient_address: 'addr', acknowledge_terms: true } as const
    await PrivateSendApi.createTransfer(body, 'guest-token')
    expect(post).toHaveBeenLastCalledWith('/private-send/transfers', body, { headers: { 'X-Guest-Token': 'guest-token' } })
    await PrivateSendApi.createTransfer(body, null)
    expect(post).toHaveBeenLastCalledWith('/private-send/transfers', body, {})
    await PrivateSendApi.getTransfer('abc', 'guest-token')
    expect(get).toHaveBeenLastCalledWith('/private-send/transfers/abc', { headers: { 'X-Guest-Token': 'guest-token' } })
    await PrivateSendApi.getTransfer('abc')
    expect(get).toHaveBeenLastCalledWith('/private-send/transfers/abc', {})
  })

  it('returns the response body', async () => {
    post.mockResolvedValue({ data: { id: 'x' }, status: 202 })
    await expect(PrivateSendApi.createTransfer({ quote_id: 'q', recipient_address: 'a', acknowledge_terms: true })).resolves.toEqual({ id: 'x' })
  })

  it('contains no provider key, no provider host and no secret in the browser code', () => {
    const dir = path.resolve(__dirname, '..', '..', 'lib/privateSend')
    const all = fs.readdirSync(dir).map((f) => fs.readFileSync(path.join(dir, f), 'utf8')).join('\n')
    expect(all).not.toMatch(/changenow\.io|x-changenow-api-key|process\.env\.[A-Z_]*KEY/i)
  })
})

describe('error helpers', () => {
  const err = (status: number, data: unknown) => ({ response: { status, data } })

  it('reads the stable error body', () => {
    expect(apiError(err(422, { code: 'PRIVATE_SEND_AMOUNT_TOO_SMALL', message: 'x' }))?.code).toBe('PRIVATE_SEND_AMOUNT_TOO_SMALL')
    expect(apiError(new Error('x'))).toBeNull()
    expect(apiStatus(err(429, {}))).toBe(429)
  })

  it('shows fixed customer text and never the server message', () => {
    const e = err(422, { code: 'PRIVATE_SEND_RECIPIENT_INVALID', message: 'T123SECRETADDRESS is not valid' })
    expect(messageFor(e)).toBe('The recipient address is not valid for this network.')
    expect(messageFor(e)).not.toContain('T123SECRETADDRESS')
    expect(messageFor(err(500, {}))).toBe(GENERIC_ERROR)
    expect(messageFor(err(404, {}))).toBe('Private send is not available right now.')
  })

  it('treats 404 and paused codes as unavailable', () => {
    expect(isUnavailable(err(404, {}))).toBe(true)
    expect(isUnavailable(err(503, { code: 'PRIVATE_SEND_DISABLED' }))).toBe(true)
    expect(isUnavailable(err(422, { code: 'PRIVATE_SEND_AMOUNT_TOO_SMALL' }))).toBe(false)
  })
})
