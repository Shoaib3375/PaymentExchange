'use client'
/**
 * useOrderSSE
 *
 * Connects to GET /v1/orders/{orderId}/stream (Server-Sent Events).
 * Calls onUpdate whenever the server pushes a status or confirmations event.
 * Calls onTerminal when the order reaches a terminal status (done event).
 *
 * Reconnect strategy:
 *   - EventSource reconnects automatically on network drop (browser-native).
 *   - On 'timeout' event (10-min server cap) or 'error', we do an explicit
 *     manual reconnect with 3s backoff, up to MAX_RECONNECTS.
 *   - After MAX_RECONNECTS the caller falls back to polling via useOrder.
 *
 * Token:
 *   EventSource does not support Authorization headers, so we pass the
 *   Bearer token as a query param (?token=...). The backend reads it via
 *   Sanctum's `acceptsTokenFromQueryParam` (configured in sanctum.php).
 */

import { useEffect, useRef, useCallback } from 'react'
import { OrderApi } from '../api'
import type { Order } from '../types'

const MAX_RECONNECTS = 5
const RECONNECT_DELAY_MS = 3_000

type SSEStatus =
  | 'connecting'
  | 'connected'
  | 'reconnecting'
  | 'exhausted'   // fell back to polling
  | 'closed'

interface UseOrderSSEOptions {
  orderId: string | null
  /** Called with the full Order object on snapshot / status change */
  onUpdate: (order: Order) => void
  /** Called with the final status string when terminal event arrives */
  onTerminal: (status: string) => void
  /** Called when confirmation count changes (lightweight update) */
  onConfirmations?: (count: number, txid: string | null) => void
  /** Called when SSE exhausts reconnects — consumer should fall back to polling */
  onExhausted?: () => void
  enabled?: boolean
}

export function useOrderSSE({
  orderId,
  onUpdate,
  onTerminal,
  onConfirmations,
  onExhausted,
  enabled = true,
}: UseOrderSSEOptions): { status: SSEStatus } {
  const esRef           = useRef<EventSource | null>(null)
  const reconnectCount  = useRef(0)
  const reconnectTimer  = useRef<ReturnType<typeof setTimeout> | null>(null)
  const statusRef       = useRef<SSEStatus>('closed')
  const mountedRef      = useRef(true)

  const baseUrl = process.env.NEXT_PUBLIC_API_BASE_URL ?? ''

  const cleanup = useCallback(() => {
    if (reconnectTimer.current) {
      clearTimeout(reconnectTimer.current)
      reconnectTimer.current = null
    }
    if (esRef.current) {
      esRef.current.close()
      esRef.current = null
    }
  }, [])

  const connect = useCallback(async () => {
    if (!mountedRef.current || !orderId) return

    cleanup()

    // Fetch a short-lived stream token (90s, single-use) via authenticated POST.
    // This keeps the Sanctum PAT out of the URL / server logs.
    let streamToken: string
    try {
      const res = await OrderApi.streamToken(orderId)
      streamToken = res.data.stream_token
    } catch {
      // Auth failed or network error — fall back to polling
      scheduleReconnect()
      return
    }

    if (!mountedRef.current) return

    statusRef.current = reconnectCount.current === 0 ? 'connecting' : 'reconnecting'

    const url = `${baseUrl}/v1/orders/${orderId}/stream?stream_token=${encodeURIComponent(streamToken)}`
    const es = new EventSource(url, { withCredentials: false })
    esRef.current = es

    // ── snapshot — initial full order state ──────────────────────────────────
    es.addEventListener('snapshot', (e: MessageEvent) => {
      try {
        const data = JSON.parse(e.data)
        reconnectCount.current = 0
        statusRef.current = 'connected'
        if (data.order) onUpdate(data.order as Order)
        else onUpdate(data as Order)
      } catch { /* ignore parse errors */ }
    })

    // ── status — full order on status change ─────────────────────────────────
    es.addEventListener('status', (e: MessageEvent) => {
      try {
        const data = JSON.parse(e.data)
        if (data.order) onUpdate(data.order as Order)
      } catch { /* ignore */ }
    })

    // ── confirmations — lightweight confirmation count update ─────────────────
    es.addEventListener('confirmations', (e: MessageEvent) => {
      try {
        const data = JSON.parse(e.data)
        onConfirmations?.(data.deposit_confirmations as number, data.deposit_txid as string | null)
      } catch { /* ignore */ }
    })

    // ── done — terminal status reached, close cleanly ─────────────────────────
    es.addEventListener('done', (e: MessageEvent) => {
      try {
        const data = JSON.parse(e.data)
        onTerminal(data.status as string)
      } catch { /* ignore */ }
      statusRef.current = 'closed'
      cleanup()
    })

    // ── timeout — server closed after 10-min cap, reconnect ──────────────────
    es.addEventListener('timeout', () => {
      cleanup()
      scheduleReconnect()
    })

    // ── ping — no-op, keeps connection alive ──────────────────────────────────
    es.addEventListener('ping', () => { /* noop */ })

    // ── onerror — browser-native reconnect handles transient drops.
    // We intervene only when readyState becomes CLOSED (permanent failure).
    es.onerror = () => {
      if (!mountedRef.current) return
      if (es.readyState === EventSource.CLOSED) {
        cleanup()
        scheduleReconnect()
      }
      // readyState === CONNECTING means browser is already retrying — let it.
    }
  }, [orderId, baseUrl, onUpdate, onTerminal, onConfirmations, cleanup]) // eslint-disable-line react-hooks/exhaustive-deps

  const scheduleReconnect = useCallback(() => {
    if (!mountedRef.current) return

    reconnectCount.current += 1

    if (reconnectCount.current > MAX_RECONNECTS) {
      statusRef.current = 'exhausted'
      onExhausted?.()
      return
    }

    statusRef.current = 'reconnecting'
    reconnectTimer.current = setTimeout(() => {
      if (mountedRef.current) connect()
    }, RECONNECT_DELAY_MS)
  }, [connect, onExhausted])

  useEffect(() => {
    mountedRef.current = true

    if (!enabled || !orderId) return

    // Only open SSE for non-terminal orders — polling handles the rest
    connect()

    return () => {
      mountedRef.current = false
      cleanup()
    }
  }, [orderId, enabled]) // eslint-disable-line react-hooks/exhaustive-deps

  return { status: statusRef.current }
}
