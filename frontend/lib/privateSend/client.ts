import axios from 'axios'
import { API_BASE } from '@/lib/api/base'
import { getToken as getAuthToken } from '@/lib/api/http'

/**
 * Private Send has its own axios instance. The shared one redirects the whole page on a 503 and on a 401, but
 * a provider outage must be shown inside the widget. This instance never navigates.
 */
export const psHttp = axios.create({
  baseURL: API_BASE,
  headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
  withCredentials: true,
})

psHttp.interceptors.request.use((config) => {
  const token = getAuthToken()
  if (token) config.headers.Authorization = `Bearer ${token}`
  return config
})
