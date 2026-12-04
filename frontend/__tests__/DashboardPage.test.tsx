import { render, screen, within } from '@testing-library/react'
import DashboardPage from '@/app/(app)/dashboard/page'
import * as hooks from '@/lib/hooks'

jest.mock('@/lib/hooks', () => ({
  useWallets: jest.fn(),
  useExchangeRequests: jest.fn(),
  useNotifications: jest.fn(),
  useOrders: jest.fn(),
}))
jest.mock('@/lib/stores/authStore', () => ({
  useAuthStore: (sel: (s: unknown) => unknown) => sel({ user: { name: 'Jane Doe', kyc_status: 'Approved' } }),
}))

const m = hooks as unknown as Record<string, jest.Mock>

function mockData(opts: { wallets?: unknown[]; exchanges?: unknown[] }) {
  m.useWallets.mockReturnValue({ data: opts.wallets ?? [], isLoading: false })
  m.useExchangeRequests.mockReturnValue({ data: { data: opts.exchanges ?? [], meta: { total: (opts.exchanges ?? []).length } } })
  m.useNotifications.mockReturnValue({ data: [] })
  m.useOrders.mockReturnValue({ data: [] })
}

const ex = (id: number, status: string) => ({
  id, status, amount: '1', created_at: '2026-01-01T00:00:00Z',
  from_currency: { code: 'BTC' }, to_currency: { code: 'USDT' },
})

function cardValue(title: string): string {
  const card = screen.getByText(title).closest('div') as HTMLElement
  return within(card).getByText(/^\d+$/).textContent ?? ''
}

describe('DashboardPage', () => {
  it('counts lowercase backend statuses in the Pending and Completed cards', () => {
    mockData({ exchanges: [ex(1, 'pending'), ex(2, 'pending'), ex(3, 'completed')] })
    render(<DashboardPage />)
    expect(cardValue('Pending Exchange')).toBe('2')
    expect(cardValue('Completed Exchange')).toBe('1')
  })

  it('shows each wallet separately with no USD equivalent or fake trend', () => {
    mockData({
      wallets: [
        { id: 1, currency: 'BTC', balance: '0.50000000', frozen: false },
        { id: 2, currency: 'USDT', balance: '1000.00000000', frozen: false },
      ],
    })
    const { container } = render(<DashboardPage />)
    expect(screen.getByText('Wallet Balances')).toBeInTheDocument()
    expect(screen.getByText('0.50')).toBeInTheDocument()
    expect(screen.getByText('1,000.00')).toBeInTheDocument()
    expect(container.textContent).not.toMatch(/USD equiv/i)
    expect(container.textContent).not.toContain('3.2%')
    expect(container.textContent).not.toContain('▲')
  })

  it('limits balance rows and links to the rest', () => {
    const wallets = ['AAA', 'BBB', 'CCC', 'DDD', 'EEE', 'FFF'].map((c, i) => ({ id: i, currency: c, balance: '1.00000000', frozen: false }))
    mockData({ wallets })
    render(<DashboardPage />)
    expect(screen.getByText('+2 more')).toBeInTheDocument()
  })

  it('shows an empty state when there are no wallets', () => {
    mockData({ wallets: [] })
    render(<DashboardPage />)
    expect(screen.getByText(/No wallets yet\./)).toBeInTheDocument()
  })
})
