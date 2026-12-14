import { announceAt, assetAddressCode, compareDecimal, formatCountdown, groupAddress, networkLabel, validateReceiveAmount, isTerminal, mayShowPayIn, refetchIntervalFor, secondsUntil, stateLabel, trimDecimal } from '@/lib/privateSend/format'
import { STATE_LABELS, STATE_MESSAGES } from '@/lib/privateSend/copy'
import { TRANSFER_STATES } from '@/lib/privateSend/types'

describe('refetchIntervalFor', () => {
  it('polls every 5 s while awaiting the deposit', () => {
    expect(refetchIntervalFor('create_requested')).toBe(5000)
    expect(refetchIntervalFor('awaiting_deposit')).toBe(5000)
  })

  it('polls every 10 s while the transfer is active', () => {
    for (const s of ['deposit_detected', 'processing', 'provider_review', 'payout_pending', 'refund_pending']) {
      expect(refetchIntervalFor(s)).toBe(10000)
    }
  })

  it('stops for every terminal state', () => {
    for (const s of ['completed', 'refunded', 'create_failed', 'abandoned']) {
      expect(refetchIntervalFor(s)).toBe(false)
      expect(isTerminal(s)).toBe(true)
    }
  })

  it('polls slowly for states only an operator or a late deposit can change', () => {
    for (const s of ['create_unknown', 'expired', 'failed']) expect(refetchIntervalFor(s)).toBe(30000)
  })

  it('has a rule for all 14 states', () => {
    expect(TRANSFER_STATES).toHaveLength(14)
    for (const s of TRANSFER_STATES) {
      expect(typeof refetchIntervalFor(s)).toMatch(/number|boolean/)
      expect(STATE_LABELS[s]).toBeTruthy()
      expect(STATE_MESSAGES[s]).toBeTruthy()
      expect(stateLabel(s)).toBe(STATE_LABELS[s])
    }
  })
})

describe('decimal helpers (no floats)', () => {
  it('trimDecimal keeps full precision and never rounds', () => {
    expect(trimDecimal('100.00000000')).toBe('100')
    expect(trimDecimal('110.01336500')).toBe('110.013365')
    expect(trimDecimal('0.00000001')).toBe('0.00000001')
    expect(trimDecimal('12345678901234567890.12345678')).toBe('12345678901234567890.12345678')
    expect(trimDecimal('abc')).toBe('abc')
  })

  it('compareDecimal compares exactly', () => {
    expect(compareDecimal('0.1', '0.10')).toBe(0)
    expect(compareDecimal('10', '9.99999999')).toBe(1)
    expect(compareDecimal('0.00000001', '0.00000002')).toBe(-1)
    expect(compareDecimal('100000', '99999.99999999')).toBe(1)
    expect(compareDecimal('007', '7')).toBe(0)
    expect(compareDecimal('0.1', '0.09999999999999999999')).toBe(1)
  })

  it('countdown helpers never go negative', () => {
    expect(secondsUntil('2000-01-01T00:00:00Z', Date.parse('2030-01-01T00:00:00Z'))).toBe(0)
    expect(secondsUntil('2030-01-01T00:01:40Z', Date.parse('2030-01-01T00:00:00Z'))).toBe(100)
    expect(secondsUntil(null)).toBe(0)
    expect(formatCountdown(95)).toBe('1:35')
    expect(formatCountdown(-5)).toBe('0:00')
  })
})

describe('mayShowPayIn', () => {
  it('is false for unconfirmed, failed and closed transfers', () => {
    for (const s of ['create_requested', 'create_unknown', 'create_failed', 'expired', 'abandoned', 'completed', 'refunded']) {
      expect(mayShowPayIn(s)).toBe(false)
    }
    expect(mayShowPayIn('awaiting_deposit')).toBe(true)
  })
})

describe('Private Send input helpers', () => {
  const usdt = { asset: 'USDT', min_receive: '5.00000000', max_receive: '100000' }
  it('validates the receive amount locally', () => {
    expect(validateReceiveAmount('100', usdt)).toBeNull()
    expect(validateReceiveAmount('4.99', usdt)).toBe('The minimum is 5 USDT.')
    expect(validateReceiveAmount('100001', usdt)).toBe('The maximum is 100000 USDT.')
    expect(validateReceiveAmount('1.123456789', usdt)).toMatch(/at most 8 decimal places/)
    expect(validateReceiveAmount('', usdt)).toMatch(/positive amount/)
    expect(validateReceiveAmount('007', usdt)).toMatch(/positive amount/)
    expect(validateReceiveAmount('5', undefined)).toBe('Choose an asset.')
  })
  it('names networks and builds the address-check code', () => {
    expect(networkLabel('TRX')).toBe('Tron')
    expect(networkLabel('ABC')).toBe('ABC')
    expect(assetAddressCode('BTC', 'BTC')).toBe('BTC')
    expect(assetAddressCode('ETH', 'ETH')).toBe('ETH')
    expect(assetAddressCode('USDT', 'TRX')).toBe('USDT-TRX')
  })
  it('groups an address for display and announces the countdown at set moments only', () => {
    expect(groupAddress('ABCDEFGHIJ')).toBe('ABCD EFGH IJ')
    expect([61, 60, 45, 30, 10, 5, 0].filter(announceAt)).toEqual([60, 30, 10, 0])
  })
})
