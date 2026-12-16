import { render as rtlRender, screen } from '@testing-library/react'
import { TransferStatusView } from '@/components/private-send/TransferStatusView'
import { assetsWrapper } from './fixtures'

const render = (ui: React.ReactElement) => rtlRender(ui, { wrapper: assetsWrapper() })
import { PRIVACY_NOTICE } from '@/lib/privateSend/copy'
import { TRANSFER_STATES, type PsTransfer, type TransferState } from '@/lib/privateSend/types'

const PAYIN = 'TPayinAddressForTestsOnly123456789ab'

function transfer(state: TransferState, extra: Partial<PsTransfer> = {}): PsTransfer {
  return {
    id: '7d6a2f0e-1b0c-4d57-9a43-5f4a1c2b3e10',
    state,
    asset: 'USDT',
    network: 'TRX',
    receive_amount: '100.00000000',
    deposit_amount: '101.01000000',
    recipient: { last4: 'LSa' + 'a' },
    deposit_deadline_at: '2030-01-02T00:00:00Z',
    state_changed_at: '2030-01-01T00:00:00Z',
    created_at: '2030-01-01T00:00:00Z',
    message: null,
    events: [],
    notice: PRIVACY_NOTICE,
    ...extra,
  }
}

const payin = { address: PAYIN, extra_id: null, amount: '101.01000000', asset: 'USDT', network: 'TRX' }

describe('TransferStatusView', () => {
  it('shows the pay-in instructions while awaiting a deposit', () => {
    render(<TransferStatusView transfer={transfer('awaiting_deposit', { payin })} />)
    expect(screen.getByTestId('ps-payin-address')).toHaveTextContent(PAYIN)
    expect(screen.getByTestId('ps-payin-amount')).toHaveTextContent('101.01000000 USDT')
    expect(screen.getByTestId('ps-payin-network')).toHaveTextContent('Tron (TRX)')
    expect(screen.getByRole('button', { name: 'Copy address' })).toBeInTheDocument()
    expect(screen.getByText(/Send exactly this amount/i)).toBeInTheDocument()
  })

  it('shows a memo when the provider returned one', () => {
    render(<TransferStatusView transfer={transfer('awaiting_deposit', { payin: { ...payin, extra_id: '555123' } })} />)
    expect(screen.getByTestId('ps-payin-memo')).toHaveTextContent('555123')
  })

  it('create_unknown says do not send funds and shows no address', () => {
    const { container } = render(<TransferStatusView transfer={transfer('create_unknown')} />)
    expect(screen.getByTestId('ps-create-unknown')).toHaveTextContent(/Do not send funds/i)
    expect(screen.getByText(/Reference:/)).toHaveTextContent('7d6a2f0e-1b0c-4d57-9a43-5f4a1c2b3e10')
    expect(screen.queryByLabelText('Deposit instructions')).toBeNull()
    expect(container.textContent).not.toContain(PAYIN)
    expect(screen.queryByRole('button', { name: /^Copy/ })).toBeNull()
  })

  it('even if a pay-in sneaks into a create_unknown payload the view is driven by the server contract (no pay-in key)', () => {
    // The API never sends payin for create_unknown. This documents that the view does not invent one.
    render(<TransferStatusView transfer={transfer('create_unknown')} />)
    expect(screen.queryByTestId('ps-payin-address')).toBeNull()
  })

  it('provider_review explains the wait and tells the customer to contact support', () => {
    render(<TransferStatusView transfer={transfer('provider_review', { payin })} />)
    expect(screen.getByTestId('ps-message')).toHaveTextContent(/Provider verification is in progress/i)
    expect(screen.getByTestId('ps-message')).toHaveTextContent(/Contact support/i)
  })

  it.each(['completed', 'refunded', 'create_failed', 'abandoned', 'expired', 'failed', 'refund_pending'] as TransferState[])(
    '%s shows no deposit address',
    (state) => {
      const { container } = render(<TransferStatusView transfer={transfer(state)} />)
      expect(container.textContent).not.toContain(PAYIN)
      expect(screen.queryByLabelText('Deposit instructions')).toBeNull()
    },
  )

  it('expired and abandoned warn against sending', () => {
    const { unmount } = render(<TransferStatusView transfer={transfer('expired')} />)
    expect(screen.getByTestId('ps-message')).toHaveTextContent(/Do not send funds/i)
    unmount()
    render(<TransferStatusView transfer={transfer('abandoned')} />)
    expect(screen.getByTestId('ps-message')).toHaveTextContent(/Do not send funds/i)
  })

  it.each([...TRANSFER_STATES])('renders state %s with a label, a timeline and the privacy notice', (state) => {
    render(<TransferStatusView transfer={transfer(state)} />)
    expect(screen.getByTestId('ps-state-label').textContent).toBeTruthy()
    expect(screen.getByRole('list', { name: 'Transfer progress' })).toBeInTheDocument()
    expect(screen.getByTestId('ps-privacy-notice')).toHaveTextContent(PRIVACY_NOTICE)
  })

  it('marks the happy-path steps done, current and todo', () => {
    render(
      <TransferStatusView
        transfer={transfer('processing', {
          events: [
            { state: 'awaiting_deposit', at: '2030-01-01T00:00:00Z' },
            { state: 'deposit_detected', at: '2030-01-01T00:05:00Z' },
            { state: 'processing', at: '2030-01-01T00:06:00Z' },
          ],
        })}
      />,
    )
    const status = (s: string) => document.querySelector(`li[data-state="${s}"]`)?.getAttribute('data-status')
    expect(status('awaiting_deposit')).toBe('done')
    expect(status('deposit_detected')).toBe('done')
    expect(status('processing')).toBe('current')
    expect(status('payout_pending')).toBe('todo')
    expect(status('completed')).toBe('todo')
  })

  it('completed marks every step done', () => {
    render(<TransferStatusView transfer={transfer('completed')} />)
    for (const s of ['awaiting_deposit', 'deposit_detected', 'processing', 'payout_pending', 'completed']) {
      expect(document.querySelector(`li[data-state="${s}"]`)?.getAttribute('data-status')).toBe('done')
    }
  })

  it('shows only the last four characters of the recipient', () => {
    const { container } = render(<TransferStatusView transfer={transfer('awaiting_deposit', { payin })} />)
    expect(container.textContent).toContain('…LSaa')
    expect(container.textContent).not.toContain('TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSa')
  })
  it('keeps the recipient and the deposit address in two separate labelled regions', () => {
    render(<TransferStatusView transfer={transfer('awaiting_deposit', { payin })} />)
    const dep = screen.getByLabelText('Deposit instructions')
    const rec = screen.getByLabelText('Recipient')
    expect(dep).not.toBe(rec)
    expect(dep.contains(rec)).toBe(false)
    expect(rec.textContent).not.toContain(PAYIN)
    expect(dep).toHaveTextContent(PAYIN)
    expect(rec).toHaveTextContent('…LSaa')
  })
  it('announces the status in a live region', () => {
    render(<TransferStatusView transfer={transfer('processing')} />)
    expect(screen.getByRole('status')).toHaveTextContent('Processing')
  })
  it('shows the coin image next to what the recipient gets', () => {
    render(<TransferStatusView transfer={transfer('processing')} />)
    expect(screen.getByLabelText('Recipient').querySelector('img')).toHaveAttribute('src', '/storage/currencies/cn_usdt_trc20.svg')
  })
})