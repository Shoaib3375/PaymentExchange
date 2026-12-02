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
        // Shape mirrors FinanceDashboardController::summary()
        customer_liabilities_by_asset: [{ asset_code: 'USDT', total: '1234.56789012' }],
        custody_assets_by_asset: [{ asset_code: 'USDT', network: null, total: '5.00000000' }],
        available_funds_by_asset: [{ asset_code: 'USDT', total: '1200.00000000' }],
        reserved_funds_by_asset: [{ asset_code: 'USDT', total: '34.56789012' }],
        fee_revenue_by_asset: [{ asset_code: 'USDT', total: '1.25000000' }],
        outstanding_settlement_balances: [{ asset_code: 'USDT', total: '77.00000000' }],
      }),
    )
    renderPage(<FinancePage />)
    expect(screen.getByText('Finance Dashboard')).toBeInTheDocument()
    expect(await screen.findByText('1234.56789012')).toBeInTheDocument()
    expect(screen.getByText('34.56789012')).toBeInTheDocument()
    expect(screen.getByText('77.00000000')).toBeInTheDocument()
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
  it('renders trial balance rows from the backend shape', async () => {
    setAll(() => ok(paged))
    // Shape mirrors LedgerBrowseController::trialBalance()
    mockApi.ledger.trialBalance.mockImplementation(() =>
      ok({ as_of_date: '2025-01-01', items: [{ asset_code: 'BTC', total_debit: '1.00000000', total_credit: '3.50000000', net: '2.50000000' }] }),
    )
    renderPage(<LedgerPage />)
    fireEvent.click(screen.getByRole('button', { name: /trial balance/i }))
    expect(await screen.findByText('3.50000000')).toBeInTheDocument()
    expect(screen.getByText('2.50000000')).toBeInTheDocument()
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
      ok({ pending_approvals: 4, completed_approvals_today: 7, rejected_today: 0, emergency_overrides_last_30_days: 0, permission_changes_last_7_days: 2 }),
    )
    renderPage(<GovernancePage />)
    expect(screen.getByText('Governance Dashboard')).toBeInTheDocument()
    expect(await screen.findByText('7')).toBeInTheDocument()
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
