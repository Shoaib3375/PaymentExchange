// ── Auth ──────────────────────────────────────────────────────────────────────
export interface RegisterPayload {
  name: string; username: string; email: string; phone: string
  password: string; password_confirmation: string; country: string; referral_code?: string
}
export interface LoginPayload { login: string; password: string; remember?: boolean }
export interface ResetPayload { token: string; email: string; password: string; password_confirmation: string }

// ── User / Profile ────────────────────────────────────────────────────────────
export interface User {
  id: number; name: string; username: string; email: string; phone: string
  avatar?: string; kyc_status: 'Pending' | 'Approved' | 'Rejected' | 'None'
  tier: number; two_factor_enabled: boolean; created_at: string
  is_admin?: boolean; roles?: { name: string }[]; email_verified_at: string | null
}
export interface ProfilePayload { name?: string; username?: string; phone?: string }
export interface PasswordPayload { current_password: string; password: string; password_confirmation: string }
export interface Session { id: string; ip: string; user_agent: string; last_active: string; is_current: boolean }

// ── Currency ──────────────────────────────────────────────────────────────────
export interface WalletField {
  name: string;
  label: string;
  type: 'text' | 'email' | 'tel' | 'number';
  required: boolean;
  placeholder?: string;
}
export interface TickerItem {
  pair: string
  base: string
  quote: string
  rate: string
  change_24h: number | null
  updated_at: string | null
}

export interface Currency {
  id: number;
  code: string; name: string; symbol: string; type: 'fiat' | 'crypto' | 'stablecoin';
  source?: 'classic' | 'live';
  rate_to_base: number; reserve: number; wallet_id: string;
  available_for_sell: boolean; available_for_buy: boolean;
  show_rate: boolean; auto_rate_update: boolean;
  percent_decrease_for_buy: number; percent_increase_for_sell: number;
  add_automatic_rate: number; decimal_places: number;
  min_buy: number; max_buy: number; buy_fixed_charge: number; buy_percent_charge: number;
  min_sell: number; max_sell: number; sell_fixed_charge: number; sell_percent_charge: number;
  instruction?: string; image_path?: string; status: 'active' | 'disabled';
  display_code?: string; network_label?: string | null;
  wallet_fields?: WalletField[];
}
export interface FeeTier { min_volume: number; max_volume: number | null; buy_fee: number; sell_fee: number }

/** Safely extract a currency code from either a plain string or a Currency object */
export function currencyCode(c: string | Currency | undefined | null): string {
  if (!c) return '—'
  return typeof c === 'string' ? c : c.code
}

// ── Wallet ────────────────────────────────────────────────────────────────────
export interface Wallet {
  id: number; currency: string; balance: string; frozen: boolean
  transactions?: WalletTransaction[]
}
export interface WalletTransaction {
  id: number; type: 'credit' | 'debit'; amount: string; description: string; created_at: string
}

// ── Exchange ──────────────────────────────────────────────────────────────────
export interface CalcPayload { type: 'buy' | 'sell'; from_currency_id: number; to_currency_id: number; amount: string | number; provider_code?: string; volume_usd?: number }
export interface CalcResult { rate: number; fee: string; fee_pct: number; you_receive: string }
export interface ExchangeFilters { status?: string; from?: string; to?: string; page?: number }
export interface ExchangeCreatePayload {
  from_currency: string; to_currency: string; amount: string
  provider_code: string; proof?: File
}
export interface ExchangeRequest {
    id: number; reference: string; from_currency: string | Currency; to_currency: string | Currency
    amount: string; fee: string; rate: number; you_receive: string
    status: 'pending' | 'approved' | 'completed' | 'rejected'
    provider?: { name: string; code: string; wallet_id: string; rate_to_bdt: number }; created_at: string
    user?: Pick<User, 'id' | 'name' | 'email'>
}

// ── Quote / Order (new provider-backed flow) ──────────────────────────────────
export interface Network {
  id: number
  name: string
  identifier: string
  chain_id: string | null
  required_confirmations: number
  deposit_enabled: boolean
  withdrawal_enabled: boolean
  active: boolean
}

export interface QuoteRequest {
  sell_asset: string
  buy_asset: string
  sell_amount: string
  sell_network?: string
  buy_network?: string
  provider?: string
}

