import { render, screen, waitFor, fireEvent } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import FinancePage from '@/app/(admin)/admin/finance/page'
import LedgerPage from '@/app/(admin)/admin/ledger/page'
import WalletDetailPage from '@/app/(admin)/admin/wallets/[id]/page'
import ReconOpsPage from '@/app/(admin)/admin/reconciliation-ops/page'
import GovernancePage from '@/app/(admin)/admin/governance/page'

jest.mock('@/lib/api/admin', () => ({
  AdminFinanceApi: { summary: jest.fn() },
  AdminLedgerApi: { accounts: jest.fn(), journals: jest.fn(), trialBalance: jest.fn(), journal: jest.fn() },
  AdminWalletApi: { show: jest.fn() },
  AdminWalletHoldsApi: { holds: jest.fn(), transactions: jest.fn() },
  AdminReconEngineApi: { dashboard: jest.fn() },
  AdminReconciliationCasesApi: { list: jest.fn(), resolve: jest.fn(), escalate: jest.fn() },
  AdminGovernanceApi: { summary: jest.fn(), approvalRequests: jest.fn(), permissionHistory: jest.fn() },
}))
const A = jest.requireMock('@/lib/api/admin')
const mockApi = {
  finance: A.AdminFinanceApi,
  ledger: A.AdminLedgerApi,
  wallet: A.AdminWalletApi,
  holds: A.AdminWalletHoldsApi,
  engine: A.AdminReconEngineApi,
  cases: A.AdminReconciliationCasesApi,
  gov: A.AdminGovernanceApi,
}
jest.mock('@/lib/stores/authStore', () => ({ useAuthStore: () => ({ isAdmin: true }) }))
jest.mock('sonner', () => ({ toast: { success: jest.fn(), error: jest.fn() } }))

const paged = { data: [], current_page: 1, last_page: 1, total: 0, per_page: 20 }
const ok = (data: unknown) => Promise.resolve({ data })
const pending = () => new Promise(() => {})
const fail = () => Promise.reject(new Error('boom'))

function renderPage(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={client}>{ui}</QueryClientProvider>)
}

function setAll(impl: () => Promise<unknown>) {
  mockApi.finance.summary.mockImplementation(impl)
  mockApi.ledger.accounts.mockImplementation(impl)
  mockApi.ledger.journals.mockImplementation(impl)
  mockApi.ledger.trialBalance.mockImplementation(impl)
  mockApi.wallet.show.mockImplementation(impl)
  mockApi.holds.holds.mockImplementation(impl)
  mockApi.holds.transactions.mockImplementation(impl)
  mockApi.engine.dashboard.mockImplementation(impl)
  mockApi.cases.list.mockImplementation(impl)
  mockApi.gov.summary.mockImplementation(impl)
  mockApi.gov.approvalRequests.mockImplementation(impl)
  mockApi.gov.permissionHistory.mockImplementation(impl)
}

beforeEach(() => {
  jest.clearAllMocks()
})

describe('FinanceDashboardPage', () => {
  it('renders money values as raw strings', async () => {
    setAll(() => ok(paged))
    mockApi.finance.summary.mockImplementation(() =>
      ok({
        customer_liabilities: [{ asset_code: 'USDT', total: '1234.56789012' }],
        custody_assets: [], available_reserved: [], fee_revenue: [], outstanding_settlements: [],
        generated_at: '2025-01-01T00:00:00Z',
      }),
    )
    renderPage(<FinancePage />)
    expect(screen.getByText('Finance Dashboard')).toBeInTheDocument()
    expect(await screen.findByText('1234.56789012')).toBeInTheDocument()
  })
  it('shows a loading state', () => {
    setAll(pending)
    const { container } = renderPage(<FinancePage />)
    expect(container.querySelector('.animate-pulse, .skeleton')).not.toBeNull()
  })
  it('shows an error state', async () => {
    setAll(fail)
    renderPage(<FinancePage />)
    expect(await screen.findByText('Failed to load finance summary')).toBeInTheDocument()
  })
})

