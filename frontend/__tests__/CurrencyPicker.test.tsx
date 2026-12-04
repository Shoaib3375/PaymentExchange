import { render, screen, fireEvent } from '@testing-library/react'
import CurrencyPicker from '@/components/shared/CurrencyPicker'
import type { Currency } from '@/lib/types'

const currencies: Currency[] = [
  { id: 1, code: 'USD',  name: 'US Dollar', symbol: '$', type: 'fiat',       wallet_id: 'usd-wallet',  rate_to_base: 1,     reserve: 1000, available_for_sell: true, available_for_buy: true, show_rate: true, auto_rate_update: false, percent_decrease_for_buy: 0, percent_increase_for_sell: 0, add_automatic_rate: 0, decimal_places: 2, min_buy: 1,     max_buy: 10000, buy_fixed_charge: 0, buy_percent_charge: 0, min_sell: 1,     max_sell: 10000, sell_fixed_charge: 0, sell_percent_charge: 0, status: 'active' },
  { id: 2, code: 'BTC',  name: 'Bitcoin',   symbol: '₿', type: 'crypto',     wallet_id: 'btc-wallet',  rate_to_base: 60000, reserve: 10,   available_for_sell: true, available_for_buy: true, show_rate: true, auto_rate_update: true,  percent_decrease_for_buy: 0, percent_increase_for_sell: 0, add_automatic_rate: 0, decimal_places: 8, min_buy: 0.001, max_buy: 1,     buy_fixed_charge: 0, buy_percent_charge: 0, min_sell: 0.001, max_sell: 1,     sell_fixed_charge: 0, sell_percent_charge: 0, status: 'active' },
  { id: 3, code: 'USDT', name: 'Tether',    symbol: '₮', type: 'stablecoin', wallet_id: 'usdt-wallet', rate_to_base: 1,     reserve: 5000, available_for_sell: true, available_for_buy: true, show_rate: true, auto_rate_update: false, percent_decrease_for_buy: 0, percent_increase_for_sell: 0, add_automatic_rate: 0, decimal_places: 2, min_buy: 1,     max_buy: 10000, buy_fixed_charge: 0, buy_percent_charge: 0, min_sell: 1,     max_sell: 10000, sell_fixed_charge: 0, sell_percent_charge: 0, status: 'active' },
]

const SEARCH_PLACEHOLDER = 'Name, ticker…'

function setup(value = 'USD', onChange = jest.fn()) {
  return { onChange, ...render(<CurrencyPicker currencies={currencies} value={value} onChange={onChange} />) }
}

describe('CurrencyPicker', () => {
  it('renders selected currency code', () => {
    setup('USD')
    expect(screen.getByText('USD')).toBeInTheDocument()
  })

  it('renders optional label', () => {
    render(<CurrencyPicker currencies={currencies} value="USD" onChange={jest.fn()} label="From" />)
    expect(screen.getByText('From')).toBeInTheDocument()
  })

  it('dropdown is closed by default', () => {
    setup()
    expect(screen.queryByPlaceholderText(SEARCH_PLACEHOLDER)).not.toBeInTheDocument()
  })

  it('opens dropdown on button click', () => {
    setup()
    fireEvent.click(screen.getByRole('button'))
    expect(screen.getByPlaceholderText(SEARCH_PLACEHOLDER)).toBeInTheDocument()
  })

  it('lists all currencies when open', () => {
    setup()
    fireEvent.click(screen.getByRole('button'))
    expect(screen.getByText('US Dollar')).toBeInTheDocument()
    expect(screen.getByText('Bitcoin')).toBeInTheDocument()
    expect(screen.getByText('Tether')).toBeInTheDocument()
  })

  it('filters by search query', () => {
    setup()
    fireEvent.click(screen.getByRole('button'))
    fireEvent.change(screen.getByPlaceholderText(SEARCH_PLACEHOLDER), { target: { value: 'bit' } })
    expect(screen.getByText('Bitcoin')).toBeInTheDocument()
    expect(screen.queryByText('US Dollar')).not.toBeInTheDocument()
  })

  it('calls onChange and closes dropdown when a currency is selected', () => {
    const { onChange } = setup()
    fireEvent.click(screen.getByRole('button'))
    fireEvent.click(screen.getByText('Bitcoin'))
    expect(onChange).toHaveBeenCalledWith('BTC')
    expect(screen.queryByPlaceholderText(SEARCH_PLACEHOLDER)).not.toBeInTheDocument()
  })

  it('filters by fiat category', () => {
    setup()
    fireEvent.click(screen.getByRole('button'))
    fireEvent.click(screen.getByText('Fiat'))
    expect(screen.getByText('US Dollar')).toBeInTheDocument()
    expect(screen.queryByText('Bitcoin')).not.toBeInTheDocument()
    expect(screen.queryByText('Tether')).not.toBeInTheDocument()
  })

  it('filters by stable category', () => {
    setup()
    fireEvent.click(screen.getByRole('button'))
    fireEvent.click(screen.getByText('Stable'))
    expect(screen.getByText('Tether')).toBeInTheDocument()
    expect(screen.queryByText('US Dollar')).not.toBeInTheDocument()
  })

  it('stable category hides crypto currencies', () => {
    setup()
    fireEvent.click(screen.getByRole('button'))
    fireEvent.click(screen.getByText('Stable'))
    expect(screen.queryByText('Bitcoin')).not.toBeInTheDocument()
  })

  it('filters by crypto category', () => {
    setup()
    fireEvent.click(screen.getByRole('button'))
    fireEvent.click(screen.getByText('Crypto'))
    expect(screen.getByText('Bitcoin')).toBeInTheDocument()
    expect(screen.queryByText('US Dollar')).not.toBeInTheDocument()
  })

  it('shows empty message when no currencies match', () => {
    setup()
    fireEvent.click(screen.getByRole('button'))
    fireEvent.change(screen.getByPlaceholderText(SEARCH_PLACEHOLDER), { target: { value: 'zzz' } })
    expect(screen.getByText('No currencies match.')).toBeInTheDocument()
  })

  it('closes dropdown on outside click', () => {
    setup()
    fireEvent.click(screen.getByRole('button'))
    expect(screen.getByPlaceholderText(SEARCH_PLACEHOLDER)).toBeInTheDocument()
    fireEvent.mouseDown(document.body)
    expect(screen.queryByPlaceholderText(SEARCH_PLACEHOLDER)).not.toBeInTheDocument()
  })
})
