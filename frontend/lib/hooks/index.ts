'use client'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'
import { toast } from 'sonner'
import {
  WalletApi, ExchangeApi, CurrencyApi, PaymentMethodApi,
  KycApi, SupportTicketApi, NotificationApi, ProfileApi, AuthApi, SubscriptionApi, PublicSettingApi,
  FundingApi, WithdrawalApi, ReferralApi, MarketApi
} from '../api'
import type {
  TickerItem,
  ExchangeFilters, ExchangeCreatePayload, TicketPayload,
  ProfilePayload, PasswordPayload, SubscriptionOrderPayload,
  WithdrawPayload,
} from '../types'
import { useAuthStore } from '../stores/authStore'
import { useDebouncedValue } from './useDebouncedValue'
import { clearToken } from '../api/http'
import { useOrderSSE } from './useOrderSSE'

export { useDebouncedValue }

// ── Auth ──────────────────────────────────────────────────────────────────────
// A 401 from /me is the settled "guest" answer. Never refetch it on focus, reconnect
// or a new observer mount: a refetch with no data flips the query back to pending,
// which made the landing hero swap to its skeleton and remount the quote widget.
// Login clears ['me'] (auth page), so the next /me runs fresh.
const isGuestResult = (query: { state: { error: unknown } }) =>
  (query.state.error as any)?.response?.status === 401
const unlessGuest = (query: { state: { error: unknown } }) => !isGuestResult(query)

export function useProfile({ enabled = true }: { enabled?: boolean } = {}) {
  const setUser = useAuthStore((s) => s.setUser)

  return useQuery({
    queryKey: ['me'],
    queryFn: () => ProfileApi.show().then((r) => {
      const user = r.data?.user ?? r.data?.data ?? r.data
      setUser(user)
      return user
    }),
    // The HttpOnly cookie is sent automatically via withCredentials. Don't gate on
    // getToken() since that only reads localStorage, not the HttpOnly cookie.
    enabled,
    staleTime: 5 * 60_000,
    refetchOnWindowFocus: unlessGuest,
    refetchOnReconnect: unlessGuest,
    retryOnMount: unlessGuest,
    retry: (failureCount, error: any) => {
      if (error?.response?.status === 401 || error?.response?.status === 403) return false
      return failureCount < 2
    },
  })
}

export function useLogout() {
  const clear = useAuthStore((s) => s.clear)
  const qc = useQueryClient()
  return useMutation({
    mutationFn: AuthApi.logout,
    onSuccess: () => { clear(); clearToken(); qc.clear(); window.location.href = '/auth' },
    onError: () => { clear(); clearToken(); qc.clear(); window.location.href = '/auth' },
  })
}

// ── Currencies ────────────────────────────────────────────────────────────────
export function useCurrencies() {
  return useQuery({
    queryKey: ['currencies'],
    queryFn: () => CurrencyApi.list().then((r) => { const d = r.data.data ?? r.data; return Array.isArray(d) ? d : [] }),
    staleTime: 5 * 60_000,
  })
}

// Live ticker: polls every 60 s; React Query keeps the last good data if a refetch fails.
export function useMarketTicker() {
  return useQuery({
    queryKey: ['market-ticker'],
    queryFn: () => MarketApi.ticker().then((r) => (r.data?.data ?? []) as TickerItem[]),
    staleTime: 55_000,
    refetchInterval: 60_000,
    refetchIntervalInBackground: false,
    retry: 1,
  })
}
export function useFeeTiers() {
  return useQuery({
    queryKey: ['fee-tiers'],
    queryFn: () => CurrencyApi.feeTiers().then((r) => { const d = r.data.data ?? r.data; return Array.isArray(d) ? d : [] }),
    staleTime: 10 * 60_000,
  })
}

// ── Payment Methods ───────────────────────────────────────────────────────────
export function usePaymentMethods() {
  return useQuery({
    queryKey: ['payment-methods'],
    queryFn: () => PaymentMethodApi.list().then((r) => { const d = r.data.data ?? r.data; return Array.isArray(d) ? d : [] }),
    staleTime: 5 * 60_000,
  })
}

// ── Wallets ───────────────────────────────────────────────────────────────────
export function useWallets() {
  return useQuery({
    queryKey: ['wallets'],
    queryFn: () => WalletApi.list().then((r) => r.data.data ?? r.data),
  })
}

