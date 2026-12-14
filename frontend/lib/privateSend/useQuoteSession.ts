'use client'
import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { useDebouncedValue } from '@/lib/hooks/useDebouncedValue'
import { apiError, PrivateSendApi } from './api'
import { errorKind, messageFor, type ErrorKind } from './errors'
import { validateReceiveAmount } from './format'
import { useCountdown } from './hooks'
import { saveToken } from './tokenStore'
import type { PsAsset, PsFee, PsQuote } from './types'

export type QuoteStatus = 'idle' | 'invalid' | 'loading' | 'ready' | 'expired' | 'blocked' | 'error'

export const QUOTE_DEBOUNCE_MS = 700

interface Result {
  key: string
  quote?: PsQuote
  /** Local expiry, taken from the time the quote arrived so a wrong device clock cannot expire it early. */
  expiresAt?: string
  error?: unknown
}

/**
 * Owns the amount the recipient should get, the chosen asset and the quote for them. The quote is requested
 * automatically after the amount has been stable for a moment and passes the local min/max check. Answers for
 * an older amount are dropped. When the quote runs out it is not renewed on its own: the customer refreshes it.
 */
export function useQuoteSession(assets: PsAsset[]) {
  const [pick, setPick] = useState(0)
  const [amount, setAmountState] = useState('')
  const [result, setResult] = useState<Result | null>(null)
  const [loading, setLoading] = useState(false)
  const seq = useRef(0)

  const selected: PsAsset | undefined = assets[pick]
  const debounced = useDebouncedValue(amount, QUOTE_DEBOUNCE_MS)
  const keyOf = useCallback((amt: string) => `${selected?.asset}|${selected?.network}|${amt}`, [selected?.asset, selected?.network])

  const fetchQuote = useCallback(
    async (amt: string) => {
      if (!selected) return
      const id = ++seq.current
      const key = keyOf(amt)
      setLoading(true)
      try {
        const q = await PrivateSendApi.quote({ asset: selected.asset, network: selected.network, receive_amount: amt })
        if (id !== seq.current) return
        if (q.access_token) saveToken(q.id, q.access_token)
        const seconds = Number.isFinite(q.expires_in_seconds) && q.expires_in_seconds > 0 ? q.expires_in_seconds : null
        const expiresAt = seconds ? new Date(Date.now() + seconds * 1000).toISOString() : q.expires_at
        setResult({ key, quote: q, expiresAt })
      } catch (e) {
        if (id !== seq.current) return
        setResult({ key, error: e })
      } finally {
        if (id === seq.current) setLoading(false)
      }
    },
    [selected, keyOf],
  )

  useEffect(() => {
    if (!selected || debounced === '' || validateReceiveAmount(debounced, selected)) {
      seq.current++
      setLoading(false)
      return
    }
    void fetchQuote(debounced)
    // fetchQuote changes with the asset only; the amount is the debounced value.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [debounced, selected?.asset, selected?.network])

  const problem = amount === '' ? null : validateReceiveAmount(amount, selected)
  const matches = result?.key === keyOf(amount)
  const left = useCountdown(matches ? result?.expiresAt : null)

  const status: QuoteStatus = useMemo(() => {
    if (amount === '') return 'idle'
    if (problem) return 'invalid'
    if (!matches || loading || !result) return 'loading'
    if (result.error) return apiError(result.error)?.code === 'PRIVATE_SEND_FEE_TOO_HIGH' && apiError(result.error)?.fee ? 'blocked' : 'error'
    return left <= 0 ? 'expired' : 'ready'
  }, [amount, problem, matches, loading, result, left])

  const error: string | null =
    status === 'invalid' ? problem : status === 'blocked' || status === 'error' ? messageFor(result?.error) : null
  const kind: ErrorKind | null = (status === 'blocked' || status === 'error') && result?.error ? errorKind(result.error) : null
  const blockedFee: PsFee | null = status === 'blocked' ? apiError(result?.error)?.fee ?? null : null
  const quote = matches ? result?.quote ?? null : null

  const refresh = useCallback(() => {
    if (!selected || amount === '' || validateReceiveAmount(amount, selected)) return
    void fetchQuote(amount)
  }, [selected, amount, fetchQuote])

  const setAmount = useCallback((v: string) => setAmountState(v.trim()), [])
  const choose = useCallback((i: number) => setPick(i), [])

  return { pick, choose, selected, amount, setAmount, quote, status, error, kind, blockedFee, secondsLeft: left, refresh }
}