export interface ProviderQuoteView {
  provider: string
  name: string
  logo_url: string | null
  status: string
  reason: string | null
  receive_amount: string
  rate: string
  provider_fee: string
  network_fee: string
  rate_type: 'floating' | 'fixed' | string
  eta_minutes: number | null
  min_amount: string | null
  max_amount: string | null
  is_selected: boolean
  is_best: boolean
  /** Guest quotes only: USD cap for this provider and the USD value of the sell amount */
  guest_limit_usd?: number | string | null
  amount_usd?: number | string | null
}

export interface Quote {
  quote_id: string
  sell_asset: string
  buy_asset: string
  sell_network: string | null
  buy_network: string | null
  sell_amount: string
  receive_amount: string
  fee: string
  fee_percent: string
  /** Platform fee deducted from the buy asset output (e.g. "0.15659335" ETH). Denominated in buy_asset. */
  platform_fee: string | null
  rate: string
  network_cost: string
  /** Which liquidity provider was selected (e.g. 'changenow', 'changelly', 'simpleswap'). Null for classic/platform-priced quotes. */
  selected_provider_identifier: string | null
  /** All providers that were queried for this quote */
  providers_tried: string[] | null
  /** Per-provider breakdown: keyed by identifier */
  provider_quotes_snapshot: Record<string, {
    buy_amount: string
    provider_fee: string
    network_cost: string
    rate: string
  }> | null
  /** Public, sanitized list of every provider quote (present for guests too) */
  provider_quotes?: ProviderQuoteView[]
  /** Guest quotes only (null otherwise) */
  guest_limit_usd?: number | string | null
  amount_usd?: number | string | null
  status: 'pending' | 'accepted' | 'expired' | 'cancelled'
  expires_at: string
  seconds_until_expiry: number
  accepted_at: string | null
}

export interface OrderCreatePayload {
  quote_id: string
  destination_address: string
  destination_memo?: string
  idempotency_key?: string
}

export interface GuestOrderPayload {
  quote_id: string
  destination_address: string
  destination_memo?: string | null
  refund_address?: string | null
  email?: string | null
}

export interface DepositInstructions {
  address: string
  asset: string
  network: string | null
  amount: string
  memo?: string | null
}

export interface OrderEvent {
  from_status: string | null
  to_status: string
  actor_type: string
  reason: string | null
  occurred_at: string
}

export interface Order {
  order_id: string
  sell_asset: string
  buy_asset: string
  sell_network: string | null
  buy_network: string | null
  sell_amount: string
  buy_amount: string
  fee_amount: string
  rate: string
  deposit_instructions: DepositInstructions | null
  deposit_txid: string | null
  deposit_confirmations: number
  deposit_detected_at: string | null
  deposit_confirmed_at: string | null
  settlement_txid: string | null
  provider_executed_at: string | null
  completed_at: string | null
  status: 'awaiting_deposit' | 'deposit_detected' | 'deposit_confirmed' | 'risk_review' |
          'provider_execution_pending' | 'provider_executed' | 'settlement_pending' |
          'payout_pending' | 'payout_verified' |
          'completed' | 'failed' | 'cancelled' | 'refund_pending' | 'refunded' |
          'provider_hold' | 'amount_mismatch' | 'reconciliation_required'
  quote_id: string | null
  provider?: string | null
  is_guest?: boolean
  /** Guest manual review: only present when backend flag fintech.guest.manual_review.enabled is on. */
  manual_review?: boolean
  manual_review_reason?: string | null
  manual_review_message_key?: string | null
  /** Returned once by POST /guest/orders */
  guest_token?: string
  idempotency_key?: string | null
  events?: OrderEvent[]
  created_at: string
}

// ── Swap Quote (M5 — normalized backend quote) ────────────────────────────────
export interface SwapQuote {
  quote_id: string | null
  provider: string | null
  from_currency: string
  to_currency: string
  from_network: string | null
  to_network: string | null
  from_amount: string
  to_amount: string
  customer_output: string
  provider_fee: string | null
  network_fee: string | null
  platform_fee: string | null
  rate: string
  rate_type: 'floating' | 'fixed'
  expires_at: string | null
  expires_in: number | null
  executable: boolean
  status: string | null
  providers_tried: string[] | null
  authenticated: boolean
}

