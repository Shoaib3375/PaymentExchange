import axios from 'axios'

const TOKEN_KEY = 'auth_token'

export function setToken(token: string) {
  if (typeof document !== 'undefined') {
    document.cookie = `${TOKEN_KEY}=${token}; path=/; SameSite=Lax`
  }
  if (typeof localStorage !== 'undefined') {
    localStorage.setItem(TOKEN_KEY, token)
  }
}

export function clearToken() {
  if (typeof document !== 'undefined') {
    document.cookie = `${TOKEN_KEY}=; path=/; max-age=0`
  }
  if (typeof localStorage !== 'undefined') {
    localStorage.removeItem(TOKEN_KEY)
  }
}

export function getToken(): string | null {
  if (typeof localStorage !== 'undefined') {
    return localStorage.getItem(TOKEN_KEY)
  }
  return null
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

http.interceptors.response.use(
  (r) => r,
  (err) => {
    // Only redirect to auth on 401 if it's NOT a profile check request and we're not on marketing pages
    if (err.response?.status === 401 && typeof window !== 'undefined') {
      const isProfileCheck = err.config?.url?.includes('/me')
      const currentPath = window.location.pathname
      const isMarketingPage = currentPath === '/' || currentPath.startsWith('/(marketing)')
      
      // Don't redirect on profile check requests (auth check) or on marketing pages
      if (!isProfileCheck && !isMarketingPage) {
        clearToken()
        window.location.href = '/auth'
      }
    }
    return Promise.reject(err)
  },
)
