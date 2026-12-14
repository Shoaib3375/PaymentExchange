/**
 * Private Send guest handles, kept in sessionStorage only. Own key, own module: it does not import the
 * Guest Exchange store. A handle is the guest access token returned once with a quote. It is saved under the
 * quote id and, after the create, under the transfer id, so a reload can still read the transfer.
 */
const KEY = 'private-send-handles'

interface Stored {
  latest: string | null
  tokens: Record<string, string>
}

function read(): Stored {
  if (typeof window === 'undefined') return { latest: null, tokens: {} }
  try {
    const raw = window.sessionStorage.getItem(KEY)
    const parsed = raw ? JSON.parse(raw) : null
    if (parsed && typeof parsed === 'object' && parsed.tokens && typeof parsed.tokens === 'object') return parsed as Stored
  } catch {
    /* ignore a corrupt value */
  }
  return { latest: null, tokens: {} }
}

function write(s: Stored): void {
  try {
    window.sessionStorage.setItem(KEY, JSON.stringify(s))
  } catch {
    /* storage full or blocked */
  }
}

export function saveToken(id: string, token: string): void {
  if (typeof window === 'undefined') return
  const s = read()
  s.tokens[id] = token
  s.latest = id
  write(s)
}

export function getToken(id: string): string | null {
  return read().tokens[id] ?? null
}

export function getLatest(): { id: string; token: string } | null {
  const s = read()
  if (!s.latest || !s.tokens[s.latest]) return null
  return { id: s.latest, token: s.tokens[s.latest] }
}

export function clearToken(id: string): void {
  if (typeof window === 'undefined') return
  const s = read()
  delete s.tokens[id]
  if (s.latest === id) s.latest = null
  write(s)
}

export const TOKEN_STORE_KEY = KEY
