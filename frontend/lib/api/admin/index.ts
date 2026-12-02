import { http } from '../http'

export const AdminDashboardApi = {
  stats: () => http.get('/admin/dashboard/stats'),
  rateHistory: () => http.get('/admin/dashboard/rate-history'),
  search: (q: string) => http.get('/admin/dashboard/search', { params: { q } }),
}

export const AdminUserApi = {
  list: (params?: Record<string, unknown>) => http.get('/admin/users', { params }),
  show: (id: string) => http.get(`/admin/users/${id}`),
  suspend: (id: string) => http.post(`/admin/users/${id}/suspend`),
  ban: (id: string) => http.post(`/admin/users/${id}/ban`),
  activate: (id: string) => http.post(`/admin/users/${id}/activate`),
}

export const AdminCurrencyApi = {
  list: () => http.get('/admin/currencies'),
  create: (p: unknown): Promise<any> => {
    return p instanceof FormData 
      ? http.post('/admin/currencies', p, { headers: { 'Content-Type': 'multipart/form-data' } })
      : http.post('/admin/currencies', p);
  },
  update: (id: string, p: unknown): Promise<any> => {
    if (p instanceof FormData) {
      p.append('_method', 'PUT');
      return http.post(`/admin/currencies/${id}`, p, { headers: { 'Content-Type': 'multipart/form-data' } });
    }
    return http.put(`/admin/currencies/${id}`, p);
  },
  destroy: (id: string) => http.delete(`/admin/currencies/${id}`),
}

export const AdminExchangeApi = {
  list: (params?: Record<string, unknown>) => http.get('/admin/exchange-requests', { params }),
  show: (id: string) => http.get(`/admin/exchange-requests/${id}`),
  approve: (id: string) => http.post(`/admin/exchange-requests/${id}/approve`),
  reject: (id: string) => http.post(`/admin/exchange-requests/${id}/reject`),
  complete: (id: string) => http.post(`/admin/exchange-requests/${id}/complete`),
}

export const AdminWalletApi = {
  list: (params?: Record<string, unknown>) => http.get('/admin/wallets', { params }),
  show: (id: string) => http.get(`/admin/wallets/${id}`),
  freeze: (id: string) => http.post(`/admin/wallets/${id}/freeze`),
  unfreeze: (id: string) => http.post(`/admin/wallets/${id}/unfreeze`),
  adjust: (id: string, p: { amount: string; direction: 'credit' | 'debit'; reason: string }) =>
    http.post(`/admin/wallets/${id}/adjust`, p),
  userWallets: (userId: string) => http.get(`/admin/users/${userId}/wallets`),
}

export const AdminPaymentMethodApi = {
  list: () => http.get('/admin/payment-methods'),
  create: (p: unknown) => http.post('/admin/payment-methods', p),
  update: (id: string, p: unknown) => http.put(`/admin/payment-methods/${id}`, p),
  destroy: (id: string) => http.delete(`/admin/payment-methods/${id}`),
}

export const AdminKycApi = {
  list: (params?: Record<string, unknown>) => http.get('/admin/kyc', { params }),
  approve: (id: string) => http.post(`/admin/kyc/${id}/approve`),
  reject: (id: string, reason?: string) => http.post(`/admin/kyc/${id}/reject`, { reason }),
  guestDocuments: (params?: Record<string, unknown>) => http.get('/admin/kyc/guest-documents', { params }),
}

export const AdminReportApi = {
  summary: () => http.get('/admin/reports/summary'),
  exportExchanges: (params?: Record<string, unknown>) => http.get('/admin/reports/exchanges', { params, responseType: 'blob' }),
}

export const AdminSupportApi = {
  list: (params?: Record<string, unknown>) => http.get('/admin/support-tickets', { params }),
  show: (id: string) => http.get(`/admin/support-tickets/${id}`),
  reply: (id: string, p: { body: string }) => http.post(`/admin/support-tickets/${id}/reply`, p),
  close: (id: string) => http.post(`/admin/support-tickets/${id}/close`),
}

export const AdminBroadcastApi = {
  list: () => http.get('/admin/broadcasts'),
  create: (p: { title: string; message: string }) => http.post('/admin/broadcasts', p),
}