// ── Reconciliation Case (M12) ─────────────────────────────────────────────────
export type ReconciliationCaseType =
  | 'payout_missing' | 'payout_amount_mismatch' | 'payout_address_mismatch'
  | 'payout_network_mismatch' | 'provider_status_mismatch' | 'deposit_mismatch'
  | 'duplicate_deposit' | 'settlement_pending_too_long' | 'provider_api_error'
  | 'provider_hold' | 'unknown_provider_state' | 'refund_required'

export type ReconciliationCaseSeverity = 'low' | 'medium' | 'high' | 'critical'

export type ReconciliationCaseStatus =
  | 'open' | 'investigating' | 'action_required' | 'resolved' | 'auto_resolved'

export interface ReconciliationCase {
  id: number
  uuid: string
  order_uuid: string | null
  provider: string | null
  provider_transaction_id: string | null
  case_type: ReconciliationCaseType
  severity: ReconciliationCaseSeverity
  expected_state: string | null
  actual_state: string | null
  description: string
  status: ReconciliationCaseStatus
  assigned_to: string | null
  resolution: string | null
  resolved_by: string | null
  resolved_at: string | null
  created_at: string
  updated_at: string
  metadata?: Record<string, unknown>
  order?: {
    uuid: string
    status: string
    sell_currency: string
    buy_currency: string
    sell_amount: string
    buy_amount: string
    settlement_txid: string | null
    events?: OrderEvent[]
  }
}

export interface ReconciliationCasesSummary {
  open_total: number
  by_severity: Record<string, number>
  by_type: Record<string, number>
}

// ── Recovery Action (M13) ────────────────────────────────────────────────────
export type RecoveryActionType =
  | 'retry_provider_status' | 'retry_payout_verification' | 'retry_provider_request'
  | 'request_provider_refund' | 'verify_refund' | 'verify_payout'
  | 'resume_from_hold' | 'resume_from_reconciliation'
  | 'mark_manual_review' | 'contact_provider' | 'mark_refunded' | 'force_complete'

export type RecoveryActionStatus = 'pending' | 'in_progress' | 'completed' | 'failed' | 'cancelled'

export interface RecoveryAction {
  id: number
  uuid: string
  order_uuid: string | null
  reconciliation_case_uuid: string | null
  action_type: RecoveryActionType
  status: RecoveryActionStatus
  requested_by: string | null
  reason: string
  provider_identifier: string | null
  result: string | null
  metadata?: Record<string, unknown>
  completed_at: string | null
  created_at: string
}

// ── Blockchain Deposit / Payout (M9/M11) ────────────────────────────────────
export interface BlockchainDeposit {
  tx_hash: string
  network: string
  currency: string
  received_amount: string
  expected_amount: string
  confirmations: number
  required: number
  status: 'detected' | 'confirming' | 'confirmed' | 'mismatch' | 'overpaid' | 'underpaid'
  detected_at: string | null
}

export interface BlockchainPayout {
  tx_hash: string | null
  network: string
  currency: string
  payout_address: string
  received_amount: string | null
  expected_amount: string
  confirmations: number
  required: number
  status: 'pending' | 'detected' | 'confirming' | 'verified' | 'mismatch' | 'amount_low' | 'failed'
  address_verified: boolean
  amount_verified: boolean
  verified_at: string | null
}

export interface ProviderExecutionDetail {
  id: number
  order_uuid: string
  provider: string | null
  provider_execution_id: string
  status: string
  executed_sell_amount: string | null
  executed_buy_amount: string | null
  settlement_txid: string | null
  executed_at: string | null
  created_at: string
  updated_at: string
  raw_response?: Record<string, unknown>
}

export interface SwapTimeline {
  order: {
    uuid: string
    status: string
    sell_currency: string | null
    buy_currency: string | null
    sell_network: string | null
    buy_network: string | null
    sell_amount: string
    buy_amount: string
    destination_address: string | null
    deposit_address: string | null
    deposit_txid: string | null
    settlement_txid: string | null
    provider: string | null
    provider_execution_id: string | null
    risk_status: string
    reconciliation_status: string
    created_at: string
  }
  events: OrderEvent[]
  provider_execution: ProviderExecutionDetail | null
  blockchain_deposits: BlockchainDeposit[]
  blockchain_payouts: BlockchainPayout[]
  reconciliation_cases: ReconciliationCase[]
  recovery_actions: RecoveryAction[]
}

