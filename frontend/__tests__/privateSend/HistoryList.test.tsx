import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'

const listTransfers = jest.fn()
jest.mock('@/lib/privateSend/api', () => {
  const actual = jest.requireActual('@/lib/privateSend/api')
  return { ...actual, PrivateSendApi: { assets: () => Promise.resolve(jest.requireActual('./fixtures').ASSETS), listTransfers: (...a: unknown[]) => listTransfers(...a) } }
})

import { HistoryList } from '@/components/private-send/HistoryList'
import { transfer } from './fixtures'

function view() {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(
    <QueryClientProvider client={qc}>
      <HistoryList />
    </QueryClientProvider>,
  )
}

beforeEach(() => listTransfers.mockReset())

describe('HistoryList', () => {
  it('shows an empty state with a link to start', async () => {
    listTransfers.mockResolvedValue({ data: [], next_cursor: null })
    view()
    expect(await screen.findByText('No private transfers yet.')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Send privately' })).toHaveAttribute('href', '/private-send')
  })

  it('lists rows with the last four characters and the state', async () => {
    listTransfers.mockResolvedValue({ data: [transfer('completed')], next_cursor: null })
    view()
    expect((await screen.findAllByText(/…\s*LSaa/)).length).toBeGreaterThan(0)
    expect(screen.getByText('Completed')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Load more' })).toBeNull()
  })

  it('shows the coin image of the row asset', async () => {
    listTransfers.mockResolvedValue({ data: [transfer('completed')], next_cursor: null })
    const { container } = view()
    await waitFor(() => expect(container.querySelector('li img')).toHaveAttribute('src', '/storage/currencies/cn_usdt_trc20.svg'))
  })

  it('loads the next page with the cursor', async () => {
    listTransfers.mockResolvedValueOnce({ data: [transfer('completed', { id: 'a1' })], next_cursor: 'c2' })
    listTransfers.mockResolvedValueOnce({ data: [transfer('failed', { id: 'b2' })], next_cursor: null })
    view()
    fireEvent.click(await screen.findByRole('button', { name: 'Load more' }))
    await waitFor(() => expect(listTransfers).toHaveBeenLastCalledWith('c2'))
    expect(await screen.findByText('Did not complete')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Load more' })).toBeNull()
  })

  it('shows an error', async () => {
    listTransfers.mockRejectedValue({ response: { status: 500, data: {} } })
    view()
    expect(await screen.findByRole('alert')).toBeInTheDocument()
  })
})
