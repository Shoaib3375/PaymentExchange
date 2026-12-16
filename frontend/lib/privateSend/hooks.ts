'use client'

import { useEffect, useState } from 'react'
import { useInfiniteQuery, useMutation, useQuery } from '@tanstack/react-query'
import { PrivateSendApi } from './api'
import { refetchIntervalFor, secondsUntil } from './format'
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

/** Coin image for an asset and network, read from the shared assets query (same key, no extra request once loaded). */
export function usePsAssetImage(asset: string | undefined, network: string | undefined): string | null {
  return usePsAssetImages()(asset, network)
}

/** Lookup for many rows (lists): (asset, network) => image URL or null. */
export function usePsAssetImages(): (asset: string | undefined, network: string | undefined) => string | null {
  const { data } = usePsAssets()
  return (asset, network) => data?.data.find((a) => a.asset === asset && a.network === network)?.image_url ?? null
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

/** Pages of the signed-in user's transfers, newest first. The cursor comes from the previous page. */
export function usePsTransfers() {
  return useInfiniteQuery({
    queryKey: psKeys.list,
    queryFn: ({ pageParam }) => PrivateSendApi.listTransfers(pageParam),
    initialPageParam: null as string | null,
    getNextPageParam: (last) => last.next_cursor ?? undefined,
    retry: false,
  })
}

/** Whole seconds left until an ISO time, ticking once a second. Stops ticking at zero. */
export function useCountdown(expiresAt: string | null | undefined): number {
  const [left, setLeft] = useState(() => secondsUntil(expiresAt))
  useEffect(() => {
    setLeft(secondsUntil(expiresAt))
    if (!expiresAt) return
    const t = setInterval(() => {
      const next = secondsUntil(expiresAt)
      setLeft(next)
      if (next <= 0) clearInterval(t)
    }, 1000)
    return () => clearInterval(t)
  }, [expiresAt])
  return left
}