import { fireEvent, render, screen, act } from '@testing-library/react'
import { PayInInstructions } from '@/components/private-send/PayInInstructions'
import { PAYIN, PAYIN_ADDRESS } from './fixtures'

describe('PayInInstructions', () => {
  it('labels the block as the pay-in and shows asset, network, exact amount and address', () => {
    render(<PayInInstructions payin={PAYIN} deadline="2030-01-02T00:00:00Z" />)
    expect(screen.getByRole('heading', { name: 'Deposit address (pay-in)' })).toBeInTheDocument()
    expect(screen.getByText(/Pay-in: send here/i)).toBeInTheDocument()
    expect(screen.getByTestId('ps-payin-network')).toHaveTextContent('Tron (TRX)')
    expect(screen.getByTestId('ps-payin-amount')).toHaveTextContent('101.01000000 USDT')
    expect(screen.getByTestId('ps-payin-address')).toHaveTextContent(PAYIN_ADDRESS)
    expect(screen.getByText(/Send only USDT on Tron/)).toBeInTheDocument()
  })

  it('shows the memo with a copy button when there is one', () => {
    render(<PayInInstructions payin={{ ...PAYIN, extra_id: '555123' }} />)
    expect(screen.getByTestId('ps-payin-memo')).toHaveTextContent('555123')
    expect(screen.getByRole('button', { name: 'Copy memo' })).toBeInTheDocument()
  })

  it('copies the address and says so', async () => {
    const writeText = jest.fn().mockResolvedValue(undefined)
    Object.assign(navigator, { clipboard: { writeText } })
    render(<PayInInstructions payin={PAYIN} />)
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Copy address' }))
    })
    expect(writeText).toHaveBeenCalledWith(PAYIN_ADDRESS)
    expect(screen.getByText('Copied')).toBeInTheDocument()
  })

  it('draws no QR code', () => {
    const { container } = render(<PayInInstructions payin={PAYIN} />)
    expect(container.querySelector('canvas, svg[data-qr], img')).toBeNull()
  })
})
