import fs from 'fs'
import path from 'path'
import { TOKEN_STORE_KEY, clearToken, getLatest, getToken, saveToken } from '@/lib/privateSend/tokenStore'

beforeEach(() => window.sessionStorage.clear())

describe('Private Send token store', () => {
  it('uses its own sessionStorage key, never localStorage', () => {
    saveToken('q1', 'tok-1')
    expect(TOKEN_STORE_KEY).toBe('private-send-handles')
    expect(window.sessionStorage.getItem('private-send-handles')).toContain('tok-1')
    expect(window.localStorage.length).toBe(0)
    expect(window.sessionStorage.getItem('guest-live-order')).toBeNull()
  })

  it('round-trips a token under the quote id and the transfer id', () => {
    saveToken('quote-1', 'tok-1')
    saveToken('transfer-1', 'tok-1')
    expect(getToken('quote-1')).toBe('tok-1')
    expect(getToken('transfer-1')).toBe('tok-1')
    expect(getLatest()).toEqual({ id: 'transfer-1', token: 'tok-1' })
  })

  it('returns null for unknown ids and clears one id', () => {
    saveToken('a', 't')
    expect(getToken('b')).toBeNull()
    clearToken('a')
    expect(getToken('a')).toBeNull()
    expect(getLatest()).toBeNull()
  })

  it('survives a corrupt stored value', () => {
    window.sessionStorage.setItem('private-send-handles', '{not json')
    expect(getToken('x')).toBeNull()
    saveToken('x', 'ok')
    expect(getToken('x')).toBe('ok')
  })

  it('does not import the Guest Exchange store', () => {
    const src = fs.readFileSync(path.resolve(__dirname, '..', '..', 'lib/privateSend/tokenStore.ts'), 'utf8')
    expect(src).not.toMatch(/guestOrderStore/)
  })
})