// ── Exchange Pairs ────────────────────────────────────────────────────────────
export interface ExchangePair {
  id: number
  sell_asset: string
  buy_asset: string
  sell_name: string | null
  buy_name: string | null
  sell_type: string | null
  buy_type: string | null
  sell_image_id: number | null
  buy_image_id: number | null
  sell_image_path: string | null
  buy_image_path: string | null
  estimated_rate: string | null
  providers_supporting: string[]
  is_featured: boolean
  popularity_score: number
}

// ── Payment Provider ─────────────────────────────────────────────────────────
// Deprecated - wallet_id is now on Currency directly
export interface PaymentProvider {
  id: number; name: string; code: string
  wallet_id: string; rate_to_base: number
  instructions: string; status: boolean
}

// ── KYC ───────────────────────────────────────────────────────────────────────
export interface KycDocument {
  id: number; type: string; status: 'Pending' | 'Approved' | 'Rejected'
  rejection_reason?: string; submitted_at: string
}

// ── Support ───────────────────────────────────────────────────────────────────
export interface TicketPayload { subject: string; body: string }
export interface SupportTicket {
  id: number; reference: string; subject: string
  status: 'Open' | 'Closed'; created_at: string
  messages?: TicketMessage[]
}
export interface TicketMessage { id: number; from: 'user' | 'admin'; body: string; created_at: string }

// ── Notification ──────────────────────────────────────────────────────────────
export interface UserNotification {
  id: string; type: string; data: { message: string; link?: string }
  read_at: string | null; created_at: string
}

// ── Subscription Catalog ─────────────────────────────────────────────────────
export interface SubscriptionPlan {
  id: number; subscription_service_id: number; label: string; tier: string | null
  duration_months: number; price_usd: string; is_popular: boolean
  status: 'active' | 'disabled'; sort_order: number
}
export interface SubscriptionService {
  id: number; name: string; provider: string; category: string
  badge: string; color: string; image_path: string | null; description: string | null
  status: 'active' | 'disabled'; sort_order: number; plans_count?: number
  plans?: SubscriptionPlan[]; active_plans?: SubscriptionPlan[]
}
export interface SubscriptionPaymentMethodData {
  type: 'bkash' | 'nagad' | 'bank'
  name: string
  account: string
}

// ── Subscription Orders ──────────────────────────────────────────────────────
export type SubscriptionPaymentMethod = 'bkash' | 'nagad' | 'bank'
export interface SubscriptionOrderPayload {
  service_name: string; service_provider: string; service_category: string
  plan_label: string; amount_usd: number; amount_bdt: number
  account_email: string; payment_method: SubscriptionPaymentMethod
  proof?: File
}
export interface SubscriptionOrder {
  id: number; reference: string; service_name: string; service_provider: string
  service_category: string; plan_label: string; amount_usd: string; amount_bdt: string
  account_email: string; payment_method: SubscriptionPaymentMethod
  status: 'pending' | 'processing' | 'completed' | 'rejected'
  admin_notes?: string; created_at: string
}

// ── Pagination ────────────────────────────────────────────────────────────────
export interface Paginated<T> {
  data: T[]; links: { first: string; last: string; prev: string | null; next: string | null }
  meta: { current_page: number; last_page: number; total: number; per_page: number }
}

// ── Admin Exchange Pairs ──────────────────────────────────────────────────────
export interface AdminExchangePairCurrency {
  id: number
  code: string
  name: string
  symbol: string
  type: 'fiat' | 'crypto' | 'stablecoin'
  image_path: string | null
  status: 'active' | 'disabled'
}

export interface AdminExchangePair {
  id: number
  sell_currency_id: number
  buy_currency_id: number
  sell_currency: AdminExchangePairCurrency | null
  buy_currency: AdminExchangePairCurrency | null
  providers_supporting: string[]
  estimated_rate: string | null
  is_available: boolean
  is_featured: boolean
  is_manual: boolean
  admin_override: boolean
  notes: string | null
  popularity_score: number
  last_checked_at: string | null
  last_available_at: string | null
  created_at: string
  updated_at: string
}

