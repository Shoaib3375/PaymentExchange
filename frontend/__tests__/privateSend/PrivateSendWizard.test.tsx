import { act, fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { ASSETS, FEE_OK, quote as quoteFixture, RECIPIENT } from './fixtures'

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

const T = { timeout: 4000 }

function renderWizard() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}>
      <PrivateSendWizard />
    </QueryClientProvider>,
  )
}

async function typeAmount(value: string) {
  await screen.findByLabelText('Recipient gets')
  fireEvent.change(screen.getByLabelText('Recipient gets'), { target: { value } })
}

async function toStep3() {
  renderWizard()
  await typeAmount('100')
  await waitFor(() => expect(screen.getByRole('button', { name: 'Continue' })).toBeEnabled(), T)
  fireEvent.click(screen.getByRole('button', { name: 'Continue' }))
  fireEvent.change(await screen.findByLabelText(/Recipient USDT address/i), { target: { value: RECIPIENT } })
  fireEvent.click(screen.getByRole('button', { name: 'Continue' }))
  await screen.findByRole('heading', { name: /Step 3 of 3/ })
  fireEvent.click(screen.getByLabelText(/cannot be reversed/i))
}

beforeEach(() => {
  window.sessionStorage.clear()
  push.mockReset()
  assets.mockReset().mockResolvedValue(ASSETS)
  quote.mockReset().mockImplementation(async (b: { receive_amount: string }) => quoteFixture({ receive_amount: b.receive_amount }))
  createTransfer.mockReset().mockResolvedValue({ id: 'transfer-1', state: 'awaiting_deposit' })
})

