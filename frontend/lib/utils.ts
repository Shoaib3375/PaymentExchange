export function debounce<T extends (...args: any[]) => any>(
  func: T,
  wait: number
): (...args: Parameters<T>) => void {
  let timeout: NodeJS.Timeout | null = null

  return function executedFunction(...args: Parameters<T>) {
    const later = () => {
      timeout = null
      func(...args)
    }

    if (timeout) clearTimeout(timeout)
    timeout = setTimeout(later, wait)
  }
}

export function getBackendUrl(): string {
  if (typeof process !== 'undefined' && process.env.NEXT_PUBLIC_API_BASE_URL) {
    return process.env.NEXT_PUBLIC_API_BASE_URL.replace('/api/v1', '')
  }
  return 'http://localhost:8000'
}

export function getStorageUrl(path: string): string {
  if (!path) return ''
  const baseUrl = getBackendUrl()
  return `${baseUrl}/storage/${path}`
}

export function getCurrencyImageUrl(currencyId: number): string {
  const baseUrl = getBackendUrl()
  return `${baseUrl}/api/v1/currencies/${currencyId}/image`
}

/**
 * Returns the best available image URL for a currency.
 *
 * Priority:
 *   1. image_path is already a full URL (SimpleSwap CDN, S3, etc.) — use as-is
 *   2. image_path is a local relative path (e.g. "currencies/cn_btc.svg")
 *      — build a direct /storage/ URL so Nginx serves it as a static file,
 *        bypassing PHP and the rate limiter entirely
 *   3. No image_path — return null (caller shows fallback symbol)
 *
 * Never calls /api/v1/currencies/{id}/image — that PHP endpoint is a
 * rate-limited proxy and should only be used as a last resort fallback.
 */
export function getCurrencyImage(currency: { id: number; image_path?: string | null; symbol?: string }): string | null {
  const path = currency.image_path
  if (!path) return null

  // Already a full external URL (SimpleSwap CDN, S3, etc.)
  if (path.startsWith('http://') || path.startsWith('https://')) {
    return path
  }

  // Local storage path — serve directly via Nginx /storage/ alias
  const normalised = path.startsWith('currencies/') ? path : `currencies/${path.replace(/^.*[\\/]/, '')}`
  return `${getBackendUrl().replace('/api/v1', '')}/storage/${normalised}`
}

/** Display ticker for a currency: native coins (ETH-ERC20) show as "ETH"; others keep their full code. */
export function currencyLabel(c: { code: string; display_code?: string | null }): string {
  return c.display_code ?? c.code
}

/** Find the currency whose display_code equals the raw ticker (e.g. "ETH" -> the ETH-ERC20 row). */
export function findNativeCurrency<T extends { code: string; display_code?: string | null }>(
  currencies: T[],
  raw: string
): T | null {
  const t = raw.trim().toUpperCase()
  return currencies.find(c => c.display_code != null && c.display_code !== c.code && c.display_code.toUpperCase() === t) ?? null
}

/**
 * Split an asset code into a display ticker and a network badge.
 * Native ETH-ERC20 -> "ETH" + "Ethereum" (from /currencies network_label);
 * USDT-ERC20 -> "USDT" + "ERC20"; BTC -> "BTC" + no badge.
 */
export function assetDisplay(
  code: string | null | undefined,
  currencies?: { code: string; display_code?: string | null; network_label?: string | null }[]
): { ticker: string; badge: string | null } {
  if (!code) return { ticker: '', badge: null }
  const c = currencies?.find(x => x.code === code)
  const i = code.indexOf('-')
  const suffix = i > 0 ? code.slice(i + 1) : null
  if (c?.display_code && !c.display_code.includes('-') && c.display_code !== c.code) {
    return { ticker: c.display_code, badge: c.network_label ?? suffix }
  }
  if (i > 0) return { ticker: code.slice(0, i), badge: c?.network_label ?? suffix }
  return { ticker: code, badge: c?.network_label ?? null }
}
