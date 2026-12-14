import { psHttp as http } from './client'
import type {
  PsApiError,
  PsAssetsResponse,
  PsQuote,
  PsQuoteRequest,
  PsTransfer,
  PsTransferRequest,
} from './types'

const BASE = '/private-send'

function guestHeaders(token?: string | null) {
  return token ? { headers: { 'X-Guest-Token': token } } : {}
}

/** Typed client for the Private Send API. No secret and no provider key ever lives in the browser. */
export const PrivateSendApi = {
  assets: () => http.get<PsAssetsResponse>(`${BASE}/assets`).then((r) => r.data),

  quote: (body: PsQuoteRequest) => http.post<PsQuote>(`${BASE}/quote`, body).then((r) => r.data),

  createTransfer: (body: PsTransferRequest, guestToken?: string | null) =>
    http.post<PsTransfer>(`${BASE}/transfers`, body, guestHeaders(guestToken)).then((r) => r.data),

  getTransfer: (id: string, guestToken?: string | null) =>
    http.get<PsTransfer>(`${BASE}/transfers/${encodeURIComponent(id)}`, guestHeaders(guestToken)).then((r) => r.data),

  listTransfers: (cursor?: string | null) =>
    http
      .get<{ data: PsTransfer[]; next_cursor: string | null }>(`${BASE}/transfers`, ...(cursor ? [{ params: { cursor } }] : []))
      .then((r) => r.data),
}

/** Pull the stable error body out of an axios error, or null. */
export function apiError(e: unknown): PsApiError | null {
  const data = (e as { response?: { data?: unknown } })?.response?.data
  if (data && typeof data === 'object' && typeof (data as PsApiError).code === 'string') return data as PsApiError
  return null
}

export function apiStatus(e: unknown): number | null {
  const s = (e as { response?: { status?: number } })?.response?.status
  return typeof s === 'number' ? s : null
}
