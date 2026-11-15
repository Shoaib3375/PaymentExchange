import { validateAddress, addressFamily } from '@/lib/address'
import { assetDisplay } from '@/lib/utils'
import { saveGuestToken, getGuestToken, getLatestGuestOrder, clearGuestOrder } from '@/lib/guestOrderStore'

const currencies = [
  { code: 'ETH-ERC20', display_code: 'ETH', network_label: 'Ethereum' },
  { code: 'ETH-ARB', display_code: 'ETH-ARB', network_label: null },
  { code: 'USDT-ERC20', display_code: 'USDT-ERC20', network_label: null },
  { code: 'BTC', display_code: 'BTC', network_label: null },
]

describe('assetDisplay', () => {
  it('shows native ETH as ETH with an Ethereum badge', () => {
    expect(assetDisplay('ETH-ERC20', currencies)).toEqual({ ticker: 'ETH', badge: 'Ethereum' })
  })
  it('shows real tokens as ticker plus network badge', () => {
    expect(assetDisplay('USDT-ERC20', currencies)).toEqual({ ticker: 'USDT', badge: 'ERC20' })
    expect(assetDisplay('ETH-ARB', currencies)).toEqual({ ticker: 'ETH', badge: 'ARB' })
  })
  it('leaves plain coins without a badge', () => {
    expect(assetDisplay('BTC', currencies)).toEqual({ ticker: 'BTC', badge: null })
    expect(assetDisplay(null)).toEqual({ ticker: '', badge: null })
  })
})

describe('validateAddress', () => {
  it('classifies assets by network', () => {
    expect(addressFamily('ETH-ERC20')).toBe('evm')
    expect(addressFamily('USDT-TRC20')).toBe('tron')
    expect(addressFamily('BTC')).toBe('btc')
    expect(addressFamily('DOGE')).toBe('generic')
  })
  it('accepts well-formed addresses', () => {
    expect(validateAddress('ETH-ERC20', '0x' + '1'.repeat(40))).toBeNull()
    expect(validateAddress('BTC', 'bc1qar0srrr7xfkvy5l643lydnw9re59gtzzwf5mdq')).toBeNull()
    expect(validateAddress('USDT-TRC20', 'TLsV52sRDL79HXGGm9yzwKibb6BeruhUzy')).toBeNull()
    expect(validateAddress('ETH-ERC20', '')).toBeNull()
  })
  it('rejects the wrong network and mentions it', () => {
    expect(validateAddress('ETH-ERC20', 'TLsV52sRDL79HXGGm9yzwKibb6BeruhUzy', 'Ethereum')).toMatch(/EVM address.*Ethereum/)
    expect(validateAddress('BTC', '0x' + '1'.repeat(40))).toMatch(/Bitcoin/)
  })
})

describe('guestOrderStore', () => {
  beforeEach(() => window.sessionStorage.clear())
  it('stores tokens by order id and tracks the latest order', () => {
    saveGuestToken('order-1', 'tok-1')
    saveGuestToken('order-2', 'tok-2')
    expect(getGuestToken('order-1')).toBe('tok-1')
    expect(getLatestGuestOrder()).toEqual({ orderId: 'order-2', token: 'tok-2' })
    clearGuestOrder('order-2')
    expect(getLatestGuestOrder()).toBeNull()
    expect(getGuestToken('order-1')).toBe('tok-1')
  })
  it('is sessionStorage only', () => {
    saveGuestToken('o', 't')
    expect(window.localStorage.getItem('guest-live-order')).toBeNull()
    expect(window.sessionStorage.getItem('guest-live-order')).toContain('"o":"t"')
  })
})
