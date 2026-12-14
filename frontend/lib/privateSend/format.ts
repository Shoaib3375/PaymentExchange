import { STATE_LABELS } from './copy'
import type { TransferState } from './types'

/** Terminal states: nothing changes any more, so the client stops polling. */
const TERMINAL: ReadonlySet<string> = new Set(['completed', 'refunded', 'create_failed', 'abandoned'])

export function isTerminal(state: string): boolean {
  return TERMINAL.has(state)
}

/** Polling interval in ms, or false to stop. 5 s while awaiting, 10 s while active, slow for states an operator moves. */
export function refetchIntervalFor(state: TransferState | string | undefined): number | false {
  if (!state) return 5000
  if (isTerminal(state)) return false
  switch (state) {
    case 'create_requested':
    case 'awaiting_deposit':
      return 5000
    case 'deposit_detected':
    case 'processing':
    case 'provider_review':
    case 'payout_pending':
    case 'refund_pending':
      return 10000
    default:
      // create_unknown, expired, failed: only an operator or a late deposit changes these.
      return 30000
  }
}

/** Whether the pay-in address may be shown. The server decides; this only mirrors it for copy. */
export function mayShowPayIn(state: string): boolean {
  return ['awaiting_deposit', 'deposit_detected', 'processing', 'provider_review', 'payout_pending'].includes(state)
}

export function stateLabel(state: string): string {
  return STATE_LABELS[state] ?? state
}

/**
 * Display of a decimal string without turning it into a number: trims trailing zeros after the point and a
 * trailing point. "100.00000000" becomes "100". Anything that is not a plain decimal string is returned as is.
 */
export function trimDecimal(value: string): string {
  if (!/^-?\d+(\.\d+)?$/.test(value)) return value
  return value.includes('.') ? value.replace(/0+$/, '').replace(/\.$/, '') : value
}

/** Seconds from now to an ISO timestamp, never below zero. */
export function secondsUntil(iso: string | null | undefined, now: number = Date.now()): number {
  if (!iso) return 0
  const t = Date.parse(iso)
  if (Number.isNaN(t)) return 0
  return Math.max(0, Math.floor((t - now) / 1000))
}

export function formatCountdown(totalSeconds: number): string {
  const s = Math.max(0, Math.floor(totalSeconds))
  const m = Math.floor(s / 60)
  const r = s % 60
  return `${m}:${String(r).padStart(2, '0')}`
}

/**
 * Compare two non-negative decimal strings without floats. Returns -1, 0 or 1.
 */
export function compareDecimal(a: string, b: string): -1 | 0 | 1 {
  const [ai, af = ''] = a.split('.')
  const [bi, bf = ''] = b.split('.')
  const ni = ai.replace(/^0+(?=\d)/, '')
  const mi = bi.replace(/^0+(?=\d)/, '')
  if (ni.length !== mi.length) return ni.length > mi.length ? 1 : -1
  if (ni !== mi) return ni > mi ? 1 : -1
  const len = Math.max(af.length, bf.length)
  const x = af.padEnd(len, '0')
  const y = bf.padEnd(len, '0')
  if (x === y) return 0
  return x > y ? 1 : -1
}

const AMOUNT_RE = /^(0|[1-9]\d{0,17})(\.\d{1,8})?$/

/** Local amount check before a quote is requested. Returns a customer-safe message or null. */
export function validateReceiveAmount(amount: string, asset: { asset: string; min_receive: string; max_receive: string } | undefined): string | null {
  if (!asset) return 'Choose an asset.'
  if (!AMOUNT_RE.test(amount)) return 'Enter a positive amount with at most 8 decimal places.'
  if (compareDecimal(amount, asset.min_receive) < 0) return `The minimum is ${trimDecimal(asset.min_receive)} ${asset.asset}.`
  if (compareDecimal(amount, asset.max_receive) > 0) return `The maximum is ${trimDecimal(asset.max_receive)} ${asset.asset}.`
  return null
}

const NETWORK_NAMES: Record<string, string> = {
  TRX: 'Tron',
  ETH: 'Ethereum',
  SOL: 'Solana',
  BTC: 'Bitcoin',
  TON: 'TON',
  XLM: 'Stellar',
  XRP: 'XRP Ledger',
}

export function networkLabel(network: string): string {
  return NETWORK_NAMES[network] ?? network
}

/** Code for the shared address check: the coin alone when it is native, else COIN-NETWORK. */
export function assetAddressCode(asset: string, network: string): string {
  return asset === network ? asset : `${asset}-${network}`
}

/** Display only: groups an address in blocks of four so it is easier to compare by eye. */
export function groupAddress(address: string): string {
  return address.replace(/(.{4})/g, '$1 ').trim()
}

/** The countdown is announced to screen readers only at these moments. */
export function announceAt(secondsLeft: number): boolean {
  return secondsLeft === 60 || secondsLeft === 30 || secondsLeft === 10 || secondsLeft === 0
}