export interface SuggestedPair {
  label: string
  sell_code: string
  buy_code: string
  changenow_ticker: string
  sell_currency: Pick<AdminExchangePairCurrency, 'id' | 'code' | 'name'> | null
  buy_currency: Pick<AdminExchangePairCurrency, 'id' | 'code' | 'name'> | null
  pair_exists: boolean
  pair_id: number | null
  pair_available: boolean | null
}

// ── Admin ─────────────────────────────────────────────────────────────────────
export interface AdminUser extends User {
  country: string; exchange_count: number; total_balance_usd: number; status: 'Active' | 'Suspended' | 'Banned'
}
export interface AdminStats {
    total_users: number; active_users: number; pending_exchanges: number
    pending_kyc: number; open_tickets: number; total_volume_usd: number
    total_exchanges?: number; active_currencies?: number
}
export interface AdminWallet extends Wallet { user: Pick<User, 'id' | 'name' | 'email'> }
export interface Broadcast { id: number; title: string; message: string; created_at: string }
export interface Setting { key: string; value: string | boolean | number }
export interface Role { name: string; permissions: string }
export interface AdminMember { name: string; email: string; role: string }
export interface ActivityLog { id: number; description: string; causer?: string; created_at: string }

// ── Wallet Addresses ──────────────────────────────────────────────────────────
export interface WalletAddress {
  id: number
  currency_id: number
  address: string
  label?: string
  extra_fields?: Record<string, string>
  qr_code?: string
  is_active: boolean
  currency?: Pick<Currency, 'id' | 'code' | 'name' | 'symbol' | 'type'>
}

// ── Deposit Requests ──────────────────────────────────────────────────────────
export interface DepositRequest {
  id: number
  reference: string
  amount: string
  status: 'pending' | 'confirmed' | 'rejected'
  transaction_hash?: string
  proof_document?: string
  note?: string
  admin_notes?: string
  confirmed_at?: string
  created_at: string
  currency?: Pick<Currency, 'id' | 'code' | 'name' | 'symbol'>
  wallet_address?: Pick<WalletAddress, 'id' | 'address' | 'label' | 'extra_fields' | 'qr_code'>
  user?: Pick<User, 'id' | 'name' | 'email'>
  confirmed_by?: { id: number; name: string }
}

// ── Withdraw Requests ─────────────────────────────────────────────────────────
export interface WithdrawRequest {
  id: number
  reference: string
  amount: string
  fee_amount: string
  net_amount: string
  withdrawal_address: string
  withdrawal_details?: Record<string, string>
  status: 'pending' | 'approved' | 'rejected' | 'processing' | 'completed'
  transaction_hash?: string
  note?: string
  admin_notes?: string
  approved_at?: string
  processed_at?: string
  created_at: string
  currency?: Pick<Currency, 'id' | 'code' | 'name' | 'symbol'>
  user?: Pick<User, 'id' | 'name' | 'email'>
  approved_by?: { id: number; name: string }
  processed_by?: { id: number; name: string }
}

// ── Deposit/Withdraw payloads ─────────────────────────────────────────────────
export interface DepositPayload {
  currency_id: number
  wallet_address_id: number
  amount: string
  transaction_hash?: string
  note?: string
}

export interface WithdrawPayload {
  currency_id: number
  amount: string
  withdrawal_address: string
  withdrawal_details?: Record<string, string>
  note?: string
}

export interface FeeCalculation {
  amount: string
  fixed_fee: string
  percent_fee: string
  total_fee: string
  net_amount: string
  currency: string
}

// ── Referrals ─────────────────────────────────────────────────────────────────

export interface ReferralEarnings {
  currency_id: number
  currency_code: string
  currency_name: string
  currency_symbol: string
  total_amount: string
  count: number
}

export interface ReferredFriend {
  id: number
  name: string
  username: string
  joined_at: string
  status: string
  completed_exchanges: number
}

export interface ReferralReward {
  id: number
  amount: string
  currency_code: string
  currency_symbol: string
  commission_rate: string | null
  reward_type: string
  calculation_basis: string
  status: string
  notes: string | null
  created_at: string
  referred_username: string
  exchange_reference?: string
}

