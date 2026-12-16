import { formatTickerRate, tickerChange } from '@/lib/ticker'

describe('formatTickerRate', () => {
  it('uses 0 dp with separators for large rates', () => {
    expect(formatTickerRate('64120.12345678')).toBe('64,120')
    expect(formatTickerRate('3412.5')).toBe('3,413')
  })
  it('uses 2 dp for 100-999', () => {
    expect(formatTickerRate('157.4200')).toBe('157.42')
  })
  it('uses 4 dp below 100', () => {
    expect(formatTickerRate('0.86206897')).toBe('0.8621')
    expect(formatTickerRate('0.9241')).toBe('0.9241')
  })
})

describe('tickerChange', () => {
  it('is null when there is no data', () => {
    expect(tickerChange(null)).toBeNull()
  })
  it('maps up, down and flat', () => {
    expect(tickerChange(1.84)).toEqual({ dir: '▲', pct: '1.84%', color: 'text-emerald' })
    expect(tickerChange(-0.08)).toEqual({ dir: '▼', pct: '0.08%', color: 'text-brick' })
    expect(tickerChange(0)).toEqual({ dir: '—', pct: '0.00%', color: 'text-gold' })
  })
})
