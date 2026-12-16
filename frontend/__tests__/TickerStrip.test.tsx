import { render } from '@testing-library/react'
import TickerStrip from '@/components/shared/TickerStrip'
import * as hooks from '@/lib/hooks'

jest.mock('@/lib/hooks', () => ({ useMarketTicker: jest.fn() }))
const m = hooks as unknown as Record<string, jest.Mock>

const item = (over: Record<string, unknown> = {}) => ({
  pair: 'BTC / USD', base: 'BTC', quote: 'USD', rate: '64120.12345678',
  change_24h: 1.84, updated_at: null, ...over,
})

describe('TickerStrip', () => {
  it('renders an empty placeholder while loading', () => {
    m.useMarketTicker.mockReturnValue({ data: undefined, isLoading: true })
    const { container } = render(<TickerStrip />)
    expect(container.textContent).toBe('')
    expect(container.firstChild).not.toBeNull()
  })

  it('renders formatted rate, arrow and percentage', () => {
    m.useMarketTicker.mockReturnValue({ data: [item()], isLoading: false })
    const { container } = render(<TickerStrip />)
    expect(container.textContent).toContain('BTC / USD')
    expect(container.textContent).toContain('64,120')
    expect(container.textContent).toContain('▲ 1.84%')
  })

  it('shows the rate only when change is null', () => {
    m.useMarketTicker.mockReturnValue({ data: [item({ pair: 'USD / EUR', rate: '0.86206897', change_24h: null })], isLoading: false })
    const { container } = render(<TickerStrip />)
    expect(container.textContent).toContain('0.8621')
    expect(container.textContent).not.toMatch(/[▲▼—]/)
    expect(container.textContent).not.toContain('%')
  })

  it('renders nothing without data and never shows the old hardcoded values', () => {
    m.useMarketTicker.mockReturnValue({ data: [], isLoading: false })
    const { container } = render(<TickerStrip />)
    expect(container.firstChild).toBeNull()

    m.useMarketTicker.mockReturnValue({ data: undefined, isLoading: false })
    const r = render(<TickerStrip />)
    expect(r.container.firstChild).toBeNull()
    expect(document.body.textContent).not.toMatch(/3,412|64,120/)
  })
})
