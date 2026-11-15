/** Guest live-order handles (order id + one-time token), kept in sessionStorage only. */
const KEY = 'guest-live-order'

interface Stored { latest: string | null; tokens: Record<string, string> }

function read(): Stored {
  if (typeof window === 'undefined') return { latest: null, tokens: {} }
  try {
    const raw = window.sessionStorage.getItem(KEY)
    const parsed = raw ? JSON.parse(raw) : null
    if (parsed && typeof parsed === 'object' && parsed.tokens) return parsed as Stored
  } catch { /* ignore corrupt value */ }
  return { latest: null, tokens: {} }
}

export function saveGuestToken(orderId: string, token: string): void {
  if (typeof window === 'undefined') return
  const s = read()
  s.tokens[orderId] = token
  s.latest = orderId
  try { window.sessionStorage.setItem(KEY, JSON.stringify(s)) } catch { /* storage full or blocked */ }
}

export function getGuestToken(orderId: string): string | null {
  return read().tokens[orderId] ?? null
}

export function getLatestGuestOrder(): { orderId: string; token: string } | null {
  const s = read()
  if (!s.latest || !s.tokens[s.latest]) return null
  return { orderId: s.latest, token: s.tokens[s.latest] }
}

export function clearGuestOrder(orderId: string): void {
  if (typeof window === 'undefined') return
  const s = read()
  delete s.tokens[orderId]
  if (s.latest === orderId) s.latest = null
  try { window.sessionStorage.setItem(KEY, JSON.stringify(s)) } catch { /* ignore */ }
}
