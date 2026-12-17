import { fireEvent, render as rtlRender, screen, act } from '@testing-library/react'
import { PayInInstructions } from '@/components/private-send/PayInInstructions'
import { ASSETS, assetsWrapper, PAYIN, PAYIN_ADDRESS } from './fixtures'

const render = (ui: React.ReactElement) => rtlRender(ui, { wrapper: assetsWrapper() })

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

  it('draws an accessible QR code of the deposit address with its caption', () => {
    render(<PayInInstructions payin={PAYIN} />)
    const qr = screen.getByTestId('ps-payin-qr')
    expect(qr.tagName.toLowerCase()).toBe('svg')
    expect(qr).toHaveAttribute('role', 'img')
    expect(qr.getAttribute('aria-label')).toMatch(/USDT/)
    expect(qr.getAttribute('aria-label')).toMatch(/Tron/)
    expect(screen.getByText('Scan to get the deposit address')).toBeInTheDocument()
    expect(screen.getByTestId('ps-payin-qr-caption')).toHaveTextContent('USDT on Tron (TRX)')
  })

  it.each(['', '   '])('hides the QR code when the address is missing (%j) and still renders the block', (address) => {
    render(<PayInInstructions payin={{ ...PAYIN, address }} />)
    expect(screen.queryByTestId('ps-payin-qr')).toBeNull()
    expect(screen.queryByText('Scan to get the deposit address')).toBeNull()
    expect(screen.getByRole('heading', { name: 'Deposit address (pay-in)' })).toBeInTheDocument()
    expect(screen.getByTestId('ps-payin-amount')).toHaveTextContent('101.01000000 USDT')
  })

  it('warns that the memo is not in the QR code', () => {
    render(<PayInInstructions payin={{ ...PAYIN, extra_id: '555123' }} />)
    expect(screen.getByTestId('ps-payin-memo-warning')).toHaveTextContent('The QR code holds only the address.')
    expect(screen.getByTestId('ps-payin-qr')).toBeInTheDocument()
  })

  it('shows no memo warning without a memo', () => {
    render(<PayInInstructions payin={PAYIN} />)
    expect(screen.queryByTestId('ps-payin-memo-warning')).toBeNull()
  })

  it('shows the coin image from the assets list for the pay-in asset', () => {
    const { container } = render(<PayInInstructions payin={PAYIN} />)
    expect(container.querySelector('img')).toHaveAttribute('src', ASSETS.data[0].image_url)
  })

  it('falls back to the letter badge when the asset has no image', () => {
    const { container } = render(<PayInInstructions payin={{ ...PAYIN, asset: 'XRP', network: 'XRP' }} />)
    expect(container.querySelector('img')).toBeNull()
  })
})