export function useWallet(currency: string) {
  return useQuery({
    queryKey: ['wallets', currency],
    queryFn: () => WalletApi.show(currency).then((r) => r.data.data ?? r.data),
  })
}

// ── Exchange ──────────────────────────────────────────────────────────────────
export function useExchangeRequests(filters: ExchangeFilters = {}) {
  return useQuery({
    queryKey: ['exchange-requests', filters],
    queryFn: () => ExchangeApi.list(filters).then((r) => r.data),
  })
}

export function useCreateExchange() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (p: ExchangeCreatePayload | FormData) => ExchangeApi.create(p),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['wallets'] })
      qc.invalidateQueries({ queryKey: ['exchange-requests'] })
      toast.success('Exchange submitted')
    },
    onError: (e: unknown) =>
      toast.error((e as { response?: { data?: { message?: string } } })?.response?.data?.message ?? 'Something went wrong'),
  })
}

// ── KYC ───────────────────────────────────────────────────────────────────────
export function useKycDocuments() {
  return useQuery({
    queryKey: ['kyc'],
    queryFn: () => KycApi.list().then((r) => r.data.documents ?? r.data.data ?? r.data),
  })
}

export function useUploadKyc() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (fd: FormData) => KycApi.upload(fd),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['kyc'] }); toast.success('Document uploaded') },
    onError: () => toast.error('Upload failed'),
  })
}

// ── Support ───────────────────────────────────────────────────────────────────
export function useSupportTickets() {
  return useQuery({
    queryKey: ['tickets'],
    queryFn: () => SupportTicketApi.list().then((r) => r.data.data ?? r.data),
  })
}

export function useSupportTicket(id: string) {
  return useQuery({
    queryKey: ['tickets', id],
    queryFn: () => SupportTicketApi.show(id).then((r) => r.data.data ?? r.data),
  })
}

export function useCreateTicket() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (p: TicketPayload) => SupportTicketApi.create(p),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['tickets'] }); toast.success('Ticket created') },
    onError: () => toast.error('Failed to create ticket'),
  })
}

export function useAddTicketMessage(id: string) {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (p: { body: string }) => SupportTicketApi.addMessage(id, p),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['tickets', id] }),
    onError: () => toast.error('Failed to send message'),
  })
}

// ── Notifications ─────────────────────────────────────────────────────────────
export function useNotifications() {
  return useQuery({
    queryKey: ['notifications'],
    queryFn: () => NotificationApi.list().then((r) => r.data.data ?? r.data),
    refetchInterval: 30_000,
  })
}

export function useMarkAllRead() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: NotificationApi.markAllRead,
    onSuccess: () => qc.invalidateQueries({ queryKey: ['notifications'] }),
  })
}

export function useMarkRead() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (id: string) => NotificationApi.markRead(id),
    onSuccess: () => qc.invalidateQueries({ queryKey: ['notifications'] }),
  })
}

// ── Profile ───────────────────────────────────────────────────────────────────
export function useUpdateProfile() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (p: ProfilePayload) => ProfileApi.update(p),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['me'] }); toast.success('Profile updated') },
    onError: () => toast.error('Update failed'),
  })
}

export function useChangePassword() {
  return useMutation({
    mutationFn: (p: PasswordPayload) => ProfileApi.changePassword(p),
    onSuccess: () => toast.success('Password changed'),
    onError: () => toast.error('Failed to change password'),
  })
}

export function useSessions() {
  return useQuery({
    queryKey: ['sessions'],
    queryFn: () => ProfileApi.sessions().then((r) => r.data.data ?? r.data),
  })
}

export function useRevokeSession() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (id: string) => ProfileApi.revokeSession(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['sessions'] }); toast.success('Session revoked') },
  })
}

// ── Subscriptions ────────────────────────────────────────────────────────────────
export function useSubscriptionServices() {
  return useQuery({
    queryKey: ['subscription-services'],
    queryFn: () => SubscriptionApi.services().then((r) => r.data.data ?? r.data),
    staleTime: 5 * 60_000,
  })
}

export function useSubscriptionPaymentMethods() {
  return useQuery({
    queryKey: ['subscription-payment-methods'],
    queryFn: () => SubscriptionApi.paymentMethods().then((r) => r.data.data ?? r.data),
    staleTime: 10 * 60_000,
  })
}

