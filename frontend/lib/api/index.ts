import { http } from './http'
import type {
  RegisterPayload, LoginPayload, ResetPayload,
  CalcPayload, ExchangeFilters, ExchangeCreatePayload,
  ProfilePayload, PasswordPayload, TicketPayload,
  SubscriptionOrderPayload,
} from '../types'

export const AuthApi = {
  register: async (p: RegisterPayload) => {
    const res = await http.post('/auth/register', p)
    return res
  },
  login: async (p: LoginPayload) => {
    const res = await http.post('/auth/login', p)
    return res
  },
  logout: async () => {
    const res = await http.post('/auth/logout')
    return res
  },
  forgotPassword: (p: { email: string }) => http.post('/auth/forgot-password', p),
  resetPassword: (p: ResetPayload) => http.post('/auth/reset-password', p),
}

export const CurrencyApi = {
  list: () => http.get('/currencies'),
  feeTiers: () => http.get('/fee-tiers'),
}

export const PaymentMethodApi = {
  list: () => http.get('/payment-methods'),
}

export const ExchangeApi = {
  calculate: (p: CalcPayload) => http.post('/exchange/calculate', p),
  list: (params: ExchangeFilters) => http.get('/exchange-requests', { params }),
  create: (p: ExchangeCreatePayload | FormData) => 
    http.post('/exchange-requests', p, p instanceof FormData ? { headers: { 'Content-Type': 'multipart/form-data' } } : undefined),
  show: (id: string) => http.get(`/exchange-requests/${id}`),
}

export const GuestExchangeApi = {
  create: (fd: FormData) => http.post('/guest/exchange', fd, { headers: { 'Content-Type': 'multipart/form-data' } }),
  show: (ref: string) => http.get(`/guest/exchange/${ref}`),
  uploadProof: (ref: string, fd: FormData) => http.post(`/guest/exchange/${ref}/proof`, fd, { headers: { 'Content-Type': 'multipart/form-data' } }),
}

export const WalletApi = {
  list: () => http.get('/wallets'),
  show: (currency: string) => http.get(`/wallets/${currency}`),
}

export const KycApi = {
  list: () => http.get('/kyc/documents'),
  upload: (fd: FormData) => http.post('/kyc/documents', fd, { headers: { 'Content-Type': 'multipart/form-data' } }),
}

export const SupportTicketApi = {
  list: () => http.get('/support-tickets'),
  create: (p: TicketPayload) => http.post('/support-tickets', p),
  show: (id: string) => http.get(`/support-tickets/${id}`),
  addMessage: (id: string, p: { body: string }) => http.post(`/support-tickets/${id}/messages`, p),
}

export const NotificationApi = {
  list: () => http.get('/notifications'),
  markAllRead: () => http.post('/notifications/read-all'),
  markRead: (id: string) => http.post(`/notifications/${id}/read`),
}

export const ProfileApi = {
  show: () => http.get('/me'),
  update: (p: ProfilePayload) => http.patch('/me', p),
  changePassword: (p: PasswordPayload) => http.post('/me/password', p),
  sessions: () => http.get('/me/sessions'),
  revokeSession: (id: string) => http.delete(`/me/sessions/${id}`),
  sendVerification: () => http.post('/auth/email/send-verification'),
  verifyEmail: (hash: string) => http.get(`/auth/email/verify/${hash}`),
  enable2fa: () => http.post('/me/2fa/enable', {}),
  confirm2fa: (p: { password: string }) => http.post('/me/2fa/confirm', p),
  disable2fa: (p: { password: string }) => http.post('/me/2fa/disable', p),
}

export const toFormData = (file: File, extra: Record<string, string> = {}): FormData => {
  const fd = new FormData()
  fd.append('file', file)
  Object.entries(extra).forEach(([k, v]) => fd.append(k, v))
  return fd
}

