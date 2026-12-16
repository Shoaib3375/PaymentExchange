import { render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

const getTransfer = jest.fn()
jest.mock('@/lib/privateSend/api', () => {
  const actual = jest.requireActual('@/lib/privateSend/api')
  return { ...actual, PrivateSendApi: { assets: () => Promise.resolve(jest.requireActual('./fixtures').ASSETS), getTransfer: (...a: unknown[]) => getTransfer(...a) } }
})

import { TransferScreen } from '@/components/private-send/TransferScreen'
import { transfer } from './fixtures'

function view(id: string | undefined = 'abc') {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return {
    qc,
    ...render(
      <QueryClientProvider client={qc}>
        <TransferScreen id={id} />
      </QueryClientProvider>,
    ),
  }
}

beforeEach(() => getTransfer.mockReset())

describe('TransferScreen', () => {
  it('shows a loading state, then the transfer', async () => {
    getTransfer.mockResolvedValue(transfer('completed'))
    view()
    expect(screen.getByRole('status', { name: 'Loading transfer' })).toBeInTheDocument()
    expect(await screen.findByTestId('ps-state-label')).toHaveTextContent('Completed')
  })

  it('says the transfer was not found on 404', async () => {
    getTransfer.mockRejectedValue({ response: { status: 404, data: {} } })
    view()
    expect(await screen.findByTestId('ps-transfer-error')).toHaveTextContent(/could not find this transfer/i)
    expect(screen.getByRole('link', { name: 'Start a new transfer' })).toHaveAttribute('href', '/private-send')
  })

  it('says it is temporarily unavailable on 503', async () => {
    getTransfer.mockRejectedValue({ response: { status: 503, data: { code: 'PRIVATE_SEND_PROVIDER_UNAVAILABLE' } } })
    view()
    expect(await screen.findByTestId('ps-transfer-error')).toHaveTextContent(/temporarily unavailable/i)
  })

  it('keeps the last data and shows a banner when a refresh fails', async () => {
    getTransfer.mockResolvedValueOnce(transfer('processing'))
    const { qc } = view()
    await screen.findByTestId('ps-state-label')
    getTransfer.mockRejectedValue({ response: { status: 503, data: {} } })
    await qc.refetchQueries({ queryKey: ['private-send', 'transfer', 'abc'] })
    await waitFor(() => expect(screen.getByTestId('ps-stale')).toBeInTheDocument())
    expect(screen.getByTestId('ps-state-label')).toHaveTextContent('Processing')
  })
})