export function usePublicSettings() {
  return useQuery({
    queryKey: ['public-settings'],
    queryFn: () => PublicSettingApi.get().then((r) => r.data.data ?? r.data),
    staleTime: 5 * 60_000, // 5 minute cache instead of 30
    gcTime: 30 * 60_000, // Keep in memory for 30 min but fetch new data after 5 min
  })
}

export function useSubscriptionOrders() {
  return useQuery({
    queryKey: ['subscription-orders'],
    queryFn: () => SubscriptionApi.list().then((r) => r.data.data ?? r.data),
  })
}

export function useCreateSubscriptionOrder() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (p: SubscriptionOrderPayload) => SubscriptionApi.create(p),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['subscription-orders'] })
      toast.success('Order submitted — we\'ll activate it within 30 minutes')
    },
    onError: (e: unknown) =>
      toast.error((e as { response?: { data?: { message?: string } } })?.response?.data?.message ?? 'Submission failed'),
  })
}

export function useSendVerificationEmail() {
  return useMutation({
    mutationFn: ProfileApi.sendVerification,
    onSuccess: () => toast.success('Verification email sent — check your inbox'),
    onError: () => toast.error('Failed to send verification email'),
  })
}

export function useToggle2fa(enabled: boolean, password?: string) {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: async () => {
      if (enabled) {
        return ProfileApi.disable2fa({ password: password ?? '' })
      } else {
        return ProfileApi.enable2fa()
      }
    },
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['me'] })
      toast.success(enabled ? '2FA disabled' : '2FA enabled')
    },
    onError: () => toast.error('Failed to update 2FA'),
  })
}

// ── Funding (Deposit) ─────────────────────────────────────────────────────────
export function useFundingCurrencies() {
  return useQuery({
    queryKey: ['funding-currencies'],
    queryFn: () => FundingApi.currencies().then((r) => r.data.currencies ?? r.data.data ?? r.data),
    staleTime: 5 * 60_000,
  })
}

export function useWalletAddresses(currencyId: number | null) {
  return useQuery({
    queryKey: ['wallet-addresses', currencyId],
    queryFn: () => FundingApi.walletAddresses(currencyId!).then((r) => r.data),
    enabled: !!currencyId,
  })
}

export function useDepositHistory() {
  return useQuery({
    queryKey: ['deposit-history'],
    queryFn: () => FundingApi.history().then((r) => r.data.deposits ?? r.data.data ?? r.data),
  })
}

export function useSubmitDeposit() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (fd: FormData) => FundingApi.submitDeposit(fd),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['deposit-history'] })
      qc.invalidateQueries({ queryKey: ['wallets'] })
      toast.success('Deposit request submitted — admin will confirm shortly')
    },
    onError: (e: unknown) =>
      toast.error((e as { response?: { data?: { message?: string } } })?.response?.data?.message ?? 'Submission failed'),
  })
}

// ── Withdrawal ────────────────────────────────────────────────────────────────
export function useWithdrawalCurrencies() {
  return useQuery({
    queryKey: ['withdrawal-currencies'],
    queryFn: () => WithdrawalApi.currencies().then((r) => r.data.currencies ?? r.data.data ?? r.data),
  })
}

export function useWithdrawalHistory() {
  return useQuery({
    queryKey: ['withdrawal-history'],
    queryFn: () => WithdrawalApi.history().then((r) => r.data.withdrawals ?? r.data.data ?? r.data),
  })
}

export function useSubmitWithdrawal() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (p: WithdrawPayload) => WithdrawalApi.submit(p),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['withdrawal-history'] })
      qc.invalidateQueries({ queryKey: ['wallets'] })
      toast.success('Withdrawal request submitted — pending admin approval')
    },
    onError: (e: unknown) =>
      toast.error((e as { response?: { data?: { message?: string } } })?.response?.data?.message ?? 'Submission failed'),
  })
}

// ── Quote & Order (new provider-backed flow) ──────────────────────────────────
import { NetworkApi, QuoteApi, OrderApi, SwapQuoteApi } from '../api'
import type { QuoteRequest, OrderCreatePayload } from '../types'

export function useNetworks(params?: { deposit_enabled?: boolean }) {
  return useQuery({
    queryKey: ['networks', params],
    queryFn: () => NetworkApi.list(params).then((r) => r.data.data ?? r.data),
    staleTime: 10 * 60_000,
  })
}

