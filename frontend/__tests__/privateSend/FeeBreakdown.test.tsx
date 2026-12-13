import { fireEvent, render, screen } from '@testing-library/react'
import { FeeBreakdown } from '@/components/private-send/FeeBreakdown'
import type { PsFee } from '@/lib/privateSend/types'

const NOW = Date.parse('2030-01-01T00:00:00Z')

function quote(level: PsFee['level'], expiresInSeconds = 90) {
  return {
    asset: 'USDT',
    network: 'TRX',
    receive_amount: '100.00000000',
    deposit_amount: '110.01336500',
    expires_at: new Date(NOW + expiresInSeconds * 1000).toISOString(),
    provider_warning: null,
    fee: { amount: '10.01336500', percent: '10.013365', level, warn_threshold_percent: '5', block_threshold_percent: '15' },
  }
}

describe('FeeBreakdown', () => {
  it('shows the amounts as the server sent them (decimal strings, unchanged)', () => {
    render(<FeeBreakdown quote={quote('ok')} onContinue={() => {}} now={() => NOW} />)
    expect(screen.getByTestId('ps-receive')).toHaveTextContent('100.00000000 USDT')
    expect(screen.getByTestId('ps-deposit')).toHaveTextContent('110.01336500 USDT')
    expect(screen.getByTestId('ps-fee')).toHaveTextContent('10.01336500 USDT (10.013365%)')
    expect(screen.getByTestId('ps-countdown')).toHaveTextContent('1:30')
  })

  it('lets an ok-level fee continue without acknowledgement', () => {
    const onContinue = jest.fn()
    render(<FeeBreakdown quote={quote('ok')} onContinue={onContinue} now={() => NOW} />)
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }))
    expect(onContinue).toHaveBeenCalledWith(false)
  })

  it('needs the acknowledgement box for a warning-level fee', () => {
    const onContinue = jest.fn()
    render(<FeeBreakdown quote={quote('warning')} onContinue={onContinue} now={() => NOW} />)
    const button = screen.getByRole('button', { name: 'Continue' })
    expect(screen.getByRole('alert')).toHaveTextContent(/higher than usual/i)
    expect(button).toBeDisabled()
    fireEvent.click(button)
    expect(onContinue).not.toHaveBeenCalled()

    fireEvent.click(screen.getByLabelText(/I have seen the fee and accept it/i))
    expect(button).toBeEnabled()
    fireEvent.click(button)
    expect(onContinue).toHaveBeenCalledWith(true)
  })

  it('offers no way forward for a blocked fee', () => {
    const onContinue = jest.fn()
    render(<FeeBreakdown quote={quote('block')} onContinue={onContinue} now={() => NOW} />)
    expect(screen.getByTestId('ps-fee-blocked')).toHaveTextContent(/too high/i)
    expect(screen.getByRole('button', { name: 'Continue' })).toBeDisabled()
    expect(screen.queryByLabelText(/accept it/i)).toBeNull()
  })

  it('disables continue once the quote has expired', () => {
    render(<FeeBreakdown quote={quote('ok', 0)} onContinue={() => {}} now={() => NOW} />)
    expect(screen.getByTestId('ps-countdown')).toHaveTextContent('expired')
    expect(screen.getByRole('button', { name: 'Continue' })).toBeDisabled()
  })

  it('shows a provider warning when there is one', () => {
    render(<FeeBreakdown quote={{ ...quote('ok'), provider_warning: 'Rates move quickly.' }} onContinue={() => {}} now={() => NOW} />)
    expect(screen.getByRole('note')).toHaveTextContent('Rates move quickly.')
  })
})
