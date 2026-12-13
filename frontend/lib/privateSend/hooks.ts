'use client'

import { useMutation, useQuery } from '@tanstack/react-query'
import { PrivateSendApi } from './api'
import { refetchIntervalFor } from './format'
import type { PsQuoteRequest, PsTransfer, PsTransferRequest } from './types'

export const psKeys = {
  assets: ['private-send', 'assets'] as const,
  transfer: (id: string) => ['private-send', 'transfer', id] as const,
  list: ['private-send', 'transfers'] as const,
}

/** Enabled assets. A 404 means the feature is off: do not retry, the page shows "not available". */
export function usePsAssets() {
  return useQuery({
    queryKey: psKeys.assets,
    queryFn: PrivateSendApi.assets,
    staleTime: 60_000,
    retry: false,
  })
}

export function usePsQuote() {
  return useMutation({ mutationFn: (body: PsQuoteRequest) => PrivateSendApi.quote(body) })
}

export function usePsCreateTransfer() {
  return useMutation({
    mutationFn: (p: { body: PsTransferRequest; guestToken?: string | null }) => PrivateSendApi.createTransfer(p.body, p.guestToken),
  })
}

/** Polls 5 s while awaiting a deposit, 10 s while active, slowly for operator states, never when terminal. */
export function usePsTransfer(id: string | undefined, guestToken?: string | null) {
  return useQuery<PsTransfer>({
    queryKey: psKeys.transfer(id ?? ''),
    queryFn: () => PrivateSendApi.getTransfer(id as string, guestToken),
    enabled: Boolean(id),
    retry: false,
    refetchInterval: (query) => refetchIntervalFor(query.state.data?.state),
  })
}

export function usePsTransfers() {
  return useQuery({ queryKey: psKeys.list, queryFn: PrivateSendApi.listTransfers, retry: false })
}