export function useNetworksForPair(sellAsset: string | null, buyAsset: string | null) {
  return useQuery({
    queryKey: ['networks-pair', sellAsset, buyAsset],
    queryFn: () => NetworkApi.forPair(sellAsset!, buyAsset!).then((r) => r.data),
    enabled: !!sellAsset && !!buyAsset,
    staleTime: 5 * 60_000,
  })
}

export function useRequestQuote() {
  return useMutation({
    mutationFn: (p: QuoteRequest) => QuoteApi.request(p).then((r) => r.data),
    onError: (e: unknown) =>
      toast.error(
        (e as { response?: { data?: { message?: string } } })?.response?.data?.message ?? 'Could not get a quote'
      ),
  })
}

export function useQuote(quoteId: string | null) {
  return useQuery({
    queryKey: ['quote', quoteId],
    queryFn: () => QuoteApi.get(quoteId!).then((r) => r.data),
    enabled: !!quoteId,
    refetchInterval: (data: unknown) => {
      const q = data as { status?: string; seconds_until_expiry?: number } | null
      if (!q || q.status !== 'pending') return false
      // Refresh every 5 s so the countdown stays accurate
      return 5_000
    },
  })
}

export function useAcceptQuote() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (quoteId: string) => QuoteApi.accept(quoteId).then((r) => r.data),
    onSuccess: (_, quoteId) => {
      qc.invalidateQueries({ queryKey: ['quote', quoteId] })
    },
    onError: (e: unknown) => {
      const code = (e as { response?: { data?: { code?: string; message?: string } } })?.response?.data
      if (code?.code === 'QUOTE_EXPIRED') {
        toast.error('This quote has expired. Please request a new one.')
      } else {
        toast.error(code?.message ?? 'Could not accept the quote')
      }
    },
  })
}

export function useCreateOrder() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (p: OrderCreatePayload) => OrderApi.create(p).then((r) => r.data),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['orders'] })
    },
    onError: (e: unknown) =>
      toast.error(
        (e as { response?: { data?: { message?: string } } })?.response?.data?.message ?? 'Could not create the order'
      ),
  })
}

export function useOrder(orderId: string | null) {
  const qc = useQueryClient()
  const [sseExhausted, setSseExhausted] = useState(false)

  const TERMINAL = ['completed', 'failed', 'refunded', 'cancelled']
  const SLOW_POLL = ['provider_hold', 'amount_mismatch', 'reconciliation_required']

  // Base query — provides initial data and polling fallback
  const query = useQuery({
    queryKey: ['order', orderId],
    queryFn: () => OrderApi.get(orderId!).then((r) => r.data),
    enabled: !!orderId,
    refetchInterval: (data: unknown) => {
      const o = data as { status?: string } | null
      if (!o) return 10_000
      if (TERMINAL.includes(o.status ?? '')) return false
      // If SSE is live, poll slowly as a heartbeat / reconnect fallback
      if (!sseExhausted) return 30_000
      // SSE exhausted — fall back to fast polling
      if (SLOW_POLL.includes(o.status ?? '')) return 30_000
      return 10_000
    },
  })

  const currentStatus = (query.data as { status?: string } | null)?.status ?? null
  const isTerminal = currentStatus ? TERMINAL.includes(currentStatus) : false

  // SSE — enabled only for active (non-terminal) orders
  useOrderSSE({
    orderId,
    enabled: !!orderId && !isTerminal,
    onUpdate: (order) => {
      qc.setQueryData(['order', orderId], order)
    },
    onConfirmations: (count, txid) => {
      qc.setQueryData(['order', orderId], (prev: unknown) => {
        if (!prev || typeof prev !== 'object') return prev
        return { ...prev, deposit_confirmations: count, deposit_txid: txid ?? (prev as { deposit_txid?: string }).deposit_txid }
      })
    },
    onTerminal: (status) => {
      qc.invalidateQueries({ queryKey: ['order', orderId] })
      qc.invalidateQueries({ queryKey: ['orders'] })
      if (status === 'completed') {
        toast.success('Your exchange is complete!', {
          description: 'Funds have been sent to your destination wallet.',
          duration: 8_000,
        })
      } else if (status === 'failed') {
        toast.error('Order failed', {
          description: 'Something went wrong. Contact support if funds were sent.',
          duration: 10_000,
        })
      } else if (status === 'payout_verified') {
        toast.success('Payout verified', {
          description: 'Your funds are confirmed on-chain and completing shortly.',
          duration: 6_000,
        })
      }
    },
    onExhausted: () => setSseExhausted(true),
  })

  return query
}