export const AdminSettingApi = {
  list: () => http.get('/admin/settings'),
  update: (p: Record<string, unknown>) => http.patch('/admin/settings', p),
}

export const AdminRoleApi = {
  roles: () => http.get('/admin/roles'),
  admins: () => http.get('/admin/admins'),
  storeAdmin: (p: { name: string; email: string; password: string; role: string }) =>
    http.post('/admin/admins', p),
}

export const AdminLogApi = {
  list: (params?: Record<string, unknown>) => http.get('/admin/logs', { params }),
}

export const AdminSubscriptionServiceApi = {
  list: () => http.get('/admin/subscription-services'),
  create: (fd: FormData) => http.post('/admin/subscription-services', fd, { headers: { 'Content-Type': 'multipart/form-data' } }),
  update: (id: string, fd: FormData) => http.post(`/admin/subscription-services/${id}`, fd, { headers: { 'Content-Type': 'multipart/form-data' } }),
  destroy: (id: string) => http.delete(`/admin/subscription-services/${id}`),
}

export const AdminSubscriptionPlanApi = {
  create: (serviceId: string, p: Record<string, unknown>) => http.post(`/admin/subscription-services/${serviceId}/plans`, p),
  update: (serviceId: string, planId: string, p: Record<string, unknown>) => http.patch(`/admin/subscription-services/${serviceId}/plans/${planId}`, p),
  destroy: (serviceId: string, planId: string) => http.delete(`/admin/subscription-services/${serviceId}/plans/${planId}`),
}

export const AdminSubscriptionApi = {
  list: (params?: Record<string, unknown>) => http.get('/admin/subscription-orders', { params }),
  show: (id: string) => http.get(`/admin/subscription-orders/${id}`),
  updateStatus: (id: string, p: { status: string; admin_notes?: string }) =>
    http.patch(`/admin/subscription-orders/${id}/status`, p),
}

export const AdminSubscriptionPaymentMethodApi = {
  list: () => http.get('/admin/subscription-payment-methods'),
  create: (p: { method_type: string; method_name: string; account_number: string; account_label?: string; is_active?: boolean }) =>
    http.post('/admin/subscription-payment-methods', p),
  update: (id: string, p: { method_name?: string; account_number?: string; account_label?: string; is_active?: boolean }) =>
    http.patch(`/admin/subscription-payment-methods/${id}`, p),
  destroy: (id: string) => http.delete(`/admin/subscription-payment-methods/${id}`),
}

export const AdminWalletAddressApi = {
  list: (params?: Record<string, unknown>) => http.get('/admin/wallet-addresses', { params }),
  show: (id: number) => http.get(`/admin/wallet-addresses/${id}`),
  create: (p: unknown) => http.post('/admin/wallet-addresses', p),
  update: (id: number, p: unknown) => http.patch(`/admin/wallet-addresses/${id}`, p),
  toggleActive: (id: number) => http.post(`/admin/wallet-addresses/${id}/toggle-active`),
  destroy: (id: number) => http.delete(`/admin/wallet-addresses/${id}`),
}

export const AdminDepositApi = {
  list: (params?: Record<string, unknown>) => http.get('/admin/deposit-requests', { params }),
  show: (id: number) => http.get(`/admin/deposit-requests/${id}`),
  statistics: () => http.get('/admin/deposit-requests/statistics'),
  confirm: (id: number, p?: { admin_notes?: string }) => http.post(`/admin/deposit-requests/${id}/confirm`, p ?? {}),
  reject: (id: number, p: { admin_notes: string }) => http.post(`/admin/deposit-requests/${id}/reject`, p),
  bulkAction: (p: { action: 'confirm' | 'reject'; deposit_ids: number[]; admin_notes?: string }) =>
    http.post('/admin/deposit-requests/bulk-action', p),
}

