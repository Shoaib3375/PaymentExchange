import { setToken, clearToken, getToken } from '@/lib/api/http'

beforeEach(() => {
  clearToken()
  localStorage.clear()
})

describe('token helpers', () => {
  it('setToken stores token in localStorage (fallback for non-browser clients)', () => {
    setToken('abc123')
    expect(localStorage.getItem('auth_token')).toBe('abc123')
  })

  it('setToken does NOT write a JS-readable document.cookie (XSS protection)', () => {
    setToken('abc123')
    // The HttpOnly cookie is set by the server, not by JS.
    // document.cookie must NOT contain the token after setToken().
    expect(document.cookie).not.toContain('auth_token')
  })

  it('getToken returns stored token from localStorage', () => {
    localStorage.setItem('auth_token', 'mytoken')
    expect(getToken()).toBe('mytoken')
  })

  it('getToken returns null when nothing stored', () => {
    expect(getToken()).toBeNull()
  })

  it('clearToken removes token from localStorage', () => {
    localStorage.setItem('auth_token', 'mytoken')
    clearToken()
    expect(localStorage.getItem('auth_token')).toBeNull()
  })
})
