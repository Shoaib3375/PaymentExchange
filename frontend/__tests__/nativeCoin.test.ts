import { currencyLabel, findNativeCurrency } from '@/lib/utils'

const list = [
  { code: 'ETH-ARB', display_code: 'ETH-ARB' },
  { code: 'ETH-ERC20', display_code: 'ETH' },
  { code: 'USDT-ERC20', display_code: 'USDT-ERC20' },
  { code: 'BTC' },
]

describe('native coin helpers', () => {
  it('finds ETH-ERC20 for raw ETH', () => {
    expect(findNativeCurrency(list, 'ETH')?.code).toBe('ETH-ERC20')
    expect(findNativeCurrency(list, 'eth')?.code).toBe('ETH-ERC20')
  })
  it('does not match L2 variants or plain codes', () => {
    expect(findNativeCurrency(list, 'ETH-ARB')).toBeNull()
    expect(findNativeCurrency(list, 'BTC')).toBeNull()
  })
  it('labels ETH-ERC20 as ETH', () => {
    expect(currencyLabel(list[1])).toBe('ETH')
  })
  it('keeps ETH-ARB and USDT-ERC20 labels unchanged', () => {
    expect(currencyLabel(list[0])).toBe('ETH-ARB')
    expect(currencyLabel(list[2])).toBe('USDT-ERC20')
    expect(currencyLabel(list[3])).toBe('BTC')
  })
})
