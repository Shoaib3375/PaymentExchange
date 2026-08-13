import { middleware } from '@/middleware'
import { NextRequest } from 'next/server'

function makeRequest(pathname: string, token?: string) {
  const req = new NextRequest(`http://localhost${pathname}`)
  if (token) req.cookies.set('auth_token', token)
  return req
}

describe('middleware', () => {
  it('allows / without token', () => {
    expect(middleware(makeRequest('/')).status).toBe(200)
  })

  it('allows /auth without token', () => {
    expect(middleware(makeRequest('/auth')).status).toBe(200)
  })

  it('allows /auth/login without token', () => {
    expect(middleware(makeRequest('/auth/login')).status).toBe(200)
  })

  it('redirects /dashboard to /auth when no token', () => {
    const res = middleware(makeRequest('/dashboard'))
    expect(res.status).toBe(307)
    expect(res.headers.get('location')).toContain('/auth')
  })

  it('redirects /admin/users to /auth when no token', () => {
    const res = middleware(makeRequest('/admin/users'))
    expect(res.status).toBe(307)
    expect(res.headers.get('location')).toContain('/auth')
  })

  it('allows /dashboard with valid token', () => {
    expect(middleware(makeRequest('/dashboard', 'valid-token')).status).toBe(200)
  })

  it('allows /wallets/USD with valid token', () => {
    expect(middleware(makeRequest('/wallets/USD', 'valid-token')).status).toBe(200)
  })

  it('allows /admin/dashboard with valid token', () => {
    expect(middleware(makeRequest('/admin/dashboard', 'valid-token')).status).toBe(200)
  })
})
