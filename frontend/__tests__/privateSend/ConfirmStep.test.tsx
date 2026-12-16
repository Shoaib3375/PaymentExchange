import { fireEvent, render as rtlRender, screen } from '@testing-library/react'
import { ConfirmStep } from '@/components/private-send/ConfirmStep'
import { EMPTY_RECIPIENT } from '@/components/private-send/RecipientStep'
import type { QuoteStatus } from '@/lib/privateSend/useQuoteSession'
import { assetsWrapper, FEE_OK, quote, RECIPIENT } from './fixtures'

const render = (ui: React.ReactElement) => rtlRender(ui, { wrapper: assetsWrapper() })

function setup(over: Partial<React.ComponentProps<typeof ConfirmStep>> = {}) {
  const props: React.ComponentProps<typeof ConfirmStep> = {
    quote: quote(),
    status: 'ready' as QuoteStatus,
    secondsLeft: 100,
    quoteTtl: 120,
    values: { ...EMPTY_RECIPIENT, address: RECIPIENT },
    submitting: false,
    error: null,
    headingRef: { current: null },
    onRefresh: jest.fn(),
    onBack: jest.fn(),
    onConfirm: jest.fn(),
    ...over,
  }
  render(<ConfirmStep {...props} />)
  return props
}
const confirm = () => screen.getByRole('button', { name: /Confirm and send|Creating|Refreshing quote/ })

describe('ConfirmStep', () => {
  it('shows the full recipient address as the recipient and the amount to send', () => {
    setup()
    expect(screen.getByTestId('ps-confirm-address')).toHaveTextContent(RECIPIENT.slice(0, 4))
    expect(screen.getByTestId('ps-confirm-address').textContent?.replace(/\s/g, '')).toBe(RECIPIENT)
    expect(screen.getByText(/Recipient address \(where USDT on Tron is delivered\)/)).toBeInTheDocument()
    expect(screen.getByTestId('ps-confirm-send')).toHaveTextContent('101.01 USDT')
  })

  it('needs the terms box before it confirms', () => {
    const p = setup()
    expect(confirm()).toBeDisabled()
    fireEvent.click(screen.getByLabelText(/cannot be reversed/i))
    expect(confirm()).toBeEnabled()
    fireEvent.click(confirm())
    expect(p.onConfirm).toHaveBeenCalledWith(false)
  })

  it('needs the fee box as well when the fee is high', () => {
    const p = setup({ quote: quote({ fee: { ...FEE_OK, level: 'warning', percent: '10' } }) })
    fireEvent.click(screen.getByLabelText(/cannot be reversed/i))
    expect(confirm()).toBeDisabled()
    fireEvent.click(screen.getByLabelText(/accept it/i))
    fireEvent.click(confirm())
    expect(p.onConfirm).toHaveBeenCalledWith(true)
  })

  it('has no way forward when the fee is blocked', () => {
    setup({ quote: quote({ fee: { ...FEE_OK, level: 'block', percent: '20' } }) })
    fireEvent.click(screen.getByLabelText(/cannot be reversed/i))
    expect(confirm()).toBeDisabled()
  })

  it('does not confirm an expired quote and offers a refresh', () => {
    const p = setup({ status: 'expired', secondsLeft: 0 })
    fireEvent.click(screen.getByLabelText(/cannot be reversed/i))
    expect(confirm()).toBeDisabled()
    fireEvent.click(screen.getByRole('button', { name: 'Refresh quote' }))
    expect(p.onRefresh).toHaveBeenCalled()
  })

  it('offers Try again after a network error, which posts again', () => {
    const p = setup({ error: { message: 'We could not confirm the request.', kind: 'network' } })
    fireEvent.click(screen.getByLabelText(/cannot be reversed/i))
    expect(screen.getByRole('alert')).toHaveTextContent('We could not confirm')
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }))
    expect(p.onConfirm).toHaveBeenCalledWith(false)
  })

  it('moves focus to the error when one appears', () => {
    setup({ error: { message: 'Quote expired.', kind: 'quote_stale' } })
    expect(screen.getByTestId('ps-recipient-error')).toHaveFocus()
  })
})
