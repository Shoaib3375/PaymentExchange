import { render as rtlRender, screen } from '@testing-library/react'
import { PayInInstructions } from '@/components/private-send/PayInInstructions'
import { TransferStatusView } from '@/components/private-send/TransferStatusView'
import type { PsTransfer } from '@/lib/privateSend/types'
import { assetsWrapper, PAYIN, PAYIN_ADDRESS, RECIPIENT, transfer } from './fixtures'

const render = (ui: React.ReactElement) => rtlRender(ui, { wrapper: assetsWrapper() })

// Stub the QR renderer so the encoded value can be read back. The real component is covered in PayInInstructions.test.tsx.
jest.mock('qrcode.react', () => ({
  QRCodeSVG: ({ value, ...rest }: { value: string } & Record<string, unknown>) => (
    <svg data-value={value} data-testid={rest['data-testid'] as string} aria-label={rest['aria-label'] as string} />
  ),
}))

describe('Pay-in QR value', () => {
  it('encodes exactly the plain pay-in address', () => {
    render(<PayInInstructions payin={PAYIN} />)
    expect(screen.getByTestId('ps-payin-qr')).toHaveAttribute('data-value', PAYIN_ADDRESS)
  })

  it('encodes the trimmed address when the server pads it', () => {
    render(<PayInInstructions payin={{ ...PAYIN, address: `  ${PAYIN_ADDRESS} ` }} />)
    expect(screen.getByTestId('ps-payin-qr')).toHaveAttribute('data-value', PAYIN_ADDRESS)
  })

  it('never encodes the memo, amount or a payment URI', () => {
    render(<PayInInstructions payin={{ ...PAYIN, extra_id: '555123' }} />)
    const value = screen.getByTestId('ps-payin-qr').getAttribute('data-value') ?? ''
    expect(value).toBe(PAYIN_ADDRESS)
    expect(value).not.toContain('555123')
    expect(value).not.toContain(PAYIN.amount)
    expect(value).not.toContain(':')
    expect(screen.getByTestId('ps-payin-memo')).toHaveTextContent('555123')
    expect(screen.getByRole('button', { name: 'Copy memo' })).toBeInTheDocument()
  })

  it('uses the pay-in address and not the recipient address in the transfer view', () => {
    const t = { ...transfer('awaiting_deposit', { payin: PAYIN }), recipient_address: RECIPIENT } as unknown as PsTransfer
    const { container } = render(<TransferStatusView transfer={t} />)
    const qr = screen.getByTestId('ps-payin-qr')
    expect(qr).toHaveAttribute('data-value', PAYIN_ADDRESS)
    expect(container.querySelector(`[data-value="${RECIPIENT}"]`)).toBeNull()
    expect(container.innerHTML).not.toContain(RECIPIENT)
  })
})
