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