export const SubscriptionApi = {
  services: () => http.get('/subscription-services'),
  paymentMethods: () => http.get('/subscription-payment-methods'),
  list: () => http.get('/subscription-orders'),
  create: (p: SubscriptionOrderPayload) => {
    const fd = new FormData()
    Object.entries(p).forEach(([k, v]) => { if (v !== undefined) fd.append(k, v instanceof File ? v : String(v)) })
    return http.post('/subscription-orders', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
  },
  show: (id: number) => http.get(`/subscription-orders/${id}`),
}

export const PublicSettingApi = {
  get: () => http.get('/public-settings'),
}

export const FundingApi = {
  currencies: () => http.get('/funding/currencies'),
  walletAddresses: (currencyId: number) => http.get(`/funding/currencies/${currencyId}/addresses`),
  submitDeposit: (fd: FormData) => http.post('/funding/deposit', fd, { headers: { 'Content-Type': 'multipart/form-data' } }),
  history: () => http.get('/funding/deposits'),
  show: (id: number) => http.get(`/funding/deposits/${id}`),
}

export const WithdrawalApi = {
  currencies: () => http.get('/withdrawal/currencies'),
  calculateFee: (p: { currency_id: number; amount: string }) => http.post('/withdrawal/calculate-fee', p),
  submit: (p: object) => http.post('/withdrawal/withdraw', p),
  history: () => http.get('/withdrawal/withdrawals'),
  show: (id: number) => http.get(`/withdrawal/withdrawals/${id}`),
}

export const NetworkApi = {
  list: (params?: { deposit_enabled?: boolean; withdrawal_enabled?: boolean }) =>
    http.get('/networks', { params }),
  forCurrency: (currencyId: number) =>
    http.get(`/currencies/${currencyId}/networks`),
  forPair: (sellAsset: string, buyAsset: string) =>
    http.get(`/pairs/${sellAsset}/${buyAsset}/networks`),
  minAmount: (sellAsset: string, buyAsset: string, sellNetwork?: string, buyNetwork?: string) =>
    http.get('/exchange/min-amount', { params: { sell_asset: sellAsset, buy_asset: buyAsset, sell_network: sellNetwork, buy_network: buyNetwork } }),
  estimate: (sellAsset: string, buyAsset: string, sellAmount: string, sellNetwork?: string, buyNetwork?: string) =>
    http.get('/exchange/estimate', { params: { sell_asset: sellAsset, buy_asset: buyAsset, sell_amount: sellAmount, sell_network: sellNetwork, buy_network: buyNetwork } }),
}

export const QuoteApi = {
  request: (p: {
    sell_asset: string
    buy_asset: string
    sell_amount: string
    sell_network?: string
    buy_network?: string
    provider?: string
  }) => http.post('/quotes', p),

  get: (quoteId: string) => http.get(`/quotes/${quoteId}`),

  list: () => http.get('/quotes'),

  accept: (quoteId: string) => http.post(`/quotes/${quoteId}/accept`),
}

export const SwapQuoteApi = {
  /** GET /v1/swap/quote — public estimate, no auth required */
  estimate: (params: {
    from_currency: string
    to_currency: string
    from_network?: string
    to_network?: string
    amount: string
  }) => http.get('/swap/quote', { params }),

  /** POST /v1/swap/quote — authenticated, creates persisted Quote */
  create: (p: {
    from_currency: string
    to_currency: string
    from_network?: string
    to_network?: string
    amount: string
    idempotency_key?: string
  }, idempotencyKey?: string) => http.post('/swap/quote', p, idempotencyKey ? { headers: { 'X-Idempotency-Key': idempotencyKey } } : undefined),

  /** GET /v1/swap/quote/{uuid} — authenticated, retrieve by UUID */
  get: (uuid: string) => http.get(`/swap/quote/${uuid}`),
}

export const OrderApi = {
  create: (p: {
    quote_id: string
    destination_address: string
    destination_memo?: string
    idempotency_key?: string
  }) => http.post('/orders', p, p.idempotency_key ? { headers: { 'X-Idempotency-Key': p.idempotency_key } } : undefined),

  get: (orderId: string) => http.get(`/orders/${orderId}`),

  list: () => http.get('/orders'),

  cancel: (orderId: string, reason?: string) =>
    http.post(`/orders/${orderId}/cancel`, { reason }),

  /** Exchange the Sanctum PAT for a short-lived (90s) single-use stream token */
  streamToken: (orderId: string) =>
    http.post<{ stream_token: string; expires_in: number }>(`/orders/${orderId}/stream-token`),
}

/** Guest live orders: no login, no KYC. Reads and cancels need the per-order token. */
export const GuestOrderApi = {
  create: (p: {
    quote_id: string
    destination_address: string
    destination_memo?: string | null
    refund_address?: string | null
    email?: string | null
  }) => http.post('/guest/orders', p),

  get: (orderId: string, token: string) =>
    http.get(`/guest/orders/${orderId}`, { headers: { 'X-Guest-Token': token } }),

  cancel: (orderId: string, token: string) =>
    http.post(`/guest/orders/${orderId}/cancel`, {}, { headers: { 'X-Guest-Token': token } }),
}

export const ExchangePairApi = {
  popular: () => http.get('/exchange-pairs/popular'),
  list: (params?: Record<string, unknown>) => http.get('/exchange-pairs', { params }),
}

export const ReferralApi = {
  stats: () => http.get('/me/referrals'),
}

export const MarketApi = {
  overview: () => http.get('/market/overview'),
  coins: (period?: string) => http.get('/market/coins', { params: { period } }),
  pairs: () => http.get('/market/pairs'),
  exchangers: (params?: { sell?: string; buy?: string; amount?: number }) => http.get('/market/exchangers', { params }),
  exchangerProfile: (identifier: string) => http.get(`/market/exchangers/${identifier}`),
  reviews: (identifier: string, rating?: number) => http.get(`/market/exchangers/${identifier}/reviews`, { params: { rating } }),
  submitReview: (identifier: string, data: { order_id?: string; rating: number; speed_rating?: number; rate_accuracy_rating?: number; reliability_rating?: number; title: string; review_text: string }) =>
    http.post(`/market/exchangers/${identifier}/reviews`, data),
  voteHelpful: (reviewId: number) => http.post(`/market/reviews/${reviewId}/helpful`),
  partners: () => http.get('/partners'),
}

