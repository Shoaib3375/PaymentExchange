import { setToken, clearToken, getToken } from '@/lib/api/http'

beforeEach(() => {
  clearToken()
  localStorage.clear()
})

describe('token helpers', () => {
  it('setToken stores token in localStorage', () => {
    setToken('abc123')
    expect(localStorage.getItem('auth_token')).toBe('abc123')
  })

  it('getToken returns stored token', () => {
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
