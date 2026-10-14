import axios from 'axios'

const TOKEN_KEY = 'auth_token'

export function setToken(token: string) {
  const secure = typeof window !== 'undefined' && window.location.protocol === 'https:' ? '; Secure' : ''
  if (typeof document !== 'undefined') {
    document.cookie = `${TOKEN_KEY}=${encodeURIComponent(token)}; path=/; max-age=2592000; SameSite=Lax${secure}`
  }
  if (typeof localStorage !== 'undefined') {
    localStorage.setItem(TOKEN_KEY, token)
  }
}

export function clearToken() {
  if (typeof document !== 'undefined') {
    document.cookie = `${TOKEN_KEY}=; path=/; expires=Thu, 01 Jan 1970 00:00:00 GMT; max-age=0; SameSite=Lax`
  }
  if (typeof localStorage !== 'undefined') {
    localStorage.removeItem(TOKEN_KEY)
  }
}

export function getToken(): string | null {
  if (typeof window === 'undefined') return null

  let token: string | null = null

  if (typeof localStorage !== 'undefined') {
    token = localStorage.getItem(TOKEN_KEY)
  }

  // If not found in localStorage, check document.cookie fallback
  if (!token && typeof document !== 'undefined') {
    const match = document.cookie.match(new RegExp('(^|;\\s*)' + TOKEN_KEY + '=([^;]*)'))
    if (match) {
      token = decodeURIComponent(match[2])
      if (token && typeof localStorage !== 'undefined') {
        localStorage.setItem(TOKEN_KEY, token)
      }
    }
  }

  // If token exists in localStorage, make sure document.cookie is actively in sync
  if (token && typeof document !== 'undefined') {
    if (!document.cookie.includes(`${TOKEN_KEY}=`)) {
      document.cookie = `${TOKEN_KEY}=${encodeURIComponent(token)}; path=/; max-age=2592000; SameSite=Lax`
    }
  }

  return token || null
}

export const http = axios.create({
  baseURL: process.env.NEXT_PUBLIC_API_BASE_URL,
  headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
})

http.interceptors.request.use((config) => {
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
      // Dynamically import toast to avoid SSR issues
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
