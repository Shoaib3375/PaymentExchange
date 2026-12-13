import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

const push = jest.fn()
jest.mock('next/navigation', () => ({ useRouter: () => ({ push }) }))

const assets = jest.fn()
const quote = jest.fn()
const createTransfer = jest.fn()
jest.mock('@/lib/privateSend/api', () => {
  const actual = jest.requireActual('@/lib/privateSend/api')
  return {
    ...actual,
    PrivateSendApi: {
      assets: (...a: unknown[]) => assets(...a),
      quote: (...a: unknown[]) => quote(...a),
      createTransfer: (...a: unknown[]) => createTransfer(...a),
      getTransfer: jest.fn(),
      listTransfers: jest.fn(),
    },
  }
})

import { PrivateSendWizard } from '@/components/private-send/PrivateSendWizard'
import { getToken } from '@/lib/privateSend/tokenStore'

const ASSETS = {
  data: [
    { asset: 'USDT', network: 'TRX', display_name: 'Tether (Tron)', min_receive: '5', max_receive: '100000', memo: 'none' },
    { asset: 'XRP', network: 'XRP', display_name: 'XRP', min_receive: '10', max_receive: '100000', memo: 'required' },
  ],
  meta: { mode: 'mock', create_enabled: true, guests_enabled: true, fee_warn_percent: '5', fee_block_percent: '15', quote_ttl_seconds: 100, notice: '' },
}

const QUOTE = {
  id: 'quote-1', asset: 'USDT', network: 'TRX', receive_amount: '100.00000000', deposit_amount: '101.01000000',
  fee: { amount: '1.01000000', percent: '1.010000', level: 'ok', warn_threshold_percent: '5', block_threshold_percent: '15' },
  expires_at: new Date(Date.now() + 90_000).toISOString(), expires_in_seconds: 90, provider_warning: null, notice: '', access_token: 'guest-token-1',
}

function renderWizard() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}>
      <PrivateSendWizard />
    </QueryClientProvider>,
  )
}

beforeEach(() => {
  window.sessionStorage.clear()
  push.mockReset()
  assets.mockReset().mockResolvedValue(ASSETS)
  quote.mockReset().mockResolvedValue(QUOTE)
  createTransfer.mockReset().mockResolvedValue({ id: 'transfer-1', state: 'awaiting_deposit' })
})

