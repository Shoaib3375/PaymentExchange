import { formatDecimalString, isPositiveDecimal } from '@/lib/format'

describe('formatDecimalString', () => {
  it.each([
    ['1234.50000000', '1,234.50'],
    ['0.00012345', '0.00012345'],
    ['1000.00000000', '1,000.00'],
    ['0', '0.00'],
    ['', '0.00'],
    ['12', '12.00'],
    ['1234567.1', '1,234,567.10'],
    ['-5.5', '-5.50'],
    ['not-a-number', '0.00'],
  ])('formats %p as %p', (input, expected) => {
    expect(formatDecimalString(input)).toBe(expected)
  })

  it('handles undefined and null', () => {
    expect(formatDecimalString(undefined)).toBe('0.00')
    expect(formatDecimalString(null)).toBe('0.00')
  })

  it('keeps very large integer parts exact (no Number conversion)', () => {
    expect(formatDecimalString('123456789012345678901.12345678')).toBe('123,456,789,012,345,678,901.12345678')
  })
})

describe('isPositiveDecimal', () => {
  it.each([
    ['0.5', true],
    ['1000.00000000', true],
    ['0.00000001', true],
    ['0', false],
    ['0.00000000', false],
    ['', false],
    ['-1', false],
    [undefined, false],
  ])('%p -> %p', (input, expected) => {
    expect(isPositiveDecimal(input as string | undefined)).toBe(expected)
  })
})
