import { act, fireEvent, render, screen } from '@testing-library/react'
import { QuoteTimer } from '@/components/private-send/QuoteTimer'

describe('QuoteTimer', () => {
  it('shows m:ss and refreshes on click', () => {
    const onRefresh = jest.fn()
    render(<QuoteTimer secondsLeft={90} onRefresh={onRefresh} />)
    expect(screen.getByTestId('ps-countdown')).toHaveTextContent('1:30')
    fireEvent.click(screen.getByRole('button', { name: 'Refresh quote' }))
    expect(onRefresh).toHaveBeenCalledTimes(1)
  })

  it('speaks only at the set moments', () => {
    const { rerender } = render(<QuoteTimer secondsLeft={75} onRefresh={() => {}} />)
    const live = () => screen.getByRole('status').textContent
    expect(live()).toBe('')
    rerender(<QuoteTimer secondsLeft={60} onRefresh={() => {}} />)
    expect(live()).toBe('Quote expires in 60 seconds.')
    rerender(<QuoteTimer secondsLeft={59} onRefresh={() => {}} />)
    expect(live()).toBe('Quote expires in 60 seconds.')
    rerender(<QuoteTimer secondsLeft={0} onRefresh={() => {}} />)
    expect(live()).toBe('Quote expired. Refresh to continue.')
  })

  it('shows the expired state with the refresh button', () => {
    render(<QuoteTimer secondsLeft={0} onRefresh={() => {}} />)
    expect(screen.getByTestId('ps-countdown')).toHaveTextContent('Expired')
    expect(screen.getByText(/has expired/i)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Refresh quote' })).toBeEnabled()
  })

  it('disables the button while refreshing', () => {
    render(<QuoteTimer secondsLeft={10} refreshing onRefresh={() => {}} />)
    expect(screen.getByRole('button', { name: 'Refreshing…' })).toBeDisabled()
    act(() => {})
  })
})