describe('PrivateSendWizard', () => {
  it('shows the privacy notice and no anonymity claim', async () => {
    renderWizard()
    await screen.findByLabelText('Asset and network')
    expect(screen.getByTestId('ps-privacy-notice')).toHaveTextContent('does not guarantee anonymity')
  })

  it('says it is unavailable when the feature is off (404)', async () => {
    assets.mockRejectedValue({ response: { status: 404, data: {} } })
    renderWizard()
    expect(await screen.findByTestId('ps-unavailable')).toHaveTextContent(/not available/i)
  })

  it('says it is paused when create is disabled', async () => {
    assets.mockResolvedValue({ ...ASSETS, meta: { ...ASSETS.meta, create_enabled: false } })
    renderWizard()
    expect(await screen.findByTestId('ps-paused')).toBeInTheDocument()
  })

  it('checks the amount before asking for a quote', async () => {
    renderWizard()
    await screen.findByLabelText('Asset and network')
    fireEvent.change(screen.getByLabelText(/Amount the recipient receives/i), { target: { value: '1' } })
    fireEvent.click(screen.getByRole('button', { name: 'Get quote' }))
    expect(await screen.findByTestId('ps-quote-error')).toHaveTextContent('The minimum is 5 USDT.')
    expect(quote).not.toHaveBeenCalled()

    fireEvent.change(screen.getByLabelText(/Amount the recipient receives/i), { target: { value: '1.123456789' } })
    fireEvent.click(screen.getByRole('button', { name: 'Get quote' }))
    expect(await screen.findByTestId('ps-quote-error')).toHaveTextContent(/at most 8 decimal places/i)
    expect(quote).not.toHaveBeenCalled()
  })

  it('goes quote, fee, recipient, then creates the transfer with the guest token and opens it', async () => {
    renderWizard()
    await screen.findByLabelText('Asset and network')
    fireEvent.change(screen.getByLabelText(/Amount the recipient receives/i), { target: { value: '100' } })
    fireEvent.click(screen.getByRole('button', { name: 'Get quote' }))

    expect(await screen.findByTestId('ps-deposit')).toHaveTextContent('101.01000000 USDT')
    expect(quote).toHaveBeenCalledWith({ asset: 'USDT', network: 'TRX', receive_amount: '100' })
    expect(getToken('quote-1')).toBe('guest-token-1')

    fireEvent.click(screen.getByRole('button', { name: 'Continue' }))
    fireEvent.change(await screen.findByLabelText(/Recipient USDT address/i), { target: { value: 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSa' } })
    fireEvent.click(screen.getByLabelText(/cannot be reversed/i))
    fireEvent.click(screen.getByRole('button', { name: 'Create transfer' }))

    await waitFor(() => expect(createTransfer).toHaveBeenCalled())
    const [body, token] = createTransfer.mock.calls[0]
    expect(body).toEqual({
      quote_id: 'quote-1',
      recipient_address: 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSa',
      recipient_extra_id: null,
      refund_address: null,
      refund_extra_id: null,
      acknowledge_terms: true,
      acknowledge_fee: false,
    })
    expect(token).toBe('guest-token-1')
    await waitFor(() => expect(push).toHaveBeenCalledWith('/private-send/transfer-1'))
    expect(getToken('transfer-1')).toBe('guest-token-1')
  })

  it('shows a fixed message and the fee numbers when the server blocks the fee', async () => {
    quote.mockRejectedValue({
      response: {
        status: 422,
        data: { code: 'PRIVATE_SEND_FEE_TOO_HIGH', message: 'x', fee: { amount: '9.1', percent: '181.5', level: 'block', warn_threshold_percent: '5', block_threshold_percent: '15' } },
      },
    })
    renderWizard()
    await screen.findByLabelText('Asset and network')
    fireEvent.change(screen.getByLabelText(/Amount the recipient receives/i), { target: { value: '5' } })
    fireEvent.click(screen.getByRole('button', { name: 'Get quote' }))

    expect(await screen.findByTestId('ps-quote-error')).toHaveTextContent('The fee for this amount is too high.')
    expect(screen.getByTestId('ps-blocked-fee')).toHaveTextContent('181.5%')
  })

  it('offers sign-in when guests are refused', async () => {
    quote.mockRejectedValue({ response: { status: 403, data: { code: 'PRIVATE_SEND_GUESTS_DISABLED', message: 'x' } } })
    renderWizard()
    await screen.findByLabelText('Asset and network')
    fireEvent.change(screen.getByLabelText(/Amount the recipient receives/i), { target: { value: '100' } })
    fireEvent.click(screen.getByRole('button', { name: 'Get quote' }))

    expect(await screen.findByRole('link', { name: 'Sign in' })).toHaveAttribute('href', '/auth')
  })

  it('goes back to the quote step when the quote expired during create', async () => {
    createTransfer.mockRejectedValue({ response: { status: 410, data: { code: 'PRIVATE_SEND_QUOTE_EXPIRED', message: 'x' } } })
    renderWizard()
    await screen.findByLabelText('Asset and network')
    fireEvent.change(screen.getByLabelText(/Amount the recipient receives/i), { target: { value: '100' } })
    fireEvent.click(screen.getByRole('button', { name: 'Get quote' }))
    await screen.findByTestId('ps-deposit')
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }))
    fireEvent.change(await screen.findByLabelText(/Recipient USDT address/i), { target: { value: 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSa' } })
    fireEvent.click(screen.getByLabelText(/cannot be reversed/i))
    fireEvent.click(screen.getByRole('button', { name: 'Create transfer' }))

    expect(await screen.findByRole('button', { name: 'Get quote' })).toBeInTheDocument()
    expect(push).not.toHaveBeenCalled()
  })
})
