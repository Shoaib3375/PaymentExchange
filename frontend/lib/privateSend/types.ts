/** Private Send API types. Every amount is a decimal string. Never parse money into a number. */

export const TRANSFER_STATES = [
  'create_requested',
  'create_unknown',
  'create_failed',
  'awaiting_deposit',
  'expired',
  'deposit_detected',
  'processing',
  'provider_review',
  'payout_pending',
  'completed',
  'failed',
  'refund_pending',
  'refunded',
  'abandoned',
] as const

export type TransferState = (typeof TRANSFER_STATES)[number]

export type MemoRule = 'none' | 'optional' | 'required'
export type FeeLevel = 'ok' | 'warning' | 'block'

export interface PsAsset {
  asset: string
  network: string
  display_name: string
  min_receive: string
  max_receive: string
  memo: MemoRule
  /** Display-ready coin image URL (full URL or /storage/currencies/...), null when the exchange has none. */
  image_url: string | null
}

export interface PsAssetsResponse {
  data: PsAsset[]
  meta: {
    mode: 'mock' | 'sandbox' | 'live'
    create_enabled: boolean
    guests_enabled: boolean
    fee_warn_percent: string
    fee_block_percent: string
    quote_ttl_seconds: number
    notice: string
  }
}

export interface PsFee {
  amount: string
  percent: string
  level: FeeLevel
  warn_threshold_percent: string
  block_threshold_percent: string
}

export interface PsQuote {
  id: string
  asset: string
  network: string
  receive_amount: string
  deposit_amount: string
  fee: PsFee
  expires_at: string
  expires_in_seconds: number
  provider_warning: string | null
  notice: string
  /** Guests only, returned once. */
  access_token?: string
}

export interface PsPayIn {
  address: string
  extra_id: string | null
  amount: string
  asset: string
  network: string
}

export interface PsTransferEvent {
  state: TransferState
  at: string
}

export interface PsTransfer {
  id: string
  state: TransferState
  asset: string
  network: string
  receive_amount: string
  deposit_amount: string
  recipient: { last4: string }
  deposit_deadline_at: string | null
  state_changed_at: string | null
  created_at: string | null
  message: string | null
  events: PsTransferEvent[]
  notice: string
  /** Present only while the customer may still send funds. */
  payin?: PsPayIn
}

export interface PsQuoteRequest {
  asset: string
  network: string
  receive_amount: string
}

export interface PsTransferRequest {
  quote_id: string
  recipient_address: string
  recipient_extra_id?: string | null
  refund_address?: string | null
  refund_extra_id?: string | null
  acknowledge_fee?: boolean
  acknowledge_terms: boolean
}

export interface PsApiError {
  code: string
  message: string
  request_id?: string | null
  fee?: PsFee
  errors?: Record<string, string[]>
}
