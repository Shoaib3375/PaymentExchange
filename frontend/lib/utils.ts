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

export function getCurrencyImageUrl(currencyCode: string): string {
  const baseUrl = getBackendUrl()
  return `${baseUrl}/api/v1/currencies/${currencyCode}/image`
}
