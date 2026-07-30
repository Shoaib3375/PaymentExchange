import axios from 'axios'

export const http = axios.create({
  baseURL: process.env.NEXT_PUBLIC_API_BASE_URL,
  withCredentials: true,
  headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
})

// Attach XSRF token from cookie on every mutating request
http.interceptors.request.use((config) => {
  if (typeof document !== 'undefined') {
    const xsrf = document.cookie
      .split('; ')
      .find((r) => r.startsWith('XSRF-TOKEN='))
      ?.split('=')[1]
    if (xsrf) config.headers['X-XSRF-TOKEN'] = decodeURIComponent(xsrf)
  }
  return config
})

http.interceptors.response.use(
  (r) => r,
  (err) => {
    if (err.response?.status === 401 && typeof window !== 'undefined') {
      window.location.href = '/auth'
    }
    return Promise.reject(err)
  },
)