// ── Swap Quote (M5 public endpoint) ──────────────────────────────────────────
export function useSwapQuoteEstimate(params: {
  from_currency: string
  to_currency: string
  from_network?: string
  to_network?: string
  amount: string
} | null) {
  return useQuery({
    queryKey: ['swap-quote-estimate', params],
    queryFn: () => SwapQuoteApi.estimate(params!).then((r) => r.data),
    enabled: !!params && parseFloat(params.amount) > 0,
    staleTime: 15_000,
    refetchInterval: 15_000,
  })
}

export function useOrders() {
  return useQuery({
    queryKey: ['orders'],
    queryFn: () => OrderApi.list().then((r) => {
      const d = r.data.data ?? r.data
      return Array.isArray(d) ? d : []
    }),
  })
}

export function useCancelOrder() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ orderId, reason }: { orderId: string; reason?: string }) =>
      OrderApi.cancel(orderId, reason).then((r) => r.data),
    onSuccess: (_, { orderId }) => {
      qc.invalidateQueries({ queryKey: ['order', orderId] })
      qc.invalidateQueries({ queryKey: ['orders'] })
      toast.success('Order cancelled')
    },
    onError: (e: unknown) =>
      toast.error(
        (e as { response?: { data?: { message?: string } } })?.response?.data?.message ?? 'Could not cancel the order'
      ),
  })
}

// ── Referrals ─────────────────────────────────────────────────────────────────
export function useReferralStats() {
  return useQuery({
    queryKey: ['referrals'],
    queryFn: () => ReferralApi.stats().then((r) => r.data.data ?? r.data),
  })
}

// ── Admin: Reconciliation Cases (M12) ─────────────────────────────────────────
import { AdminReconciliationCasesApi, AdminRecoveryActionsApi } from '../api/admin'

export function useReconciliationCasesSummary() {
  return useQuery({
    queryKey: ['recon-cases-summary'],
    queryFn: () => AdminReconciliationCasesApi.summary().then((r) => r.data),
    refetchInterval: 60_000,
  })
}

export function useReconciliationCases(params?: Record<string, unknown>) {
  return useQuery({
    queryKey: ['recon-cases', params],
    queryFn: () => AdminReconciliationCasesApi.list(params).then((r) => r.data),
    refetchInterval: 30_000,
  })
}

export function useResolveCase() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: ({ uuid, resolution }: { uuid: string; resolution: string }) =>
      AdminReconciliationCasesApi.resolve(uuid, resolution),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['recon-cases'] }); qc.invalidateQueries({ queryKey: ['recon-cases-summary'] }); toast.success('Case resolved') },
    onError: () => toast.error('Failed to resolve case'),
  })
}

export function useEscalateCase() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (uuid: string) => AdminReconciliationCasesApi.escalate(uuid),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['recon-cases'] }); toast.success('Case escalated') },
    onError: () => toast.error('Failed to escalate'),
  })
}

export function useInvestigateCase() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (uuid: string) => AdminReconciliationCasesApi.investigate(uuid),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['recon-cases'] }); toast.success('Marked as investigating') },
    onError: () => toast.error('Failed'),
  })
}

// ── Admin: Recovery Actions (M13) ─────────────────────────────────────────────
export function useRecoveryActions(params?: Record<string, unknown>) {
  return useQuery({
    queryKey: ['recovery-actions', params],
    queryFn: () => AdminRecoveryActionsApi.list(params).then((r) => r.data),
  })
}

export function useCreateRecoveryAction() {
  const qc = useQueryClient()
  return useMutation({
    mutationFn: (p: Parameters<typeof AdminRecoveryActionsApi.create>[0]) =>
      AdminRecoveryActionsApi.create(p),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['recovery-actions'] })
      qc.invalidateQueries({ queryKey: ['admin-orders'] })
      toast.success('Recovery action dispatched')
    },
    onError: (e: unknown) =>
      toast.error((e as { response?: { data?: { message?: string } } })?.response?.data?.message ?? 'Action failed'),
  })
}

// ── Admin: Swap Timeline (M17) ────────────────────────────────────────────────
import { AdminOrderApi } from '../api/admin'

export function useSwapTimeline(orderUuid: string | null) {
  return useQuery({
    queryKey: ['swap-timeline', orderUuid],
    queryFn: () => AdminOrderApi.swapTimeline(orderUuid!).then((r) => r.data),
    enabled: !!orderUuid,
  })
}