export const AdminWithdrawApi = {
  list: (params?: Record<string, unknown>) => http.get('/admin/withdraw-requests', { params }),
  show: (id: number) => http.get(`/admin/withdraw-requests/${id}`),
  statistics: () => http.get('/admin/withdraw-requests/statistics'),
  approve: (id: number, p?: { admin_notes?: string }) => http.post(`/admin/withdraw-requests/${id}/approve`, p ?? {}),
  markProcessing: (id: number, p?: { transaction_hash?: string; admin_notes?: string }) =>
    http.post(`/admin/withdraw-requests/${id}/mark-processing`, p ?? {}),
  complete: (id: number, p: { transaction_hash: string; admin_notes?: string }) =>
    http.post(`/admin/withdraw-requests/${id}/complete`, p),
  reject: (id: number, p: { admin_notes: string }) => http.post(`/admin/withdraw-requests/${id}/reject`, p),
  bulkAction: (p: { action: 'approve' | 'reject'; withdrawal_ids: number[]; admin_notes?: string }) =>
    http.post('/admin/withdraw-requests/bulk-action', p),
}

// ── Exchange Platform — Networks ──────────────────────────────────────────────
export const AdminNetworkApi = {
  list: () => http.get('/admin/networks'),
  show: (id: number) => http.get(`/admin/networks/${id}`),
  create: (p: Record<string, unknown>) => http.post('/admin/networks', p),
  update: (id: number, p: Record<string, unknown>) => http.patch(`/admin/networks/${id}`, p),
  destroy: (id: number) => http.delete(`/admin/networks/${id}`),
  assetNetworks: (params?: Record<string, unknown>) => http.get('/admin/asset-networks', { params }),
  createAssetNetwork: (p: Record<string, unknown>) => http.post('/admin/asset-networks', p),
  updateAssetNetwork: (id: number, p: Record<string, unknown>) => http.patch(`/admin/asset-networks/${id}`, p),
}

// ── Exchange Platform — Quotes ────────────────────────────────────────────────
export const AdminQuoteApi = {
  list: (params?: Record<string, unknown>) => http.get('/admin/quotes', { params }),
  show: (uuid: string) => http.get(`/admin/quotes/${uuid}`),
  cancel: (uuid: string) => http.post(`/admin/quotes/${uuid}/cancel`),
}

// ── Exchange Platform — Orders ────────────────────────────────────────────────
export const AdminOrderApi = {
  list: (params?: Record<string, unknown>) => http.get('/admin/orders', { params }),
  show: (uuid: string) => http.get(`/admin/orders/${uuid}`),
  clearRisk:         (uuid: string, reason?: string) => http.post(`/admin/orders/${uuid}/clear-risk`,          { reason }),
  refund:            (uuid: string, p: { reason: string; metadata?: Record<string, unknown> }) => http.post(`/admin/orders/${uuid}/refund`,            p),
  markRefunded:      (uuid: string, p: { reason: string; metadata?: Record<string, unknown> }) => http.post(`/admin/orders/${uuid}/mark-refunded`,      p),
  fail:              (uuid: string, p: { reason: string; metadata?: Record<string, unknown> }) => http.post(`/admin/orders/${uuid}/fail`,               p),
  cancel:            (uuid: string, p: { reason: string }) => http.post(`/admin/orders/${uuid}/cancel`,            p),
  // M17 additions
  retryPayout:       (uuid: string, reason?: string) => http.post(`/admin/orders/${uuid}/retry-payout`,       { reason }),
  resumeFromHold:    (uuid: string, p: { reason: string; target_status: string }) => http.post(`/admin/orders/${uuid}/resume-from-hold`,    p),
  markPayoutVerified:(uuid: string, p: { reason: string; settlement_txid?: string }) => http.post(`/admin/orders/${uuid}/mark-payout-verified`, p),
  swapTimeline:      (uuid: string) => http.get(`/admin/orders/${uuid}/swap-timeline`),
  execution:         (uuid: string) => http.get(`/admin/orders/${uuid}/execution`),
}

// ── Exchange Platform — Liquidity Providers ───────────────────────────────────
export const AdminProviderApi = {
  list: () => http.get('/admin/liquidity-providers'),
  show: (id: number) => http.get(`/admin/liquidity-providers/${id}`),
  create: (p: Record<string, unknown>) => http.post('/admin/liquidity-providers', p),
  update: (id: number, p: Record<string, unknown>) => http.patch(`/admin/liquidity-providers/${id}`, p),
  activate:     (id: number) => http.post(`/admin/liquidity-providers/${id}/activate`),
  deactivate:   (id: number) => http.post(`/admin/liquidity-providers/${id}/deactivate`),
  resetCircuit: (id: number) => http.post(`/admin/liquidity-providers/${id}/reset-circuit`),
  addAccount: (id: number, p: Record<string, unknown>) => http.post(`/admin/liquidity-providers/${id}/accounts`, p),
  updateAccount: (providerId: number, accountId: number, p: Record<string, unknown>) =>
    http.patch(`/admin/liquidity-providers/${providerId}/accounts/${accountId}`, p),
  reorder: (order: number[]) => http.post('/admin/liquidity-providers/reorder', { order }),
}

