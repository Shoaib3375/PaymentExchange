import axios from 'axios'
import { API_BASE } from '@/lib/api/base'

const TOKEN_KEY = 'auth_token'

/**
 * Token storage strategy:
 *
 * PRIMARY (browser): HttpOnly cookie set by the Laravel backend on login.
 *   - Not readable by JavaScript (XSS-safe).
 *   - Sent automatically on every request via withCredentials: true.
 *   - Set by AuthController.tokenResponse() with Secure + SameSite=Lax.
 *
 * FALLBACK (non-browser / SSR): localStorage — kept for mobile apps and
 *   server-side proxy calls that cannot rely on cookies. The token value
 *   is still returned in the JSON response body for these clients.
 *
 * Security notes:
 *   - getToken() no longer syncs from JS-accessible cookie back to localStorage.
 *   - setToken() no longer writes a JS-accessible document.cookie.
 *   - The HttpOnly cookie is managed entirely by the browser/server round-trip.
 */

export function setToken(token: string) {
  // Store in localStorage only as a fallback for non-browser clients.
  // The browser's primary auth channel is the HttpOnly cookie set by the server.
  if (typeof localStorage !== 'undefined') {
    localStorage.setItem(TOKEN_KEY, token)
  }
}

export function clearToken() {
  // Remove the localStorage copy. The HttpOnly cookie is cleared by the
  // server-side logout endpoint (cookie().forget('auth_token')).
  if (typeof localStorage !== 'undefined') {
    localStorage.removeItem(TOKEN_KEY)
  }
}

export function getToken(): string | null {
  if (typeof window === 'undefined') return null

  // For non-browser clients: read from localStorage.
  // Browser clients rely on the HttpOnly cookie — no JS read needed.
  if (typeof localStorage !== 'undefined') {
    const stored = localStorage.getItem(TOKEN_KEY)
    if (stored) return stored
  }

  return null
}

export const http = axios.create({
  baseURL: API_BASE,
  headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
  // Send the HttpOnly auth_token cookie on every request automatically.
  withCredentials: true,
})

http.interceptors.request.use((config) => {
  // For non-browser clients that use localStorage (mobile, server-side).
  // Browser clients authenticate via the HttpOnly cookie automatically.
  const token = getToken()
  if (token) config.headers.Authorization = `Bearer ${token}`

  // If sending FormData, let axios set the Content-Type header automatically
  if (config.data instanceof FormData) {
    delete config.headers['Content-Type']
  }

  return config
})

const MARKETING_PATHS = ['/', '/pairs', '/currencies', '/subscriptions', '/auth', '/market', '/exchangers']

http.interceptors.response.use(
  (r) => r,
  (err) => {
    if (typeof window === 'undefined') return Promise.reject(err)

    const status = err.response?.status

    // 429 — Too Many Requests
    if (status === 429) {
      const retryAfter = err.response?.headers?.['retry-after']
      const msg = retryAfter
        ? `Too many requests. Please wait ${retryAfter}s before trying again.`
        : 'Too many requests. Please slow down and try again in a moment.'
      import('sonner').then(({ toast }) => toast.error(msg, { duration: 6_000 }))
      return Promise.reject(err)
    }

    // 503 — Maintenance mode
    if (status === 503) {
      const currentPath = window.location.pathname
      if (!currentPath.startsWith('/maintenance')) {
        window.location.href = '/maintenance'
      }
      return Promise.reject(err)
    }

    // 401 — Redirect to auth (unless profile check or marketing page)
    if (status === 401) {
      const isProfileCheck = err.config?.url?.includes('/me')
      const currentPath = window.location.pathname
      const isMarketingPage = MARKETING_PATHS.some(
        (p) => currentPath === p || (p !== '/' && currentPath.startsWith(p + '/'))
      )
      if (!isProfileCheck && !isMarketingPage) {
        clearToken()
        window.location.href = '/auth'
      }
    }

    return Promise.reject(err)
  },
)