export interface ReferralStats {
  referral_code: string
  referral_link: string
  referrals_count: number
  active_referrals_count: number
  commission_rate: number
  earnings: ReferralEarnings[]
  friends: ReferredFriend[]
  rewards: ReferralReward[]
}

export interface AdminReferralStats {
  total_referrals: number
  total_active_referrers: number
  total_rewards_count: number
  earnings_by_currency: Array<{
    currency_code: string
    currency_symbol: string
    total_amount: string
    tx_count: number
  }>
  top_referrers: Array<{
    id: number
    name: string
    username: string
    email: string
    referral_code: string
    status: string
    referrals_count: number
    rewards_count: number
    total_earned: string
    created_at: string
  }>
  settings: AdminReferralSettings
}

export interface AdminReferralSettings {
  referral_enabled: boolean
  referral_commission_type: 'percentage' | 'flat'
  referral_calculation_basis: 'amount_percentage' | 'fee_percentage' | 'manual'
  referral_commission_percent: number
  referral_flat_reward_amount: number
  referral_min_trade_amount: number
  referral_reward_event: 'first_exchange' | 'every_exchange'
  referral_auto_credit: boolean
}

// ── Market Module Types ───────────────────────────────────────────────────────

export interface MarketOverview {
  crypto_market_cap_usd: number
  crypto_market_cap_change_24h: number
  btc_dominance: number
  btc_dominance_updated_at: string
  usdt_market_cap_usd: number
  usdt_market_cap_updated_at: string
  fear_and_greed: {
    score: number
    classification: string
    updated_at: string
  }
}

export interface MarketCoin {
  rank: number
  name: string
  symbol: string
  code: string
  image_url: string
  price_usdt: number
  change_24h: number
  change_7d: number
  change_30d: number
  volume_24h_usd: number
  sparkline_30d: number[]
  swap_supported: boolean
}

export interface MarketPair {
  rank: number
  sell_asset: string
  buy_asset: string
  sell_name: string
  buy_name: string
  sell_image_url?: string
  buy_image_url?: string
  rate: number
  quote_unit: string
  change_24h: number
  best_exchanger: {
    identifier: string
    name: string
    logo_url?: string
  }
  active_offers: number
  total_offers: number
  avg_time_minutes: number
}

export interface ExchangerQuote {
  rank: number
  identifier: string
  name: string
  logo_url?: string
  payout_amount: number
  payout_asset: string
  is_best: boolean
  diff_usd: number
  avg_time_minutes: number
  rate_types: string
  trust_score: number
  kyc_policy: string
}

export interface ExchangersComparisonResponse {
  summary: {
    exchangers_compared: number
    active_offers: number
    best_to_worst_gap_usd: number
    fastest_exchanger: {
      name: string
      time_minutes: number
    }
    benchmark: {
      sell_asset: string
      buy_asset: string
      amount: string
      timestamp: string
    }
  }
  exchangers: ExchangerQuote[]
}

export interface ProviderProfile {
  identifier: string
  name: string
  legal_name: string
  logo_url?: string
  website_url?: string
  status: string
  jurisdiction: string
  founded_year: number
  headquarters: string
  speed: {
    avg_time_minutes: number
    deposit_detection_minutes: number
    payout_dispatch_minutes: number
    on_time_success_rate: number
  }
  aml_kyc: {
    policy_type: string
    no_kyc_threshold_usd: number
    summary: string
    triggers: string[]
    required_documents: string[]
    restricted_countries: string[]
  }
  ratings: {
    overall: number
    total_reviews: number
    sub_scores: {
      speed: number
      rate_accuracy: number
      reliability: number
    }
    distribution: Record<string, number>
  }
  rate_types: string[]
  supported_pairs_count: number
}

export interface ProviderReview {
  id: number
  user_name: string
  rating: number
  speed_rating: number
  rate_accuracy_rating: number
  reliability_rating: number
  title: string
  review_text: string
  is_verified_swap: boolean
  swap_pair?: string
  swap_amount_usd?: number
  helpful_votes: number
  created_at: string
}

export interface PartnerProvider {
  id: number
  identifier: string
  legal_name: string
  logo_url: string | null
  logo_svg: string | null
  website_url: string | null
  sort_order: number
  is_partner_featured?: boolean
  active?: boolean
  avg_speed_minutes?: number
  on_time_rate?: number
  notes?: string | null
}

