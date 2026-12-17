import { createElement, type ReactNode } from 'react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { PRIVACY_NOTICE } from '@/lib/privateSend/copy'
import type { PsAsset, PsAssetsResponse, PsQuote, PsTransfer, TransferState } from '@/lib/privateSend/types'

export const USDT_TRX: PsAsset = { asset: 'USDT', network: 'TRX', display_name: 'Tether (Tron)', min_receive: '5', max_receive: '100000', memo: 'none', image_url: '/storage/currencies/cn_usdt_trc20.svg' }
export const XRP: PsAsset = { asset: 'XRP', network: 'XRP', display_name: 'XRP', min_receive: '10', max_receive: '100000', memo: 'required', image_url: null }

export const ASSETS: PsAssetsResponse = {
  data: [USDT_TRX, XRP],
  meta: { mode: 'mock', create_enabled: true, guests_enabled: true, fee_warn_percent: '5', fee_block_percent: '15', quote_ttl_seconds: 120, notice: '' },
}

/** Wrapper for components that read coin images from the assets query: a client already holding ASSETS. */
export function assetsWrapper(data: PsAssetsResponse = ASSETS) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: Infinity } } })
  qc.setQueryData(['private-send', 'assets'], data)
  return function Wrapper({ children }: { children: ReactNode }) {
    return createElement(QueryClientProvider, { client: qc }, children)
  }
}
export const FEE_OK = { amount: '1.01000000', percent: '1.010000', level: 'ok' as const, warn_threshold_percent: '5', block_threshold_percent: '15' }

export function quote(extra: Partial<PsQuote> = {}): PsQuote {
  return {
    id: 'quote-1',
    asset: 'USDT',
    network: 'TRX',
    receive_amount: '100.00000000',
    deposit_amount: '101.01000000',
    fee: FEE_OK,
    expires_at: new Date(Date.now() + 120_000).toISOString(),
    expires_in_seconds: 120,
    provider_warning: null,
    notice: '',
    access_token: 'guest-token-1',
    ...extra,
  }
}

export const RECIPIENT = 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSa'
export const PAYIN_ADDRESS = 'TPayinAddressForTestsOnly123456789ab'
export const PAYIN = { address: PAYIN_ADDRESS, extra_id: null, amount: '101.01000000', asset: 'USDT', network: 'TRX' }

export function transfer(state: TransferState, extra: Partial<PsTransfer> = {}): PsTransfer {
  return {
    id: '7d6a2f0e-1b0c-4d57-9a43-5f4a1c2b3e10',
    state,
    asset: 'USDT',
    network: 'TRX',
    receive_amount: '100.00000000',
    deposit_amount: '101.01000000',
    recipient: { last4: 'LSaa' },
    deposit_deadline_at: '2030-01-02T00:00:00Z',
    state_changed_at: '2030-01-01T00:00:00Z',
    created_at: '2030-01-01T00:00:00Z',
    message: null,
    events: [],
    notice: PRIVACY_NOTICE,
    ...extra,
  }
}