describe('PrivateSendWizard', () => {
  it('shows the privacy notice and the three steps', async () => {
    renderWizard()
    await screen.findByLabelText('Asset and network')
    expect(screen.getByTestId('ps-privacy-notice')).toHaveTextContent('does not guarantee anonymity')
    expect(screen.getByRole('list', { name: 'Progress' })).toBeInTheDocument()
    expect(screen.getByRole('list', { name: 'How it works' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Continue' })).toBeDisabled()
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

  it('shows provider down inside the widget and does not leave the page', async () => {
    assets.mockRejectedValue({ response: { status: 503, data: { code: 'PRIVATE_SEND_PROVIDER_UNAVAILABLE' } } })
    renderWizard()
    expect(await screen.findByTestId('ps-provider-down')).toHaveTextContent(/not responding/i)
    expect(push).not.toHaveBeenCalled()
  })

  it('checks the amount locally and does not ask for a quote', async () => {
    renderWizard()
    await typeAmount('1')
    expect(await screen.findByTestId('ps-quote-error')).toHaveTextContent('The minimum is 5 USDT.')
    expect(screen.getByLabelText('Recipient gets')).toHaveAttribute('aria-invalid', 'true')
    fireEvent.change(screen.getByLabelText('Recipient gets'), { target: { value: '1.123456789' } })
    expect(await screen.findByTestId('ps-quote-error')).toHaveTextContent(/at most 8 decimal places/i)
    await act(async () => {
      await new Promise((r) => setTimeout(r, 900))
    })
    expect(quote).not.toHaveBeenCalled()
  })

  it('quotes by itself after typing and fills the amount to send', async () => {
    renderWizard()
    await typeAmount('100')
    await waitFor(() => expect(screen.getByTestId('ps-send-amount')).toHaveTextContent('101.01'), T)
    expect(quote).toHaveBeenCalledTimes(1)
    expect(quote).toHaveBeenCalledWith({ asset: 'USDT', network: 'TRX', receive_amount: '100' })
    expect(screen.getByTestId('ps-deposit')).toHaveTextContent('101.01 USDT')
    expect(getToken('quote-1')).toBe('guest-token-1')
    expect(screen.getByTestId('ps-countdown')).toBeInTheDocument()
  })

  it('goes amount, recipient, confirm, creates with the guest token and opens the transfer', async () => {
    await toStep3()
    expect(screen.getByTestId('ps-confirm-address').textContent?.replace(/\s/g, '')).toBe(RECIPIENT)
    fireEvent.click(screen.getByRole('button', { name: 'Confirm and send' }))
    await waitFor(() => expect(createTransfer).toHaveBeenCalled())
    const [body, token] = createTransfer.mock.calls[0]
    expect(body).toEqual({
      quote_id: 'quote-1',
      recipient_address: RECIPIENT,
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

  it('moves focus to each step heading', async () => {
    renderWizard()
    await typeAmount('100')
    await waitFor(() => expect(screen.getByRole('button', { name: 'Continue' })).toBeEnabled(), T)
    fireEvent.click(screen.getByRole('button', { name: 'Continue' }))
    expect(await screen.findByRole('heading', { name: /Step 2 of 3/ })).toHaveFocus()
    fireEvent.click(screen.getByRole('button', { name: 'Back' }))
    expect(await screen.findByRole('heading', { name: /Step 1 of 3/ })).toHaveFocus()
  })

  it('keeps the recipient when going back and forward', async () => {
    await toStep3()
    fireEvent.click(screen.getByRole('button', { name: 'Back' }))
    expect(await screen.findByLabelText(/Recipient USDT address/i)).toHaveValue(RECIPIENT)
  })

  it('shows a fixed message and the fee numbers when the server blocks the fee', async () => {
    quote.mockRejectedValue({
      response: { status: 422, data: { code: 'PRIVATE_SEND_FEE_TOO_HIGH', message: 'x', fee: { ...FEE_OK, amount: '9.1', percent: '181.5', level: 'block' } } },
    })
    renderWizard()
    await typeAmount('5')
    expect(await screen.findByTestId('ps-blocked-fee', {}, T)).toHaveTextContent('181.5%')
    expect(screen.getByText('The fee for this amount is too high. Try a larger amount.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Continue' })).toBeDisabled()
  })

  it('shows provider down on a quote without a redirect', async () => {
    quote.mockRejectedValue({ response: { status: 503, data: { code: 'PRIVATE_SEND_PROVIDER_UNAVAILABLE', message: 'x' } } })
    renderWizard()
    await typeAmount('100')
    expect(await screen.findByTestId('ps-provider-down', {}, T)).toBeInTheDocument()
    expect(push).not.toHaveBeenCalled()
  })

  it('offers sign-in when guests are refused', async () => {
    quote.mockRejectedValue({ response: { status: 403, data: { code: 'PRIVATE_SEND_GUESTS_DISABLED', message: 'x' } } })
    renderWizard()
    await typeAmount('100')
    expect(await screen.findByRole('link', { name: 'Sign in' }, T)).toHaveAttribute('href', '/auth')
  })

  it('stays on the confirm step with the recipient kept when the quote expired during create', async () => {
    createTransfer.mockRejectedValue({ response: { status: 410, data: { code: 'PRIVATE_SEND_QUOTE_EXPIRED', message: 'x' } } })
    await toStep3()
    fireEvent.click(screen.getByRole('button', { name: 'Confirm and send' }))
    expect(await screen.findByTestId('ps-recipient-error')).toHaveTextContent('The quote expired. Get a new quote.')
    expect(screen.getByRole('heading', { name: /Step 3 of 3/ })).toBeInTheDocument()
    expect(screen.getByTestId('ps-confirm-address').textContent?.replace(/\s/g, '')).toBe(RECIPIENT)
    expect(push).not.toHaveBeenCalled()
    quote.mockClear()
    fireEvent.click(screen.getByRole('button', { name: 'Refresh quote' }))
    await waitFor(() => expect(quote).toHaveBeenCalledTimes(1))
  })

  it('sends the user back to the address when the server rejects it', async () => {
    createTransfer.mockRejectedValue({ response: { status: 422, data: { code: 'PRIVATE_SEND_RECIPIENT_INVALID', message: 'x' } } })
    await toStep3()
    fireEvent.click(screen.getByRole('button', { name: 'Confirm and send' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('not valid for this network')
    expect(screen.getByRole('heading', { name: /Step 2 of 3/ })).toBeInTheDocument()
  })

  it('still opens the transfer page when the create is not confirmed (202)', async () => {
    createTransfer.mockResolvedValue({ id: 'transfer-9', state: 'create_unknown' })
    await toStep3()
    fireEvent.click(screen.getByRole('button', { name: 'Confirm and send' }))
    await waitFor(() => expect(push).toHaveBeenCalledWith('/private-send/transfer-9'))
  })
})
