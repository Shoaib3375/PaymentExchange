/**
 * Formats a decimal string (e.g. "1234.50000000") for display using string
 * manipulation only, so large or high-precision balances never pass through
 * a floating point Number. Adds thousands separators to the integer part,
 * trims trailing zeros and keeps at least 2 decimals.
 */
export function formatDecimalString(value: string | null | undefined): string {
  const raw = (value ?? '').trim()
  const m = /^(-?)(\d*)(?:\.(\d*))?$/.exec(raw)
  if (!m) return '0.00'
  const sign = m[1]
  const int = (m[2] || '0').replace(/^0+(?=\d)/, '')
  let frac = (m[3] ?? '').replace(/0+$/, '')
  if (frac.length < 2) frac = frac.padEnd(2, '0')
  const grouped = int.replace(/\B(?=(\d{3})+(?!\d))/g, ',')
  const isZero = /^0*$/.test(int) && /^0*$/.test(frac)
  return `${isZero ? '' : sign}${grouped}.${frac}`
}

/** True when a decimal string is strictly greater than zero (no Number conversion). */
export function isPositiveDecimal(value: string | null | undefined): boolean {
  return /^\+?\d*\.?\d*$/.test((value ?? '').trim()) && /[1-9]/.test(value ?? '')
}