// ── Exchange Platform — Webhook Events ────────────────────────────────────────
export const AdminWebhookApi = {
  list: (params?: Record<string, unknown>) => http.get('/admin/webhook-events', { params }),
  show: (id: number) => http.get(`/admin/webhook-events/${id}`),
  retry: (id: number) => http.post(`/admin/webhook-events/${id}/retry`),
}

// ── Exchange Platform — Exchange Pairs ────────────────────────────────────────
export const AdminExchangePairApi = {
  list: (params?: Record<string, unknown>) => http.get('/admin/exchange-pairs', { params }),
  show: (id: number) => http.get(`/admin/exchange-pairs/${id}`),
  create: (p: Record<string, unknown>) => http.post('/admin/exchange-pairs', p),
  update: (id: number, p: Record<string, unknown>) => http.patch(`/admin/exchange-pairs/${id}`, p),
  destroy: (id: number, hard = false) => http.delete(`/admin/exchange-pairs/${id}`, { params: hard ? { hard: 1 } : {} }),
  toggleFeatured: (id: number) => http.post(`/admin/exchange-pairs/${id}/toggle-featured`),
  toggleAvailable: (id: number) => http.post(`/admin/exchange-pairs/${id}/toggle-available`),
  triggerSync: () => http.post('/admin/exchange-pairs/sync'),
  suggested: () => http.get('/admin/exchange-pairs/suggested'),
}

// ── Exchange Platform — Reconciliation ────────────────────────────────────────
export const AdminReconciliationApi = {
  runs: (params?: Record<string, unknown>) => http.get('/admin/reconciliation/runs', { params }),
  showRun: (id: number) => http.get(`/admin/reconciliation/runs/${id}`),
  triggerRun: (p: { date: string; scope?: string; async?: boolean }) =>
    http.post('/admin/reconciliation/runs', p),
  items: (params?: Record<string, unknown>) => http.get('/admin/reconciliation/items', { params }),
  showItem: (id: number) => http.get(`/admin/reconciliation/items/${id}`),
  resolveItem: (id: number, resolution_notes: string) =>
    http.post(`/admin/reconciliation/items/${id}/resolve`, { resolution_notes }),
  treasury: () => http.get('/admin/reconciliation/treasury'),
}

// ── Exchange Platform — Compliance ────────────────────────────────────────────
export const AdminComplianceApi = {
  jurisdictionRules: (params?: Record<string, unknown>) => http.get('/admin/compliance/jurisdiction-rules', { params }),
  createRule: (p: Record<string, unknown>) => http.post('/admin/compliance/jurisdiction-rules', p),
  updateRule: (id: number, p: Record<string, unknown>) => http.patch(`/admin/compliance/jurisdiction-rules/${id}`, p),
  riskCases: (params?: Record<string, unknown>) => http.get('/admin/compliance/risk-cases', { params }),
  showCase: (id: number) => http.get(`/admin/compliance/risk-cases/${id}`),
  updateCase: (id: number, p: Record<string, unknown>) => http.patch(`/admin/compliance/risk-cases/${id}`, p),
  screeningResults: (params?: Record<string, unknown>) => http.get('/admin/compliance/screening-results', { params }),
  screenUser: (userId: number) => http.post(`/admin/compliance/screen-user/${userId}`),
}

export const AdminReferralApi = {
  stats: () => http.get('/admin/referrals/stats'),
  rewards: (params?: Record<string, unknown>) => http.get('/admin/referrals/rewards', { params }),
  settings: () => http.get('/admin/referrals/settings'),
  updateSettings: (p: Record<string, unknown>) => http.patch('/admin/referrals/settings', p),
  manualReward: (p: { referrer_id: number; referred_id?: number; currency_id: number; amount: string; notes?: string }) => http.post('/admin/referrals/manual-reward', p),
  cancelReward: (id: number) => http.post(`/admin/referrals/rewards/${id}/cancel`),
}

