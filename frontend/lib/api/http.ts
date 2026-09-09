import axios from 'axios'

const TOKEN_KEY = 'auth_token'

export function setToken(token: string) {
  if (typeof document !== 'undefined') {
    document.cookie = `${TOKEN_KEY}=${encodeURIComponent(token)}; path=/; max-age=2592000; SameSite=Lax`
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

const MARKETING_PATHS = ['/', '/pairs', '/currencies', '/subscriptions', '/auth']

http.interceptors.response.use(
  (r) => r,
  (err) => {
    // Only redirect to auth on 401 if it's NOT a profile check request and we're not on public/marketing pages
    if (err.response?.status === 401 && typeof window !== 'undefined') {
      const isProfileCheck = err.config?.url?.includes('/me')
      const currentPath = window.location.pathname
      const isMarketingPage = MARKETING_PATHS.some(
        (p) => currentPath === p || (p !== '/' && currentPath.startsWith(p + '/'))
      )
      
      // Don't redirect on profile check requests (auth check) or on marketing pages
      if (!isProfileCheck && !isMarketingPage) {
        clearToken()
        window.location.href = '/auth'
      }
    }
    return Promise.reject(err)
  },
)
