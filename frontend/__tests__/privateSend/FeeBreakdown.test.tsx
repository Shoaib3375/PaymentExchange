import { render, screen } from '@testing-library/react'
import { FeeBreakdown } from '@/components/private-send/FeeBreakdown'
import { FEE_BLOCKED, FEE_WARNING } from '@/lib/privateSend/copy'
import { FEE_OK, quote } from './fixtures'

describe('FeeBreakdown', () => {
  it('shows the amounts as sent by the server and the thresholds', () => {
    render(<FeeBreakdown quote={quote()} />)
    expect(screen.getByTestId('ps-receive')).toHaveTextContent('100 USDT')
    expect(screen.getByTestId('ps-deposit')).toHaveTextContent('101.01 USDT')
    expect(screen.getByTestId('ps-fee')).toHaveTextContent('1.01 USDT (1.01%)')
    expect(screen.getByTestId('ps-fee-level')).toHaveTextContent('Fee OK')
    expect(screen.getByText(/Warning at 5%, blocked at 15%/)).toBeInTheDocument()
    expect(screen.queryByRole('button')).toBeNull()
  })

  it('flags a high fee', () => {
    render(<FeeBreakdown quote={quote({ fee: { ...FEE_OK, level: 'warning', percent: '10.01' } })} />)
    expect(screen.getByTestId('ps-fee-level')).toHaveTextContent('High fee')
    expect(screen.getByText(FEE_WARNING)).toBeInTheDocument()
  })

  it('blocks a fee over the limit with an alert', () => {
    render(<FeeBreakdown quote={quote({ fee: { ...FEE_OK, level: 'block', percent: '20' } })} />)
    expect(screen.getByTestId('ps-fee-blocked')).toHaveTextContent(FEE_BLOCKED)
    expect(screen.getByRole('alert')).toBeInTheDocument()
  })

  it('shows the provider warning as a note', () => {
    render(<FeeBreakdown quote={quote({ provider_warning: 'Rates can move.' })} />)
    expect(screen.getByRole('note')).toHaveTextContent('Rates can move.')
  })
})