// ── Blockchain monitoring (M9 / M11) ─────────────────────────────────────────
// These are read through the swap timeline per-order; no dedicated list endpoint exists yet.
// The data is fetched per-order via AdminOrderApi.swapTimeline(uuid).
// These helpers provide typed wrappers for the per-order data shown in standalone pages.
export const AdminBlockchainApi = {
  // No list endpoint — data comes from swap timeline per order
  // Used by blockchain-deposits and blockchain-payouts pages to browse orders
  ordersWithDeposits: (params?: Record<string, unknown>) =>
    http.get('/admin/orders', { params: { ...params, has_deposit: true } }),
  ordersWithPayouts: (params?: Record<string, unknown>) =>
    http.get('/admin/orders', { params: { ...params, has_payout: true } }),
}

// ── Reconciliation Cases (M12) ────────────────────────────────────────────────
export const AdminReconciliationCasesApi = {
  summary: () => http.get('/admin/reconciliation/cases/summary'),
  list: (params?: Record<string, unknown>) => http.get('/admin/reconciliation/cases', { params }),
  show: (uuid: string) => http.get(`/admin/reconciliation/cases/${uuid}`),
  resolve: (uuid: string, resolution: string) =>
    http.post(`/admin/reconciliation/cases/${uuid}/resolve`, { resolution }),
  escalate: (uuid: string) =>
    http.post(`/admin/reconciliation/cases/${uuid}/escalate`),
  investigate: (uuid: string) =>
    http.post(`/admin/reconciliation/cases/${uuid}/investigate`),
}

// ── Recovery Actions (M13) ────────────────────────────────────────────────────
export const AdminRecoveryActionsApi = {
  list: (params?: Record<string, unknown>) => http.get('/admin/recovery-actions', { params }),
  show: (uuid: string) => http.get(`/admin/recovery-actions/${uuid}`),
  create: (p: {
    order_uuid: string
    action_type: string
    reason: string
    reconciliation_case_uuid?: string
    metadata?: Record<string, unknown>
    target_status?: string
  }) => http.post('/admin/recovery-actions', p),
  cancel: (uuid: string) => http.post(`/admin/recovery-actions/${uuid}/cancel`),
}

// ── Health & Operations ────────────────────────────────────────────────────────
export const HealthApi = {
  check: () => http.get('/health'),
}

// ── Finance Dashboard (M10) ───────────────────────────────────────────────────
export const AdminFinanceApi = {
  summary: () => http.get('/admin/finance/summary'),
}

// ── Ledger Browser (M10) ──────────────────────────────────────────────────────
export const AdminLedgerApi = {
  accounts: (params?: Record<string, unknown>) => http.get('/admin/ledger/accounts', { params }),
  account: (id: number | string) => http.get(`/admin/ledger/accounts/${id}`),
  journals: (params?: Record<string, unknown>) => http.get('/admin/ledger/journals', { params }),
  journal: (id: number | string) => http.get(`/admin/ledger/journals/${id}`),
  trialBalance: (params?: Record<string, unknown>) => http.get('/admin/ledger/trial-balance', { params }),
}

// ── Wallet Holds / Transactions (M10) ─────────────────────────────────────────
export const AdminWalletHoldsApi = {
  holds: (walletId: string | number, params?: Record<string, unknown>) =>
    http.get(`/admin/wallets/${walletId}/holds`, { params }),
  transactions: (walletId: string | number, params?: Record<string, unknown>) =>
    http.get(`/admin/wallets/${walletId}/transactions`, { params }),
}

// ── Reconciliation Engine Dashboard (M08, actual path) ───────────────────────
export const AdminReconEngineApi = {
  dashboard: () => http.get('/admin/reconciliation-engine/dashboard'),
}

// ── Governance Summary (M10 / M09b) ──────────────────────────────────────────
export const AdminGovernanceApi = {
  summary: () => http.get('/admin/governance/summary'),
  approvalRequests: (params?: Record<string, unknown>) => http.get('/admin/approval-requests', { params }),
  permissionHistory: (params?: Record<string, unknown>) => http.get('/admin/permission-history', { params }),
}
