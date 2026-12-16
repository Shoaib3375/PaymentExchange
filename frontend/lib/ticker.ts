export function formatTickerRate(rate: string | number): string {
  const n = Number(rate)
  if (!Number.isFinite(n)) return ''
  const abs = Math.abs(n)
  const dp = abs >= 1000 ? 0 : abs >= 100 ? 2 : 4
  return n.toLocaleString('en-US', { minimumFractionDigits: dp, maximumFractionDigits: dp })
}

export interface TickerChange {
  dir: '▲' | '▼' | '—'
  pct: string
  color: 'text-emerald' | 'text-brick' | 'text-gold'
}

export function tickerChange(change: number | null | undefined): TickerChange | null {
  if (change === null || change === undefined || !Number.isFinite(change)) return null
  const pct = `${Math.abs(change).toFixed(2)}%`
  if (change > 0 && pct !== '0.00%') return { dir: '▲', pct, color: 'text-emerald' }
  if (change < 0 && pct !== '0.00%') return { dir: '▼', pct, color: 'text-brick' }
  return { dir: '—', pct: '0.00%', color: 'text-gold' }
}