describe('LedgerExplorerPage', () => {
  it('renders the heading and tabs', async () => {
    setAll(() => ok(paged))
    renderPage(<LedgerPage />)
    expect(screen.getByText('Ledger Explorer')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: /trial balance/i })).toBeInTheDocument()
    await waitFor(() => expect(mockApi.ledger.accounts).toHaveBeenCalled())
  })
  it('shows a loading state while accounts load', () => {
    setAll(pending)
    const { container } = renderPage(<LedgerPage />)
    expect(container.querySelector('.animate-pulse, .skeleton')).not.toBeNull()
  })
  it('shows an error state on the trial balance tab', async () => {
    setAll(fail)
    renderPage(<LedgerPage />)
    fireEvent.click(screen.getByRole('button', { name: /trial balance/i }))
    expect(await screen.findByText(/Failed to load trial balance/)).toBeInTheDocument()
  })
})

describe('WalletDetailPage', () => {
  const wallet = { id: 7, balance: '10.50000000', reserved: '2.00000000', available: '8.50000000' }
  it('renders the wallet balance string', async () => {
    setAll(() => ok(paged))
    mockApi.wallet.show.mockImplementation(() => ok({ data: wallet }))
    renderPage(<WalletDetailPage params={{ id: '7' }} />)
    expect(await screen.findByText('Wallet Detail')).toBeInTheDocument()
    expect(screen.getByText(/10\.50000000/)).toBeInTheDocument()
  })
  it('shows a loading state', () => {
    setAll(pending)
    const { container } = renderPage(<WalletDetailPage params={{ id: '7' }} />)
    expect(container.querySelector('.animate-pulse, .skeleton')).not.toBeNull()
  })
  it('shows an error state', async () => {
    setAll(fail)
    renderPage(<WalletDetailPage params={{ id: '7' }} />)
    expect(await screen.findByText(/Failed to load wallet/)).toBeInTheDocument()
  })
})

describe('ReconciliationOpsPage', () => {
  it('renders the heading and severity counts', async () => {
    setAll(() => ok(paged))
    mockApi.engine.dashboard.mockImplementation(() =>
      ok({ recent_runs: [], open_cases_by_severity: { critical: 3 }, total_open_cases: 3, last_run_at: null }),
    )
    renderPage(<ReconOpsPage />)
    expect(screen.getByText('Reconciliation Operations')).toBeInTheDocument()
    await waitFor(() => expect(mockApi.engine.dashboard).toHaveBeenCalled())
  })
  it('shows a loading state', () => {
    setAll(pending)
    const { container } = renderPage(<ReconOpsPage />)
    expect(container.querySelector('.animate-pulse, .skeleton')).not.toBeNull()
  })
  it('shows an error state', async () => {
    setAll(fail)
    renderPage(<ReconOpsPage />)
    expect(await screen.findByText('Failed to load engine dashboard')).toBeInTheDocument()
  })
})

describe('GovernanceDashboardPage', () => {
  it('renders the heading and summary', async () => {
    setAll(() => ok(paged))
    mockApi.gov.summary.mockImplementation(() =>
      ok({ pending_approvals: 4, completed_today: 1, rejected_today: 0, emergency_overrides_last_30d: 0, permission_changes_last_7d: 2 }),
    )
    renderPage(<GovernancePage />)
    expect(screen.getByText('Governance Dashboard')).toBeInTheDocument()
    await waitFor(() => expect(mockApi.gov.summary).toHaveBeenCalled())
  })
  it('shows a loading state', () => {
    setAll(pending)
    const { container } = renderPage(<GovernancePage />)
    expect(container.querySelector('.animate-pulse, .skeleton')).not.toBeNull()
  })
  it('shows an error state', async () => {
    setAll(fail)
    renderPage(<GovernancePage />)
    expect(await screen.findByText('Failed to load governance summary')).toBeInTheDocument()
  })
})
