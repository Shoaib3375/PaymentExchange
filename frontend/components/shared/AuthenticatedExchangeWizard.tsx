'use client'
import { useState, useRef, useEffect, useMemo } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { ExchangeApi, CurrencyApi } from '@/lib/api'
import type { Currency, WalletField } from '@/lib/types'
import { getCurrencyImage } from '@/lib/utils'

type Step = 1 | 2 | 3 | 'done'
type CategoryFilter = 'all' | 'fiat' | 'stable' | 'coin'

interface Props {
    currencies: Currency[]
    /** When true, removes the full-page min-h-screen/bg-paper wrapper so the
     *  component can be embedded inside a dark card (e.g. landing hero). */
    compact?: boolean
}

const CATEGORIES: { value: CategoryFilter; label: string }[] = [
    { value: 'all', label: 'ALL' },
    { value: 'fiat', label: 'FIAT' },
    { value: 'stable', label: 'STABLE' },
    { value: 'coin', label: 'COIN' },
]

const STEPS: { n: 1 | 2 | 3; label: string }[] = [
    { n: 1, label: 'Pair & amount' },
    { n: 2, label: 'Payment details' },
    { n: 3, label: 'Proof & submit' },
]

// ── Known networks ────────────────────────────────────────────────────────────
const KNOWN_NETWORKS = [
  { key: 'all',       label: 'All' },
  { key: 'ETH',       label: 'Ethereum' },
  { key: 'BTC',       label: 'Bitcoin' },
  { key: 'BNB',       label: 'BNB Chain' },
  { key: 'TRC20',     label: 'Tron' },
  { key: 'SOL',       label: 'Solana' },
  { key: 'AVAXC',     label: 'Avalanche' },
  { key: 'MATIC',     label: 'Polygon' },
  { key: 'ARBITRUM',  label: 'Arbitrum' },
  { key: 'BASE',      label: 'Base' },
  { key: 'ADA',       label: 'Cardano' },
  { key: 'ATOM',      label: 'Cosmos' },
  { key: 'DOT',       label: 'Polkadot' },
  { key: 'XRP',       label: 'XRP' },
  { key: 'DOGE',      label: 'Dogecoin' },
  { key: 'LTC',       label: 'Litecoin' },
] as const

function extractNetwork(instruction: string | null | undefined): string | null {
  if (!instruction) return null
  const m = instruction.match(/\(([^)]+)\)$/)
  return m ? m[1].toUpperCase() : null
}

// --- small helpers -----------------------------------------------------

function useDebounced<T>(value: T, delayMs: number): T {
    const [debounced, setDebounced] = useState(value)
    useEffect(() => {
        const t = setTimeout(() => setDebounced(value), delayMs)
        return () => clearTimeout(t)
    }, [value, delayMs])
    return debounced
}

function parseWalletFields(raw: unknown): WalletField[] {
    if (Array.isArray(raw)) {
        return raw.map(field => ({
            ...field,
            type: (field.type && ['text', 'email', 'tel', 'number'].includes(field.type)) ? field.type : 'text'
        })) as WalletField[]
    }
    if (typeof raw === 'string') {
        try {
            const parsed = JSON.parse(raw)
            if (Array.isArray(parsed)) {
                return parsed.map(field => ({
                    ...field,
                    type: (field.type && ['text', 'email', 'tel', 'number'].includes(field.type)) ? field.type : 'text'
                })) as WalletField[]
            }
        } catch {
            return []
        }
    }
    return []
}

function calculateLocalRate(from: Currency, to: Currency): number {
    const fromRate = parseFloat(String(from.rate_to_base))
    const toRate = parseFloat(String(to.rate_to_base))
    if (!fromRate || !toRate) return NaN
    return fromRate / toRate
}

/**
 * Instant client-side preview of FeeCalculator::calculate() for type "buy"
 * (no volume tier): rate = from/to * (1 - from.percent_decrease_for_buy%),
 * fee = amount * from.buy_percent_charge% + from.buy_fixed_charge,
 * receive = (amount - fee) * rate. Shown only until the server answers;
 * the server result is authoritative (it may use conversion_rate, which the
 * currencies API does not expose).
 */
function estimateReceive(from: Currency, to: Currency, amountStr: string): number | null {
    const amount = parseFloat(amountStr)
    const baseRate = calculateLocalRate(from, to)
    if (!(amount > 0) || !Number.isFinite(baseRate) || baseRate <= 0) return null
    const decrease = parseFloat(String(from.percent_decrease_for_buy)) || 0
    const pct = parseFloat(String(from.buy_percent_charge)) || 0
    const fixed = parseFloat(String(from.buy_fixed_charge)) || 0
    const net = amount - (amount * pct / 100 + fixed)
    if (net <= 0) return null
    return net * baseRate * (1 - decrease / 100)
}

function formatRate(n: number): string {
    return n >= 1 ? n.toFixed(4) : Number(n.toPrecision(4)).toString()
}

function formatReserve(reserve: unknown): string | null {
    const n = parseFloat(String(reserve))
    if (!Number.isFinite(n) || n <= 0) return null
    return n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
}

function formatLimit(n: number): string {
    return n.toLocaleString('en-US', { maximumFractionDigits: 8 })
}

// Currency avatar with React-state image fallback (no direct DOM mutation).
// Falls back to an initials badge when there is no image or it fails to load.
function CurrencyAvatar({ currency, size = 32 }: { currency: Currency; size?: number }) {
    const [imgFailed, setImgFailed] = useState(false)
    const showImg = currency.image_path && !imgFailed
    const symbol = (currency.symbol ?? '').trim()
    const initials = symbol.length >= 1 && symbol.length <= 2 ? symbol : currency.code.slice(0, 2)
    return (
        <span
            aria-hidden="true"
            className={`rounded-full flex items-center justify-center font-mono font-semibold shrink-0 overflow-hidden ${
                showImg ? 'bg-paper ring-1 ring-paper/20' : 'bg-ink2 border border-paper/10 text-paper/80'
            } ${size >= 28 ? 'text-[11px]' : 'text-[9px]'}`}
            style={{ width: size, height: size }}
        >
            {showImg ? (
                <img
                    src={getCurrencyImage(currency) ?? ''}
                    alt=""
                    className="w-full h-full object-cover"
                    onError={() => setImgFailed(true)}
                />
            ) : (
                initials
            )}
        </span>
    )
}

function CategoryPills({
                           value,
                           onChange,
                       }: {
    value: CategoryFilter
    onChange: (c: CategoryFilter) => void
}) {
    return (
        <div className="flex gap-1.5 flex-wrap" role="group" aria-label="Filter by currency type">
            {CATEGORIES.map((cat) => (
                <button
                    key={cat.value}
                    type="button"
                    onClick={() => onChange(cat.value)}
                    aria-pressed={value === cat.value}
                    className={`text-[11px] font-mono px-3 min-h-11 lg:min-h-8 rounded border transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold ${
                        value === cat.value
                            ? 'bg-gold text-ink border-gold'
                            : 'bg-ink2 text-paper/60 border-paper/10 hover:border-paper/30'
                    }`}
                >
                    {cat.label}
                </button>
            ))}
        </div>
    )
}

function NetworkPills({
  value,
  onChange,
  networks,
}: {
  value: string
  onChange: (n: string) => void
  networks: typeof KNOWN_NETWORKS[number][]
}) {
  const scrollRef = useRef<HTMLDivElement>(null)
  const scrollNets = (dir: 'l' | 'r') => {
    if (scrollRef.current) scrollRef.current.scrollBy({ left: dir === 'r' ? 120 : -120, behavior: 'smooth' })
  }
  if (networks.length <= 1) return null
  return (
    <div className="relative flex items-center gap-1">
      <button
        type="button"
        onClick={() => scrollNets('l')}
        className="shrink-0 w-11 h-11 lg:w-8 lg:h-8 rounded-full bg-ink2 flex items-center justify-center text-paper/50 hover:text-paper transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold"
        aria-label="Scroll networks left"
      >
        <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5"><path d="M15 18l-6-6 6-6"/></svg>
      </button>
      <div
        ref={scrollRef}
        className="flex gap-1.5 overflow-x-auto flex-1 scrollbar-hide"
        style={{scrollbarWidth: 'none', msOverflowStyle: 'none'}}
      >
        {networks.map((n) => (
          <button
            key={n.key}
            type="button"
            onClick={() => onChange(n.key)}
            aria-pressed={value === n.key}
            className={`shrink-0 px-3 min-h-11 lg:min-h-8 rounded-full text-[11px] font-semibold border transition-colors whitespace-nowrap focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold ${
              value === n.key
                ? 'bg-[#1B323F] text-emerald border-emerald/50'
                : 'bg-transparent text-paper/50 border-paper/10 hover:border-paper/25 hover:text-paper/70'
            }`}
          >
            {n.label}
          </button>
        ))}
      </div>
      <button
        type="button"
        onClick={() => scrollNets('r')}
        className="shrink-0 w-11 h-11 lg:w-8 lg:h-8 rounded-full bg-ink2 flex items-center justify-center text-paper/50 hover:text-paper transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold"
        aria-label="Scroll networks right"
      >
        <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5"><path d="M9 18l6-6-6-6"/></svg>
      </button>
    </div>
  )
}

// Numbered step progress. A real sequence, so numbering carries meaning here.
function StepProgress({ current }: { current: 1 | 2 | 3 }) {
    const currentLabel = STEPS.find((s) => s.n === current)?.label
    return (
        <div className="mb-6">
            <ol aria-label="Progress" className="flex items-center gap-2">
                {STEPS.map((s, i) => {
                    const state = s.n < current ? 'done' : s.n === current ? 'active' : 'upcoming'
                    return (
                        <li
                            key={s.n}
                            aria-current={state === 'active' ? 'step' : undefined}
                            className={`flex items-center ${i < STEPS.length - 1 ? 'flex-1' : ''}`}
                        >
                            <span
                                className={`w-7 h-7 rounded-full flex items-center justify-center text-[11px] font-mono shrink-0 transition-colors ${
                                    state === 'done'
                                        ? 'bg-emerald text-white'
                                        : state === 'active'
                                            ? 'bg-gold text-ink'
                                            : 'bg-ink2 text-paper/50'
                                }`}
                            >
                                {state === 'done' ? (
                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="3" aria-hidden="true">
                                        <path d="M20 6L9 17l-5-5" />
                                    </svg>
                                ) : (
                                    s.n
                                )}
                            </span>
                            <span
                                className={`ml-2 text-xs font-medium hidden sm:inline whitespace-nowrap ${
                                    state === 'active' ? 'text-paper' : state === 'done' ? 'text-paper/70' : 'text-paper/40'
                                }`}
                            >
                                {s.label}
                                <span className="sr-only">
                                    {state === 'done' ? ' (completed)' : state === 'active' ? ' (current step)' : ''}
                                </span>
                            </span>
                            {i < STEPS.length - 1 && (
                                <span aria-hidden="true" className={`h-px flex-1 mx-3 ${s.n < current ? 'bg-emerald/50' : 'bg-paper/10'}`} />
                            )}
                        </li>
                    )
                })}
            </ol>
            <p className="sm:hidden mt-2 text-[11px] font-mono uppercase tracking-wide text-paper/60">
                Step {current} of 3 · {currentLabel}
            </p>
        </div>
    )
}

function SearchBox({
    value,
    onChange,
    label,
}: {
    value: string
    onChange: (v: string) => void
    label: string
}) {
    return (
        <div className="relative">
            <svg
                width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"
                className="absolute left-3 top-1/2 -translate-y-1/2 text-paper/40 pointer-events-none"
                aria-hidden="true"
            >
                <circle cx="11" cy="11" r="7" />
                <path d="M21 21l-4.3-4.3" />
            </svg>
            <input
                type="text"
                placeholder="Search currency"
                value={value}
                onChange={(e) => onChange(e.target.value)}
                onKeyDown={(e) => { if (e.key === 'Escape' && value) { e.preventDefault(); onChange('') } }}
                aria-label={label}
                className="w-full min-h-11 bg-ink2 rounded-md pl-9 pr-11 text-sm text-paper outline-none focus-visible:ring-2 focus-visible:ring-gold placeholder:text-paper/30"
            />
            {value && (
                <button
                    type="button"
                    onClick={() => onChange('')}
                    aria-label="Clear search"
                    className="absolute right-0 top-0 w-11 h-11 flex items-center justify-center text-paper/50 hover:text-paper rounded-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold"
                >
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" aria-hidden="true">
                        <path d="M18 6L6 18M6 6l12 12" />
                    </svg>
                </button>
            )}
        </div>
    )
}

function CheckBadge() {
    return (
        <span className="w-5 h-5 rounded-full bg-gold text-ink flex items-center justify-center shrink-0" aria-hidden="true">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="3.5">
                <path d="M20 6L9 17l-5-5" />
            </svg>
        </span>
    )
}

const ROW_BASE =
    'w-full min-h-[56px] flex items-center gap-3 px-3 py-2 rounded-md border transition-colors text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold focus-visible:ring-inset'
const ROW_SELECTED = 'bg-gold/15 border-gold/60'
const ROW_IDLE = 'border-transparent hover:bg-ink2'

function SendCurrencyRow({
    currency,
    isSelected,
    onSelect,
}: {
    currency: Currency
    isSelected: boolean
    onSelect: () => void
}) {
    return (
        <button
            type="button"
            data-side="send"
            onClick={onSelect}
            aria-pressed={isSelected}
            aria-label={`Send ${currency.name} (${currency.code})`}
            className={`${ROW_BASE} ${isSelected ? ROW_SELECTED : ROW_IDLE}`}
        >
            <CurrencyAvatar currency={currency} />
            <div className="flex-1 min-w-0">
                <p className="text-sm font-medium text-paper truncate">{currency.name}</p>
                <p className="text-xs text-paper/50 font-mono">{currency.code}</p>
            </div>
            {isSelected && <CheckBadge />}
        </button>
    )
}

function ReceiveCurrencyRow({
    currency,
    fromCurr,
    isSelected,
    onSelect,
}: {
    currency: Currency
    fromCurr?: Currency
    isSelected: boolean
    onSelect: () => void
}) {
    let rateText: string | null = null
    let rateKnown = false
    if (fromCurr && currency.id !== fromCurr.id) {
        const localRate = calculateLocalRate(fromCurr, currency)
        rateKnown = Number.isFinite(localRate) && localRate > 0
        rateText = rateKnown ? formatRate(localRate) : 'Rate on request'
    }
    const reserve = formatReserve(currency.reserve)
    const label = `Receive ${currency.name} (${currency.code})${
        rateText ? `, rate ${rateKnown ? `${rateText} ${currency.code}` : 'on request'}` : ''
    }, ${reserve ? `reserve ${reserve}` : 'reserve on request'}`
    return (
        <button
            type="button"
            data-side="receive"
            onClick={onSelect}
            aria-pressed={isSelected}
            aria-label={label}
            className={`${ROW_BASE} ${isSelected ? ROW_SELECTED : ROW_IDLE}`}
        >
            <CurrencyAvatar currency={currency} />
            {/* Stacks rate/reserve under the name on narrow screens */}
            <div className="flex-1 min-w-0 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-1 sm:gap-3">
                <div className="min-w-0">
                    <p className="text-sm font-medium text-paper truncate">{currency.name}</p>
                    <p className="text-xs text-paper/50 font-mono truncate">{currency.code}</p>
                </div>
                <div className="min-w-0 sm:text-right sm:shrink-0 sm:max-w-[55%]">
                    {rateText && (
                        <p className={`text-xs font-mono truncate ${rateKnown ? 'text-paper/90' : 'text-paper/40'}`}>
                            {rateKnown ? `${rateText} ${currency.code}` : rateText}
                        </p>
                    )}
                    <p className="text-[11px] font-mono text-paper/50 truncate">
                        {reserve ? `Reserve ${reserve}` : 'Reserve on request'}
                    </p>
                </div>
            </div>
            {isSelected && <CheckBadge />}
        </button>
    )
}

function ListSkeleton() {
    return (
        <div className="grid gap-4 lg:grid-cols-2" aria-busy="true" aria-label="Loading currencies">
            {[0, 1].map((i) => (
                <div key={i} className="bg-ink2/40 border border-paper/10 rounded-xl p-4 space-y-2">
                    <div className="h-4 w-24 rounded bg-ink2/60 animate-pulse mb-3" />
                    {[0, 1, 2, 3, 4].map((j) => (
                        <div key={j} className="h-14 rounded-md bg-ink2/60 animate-pulse" />
                    ))}
                </div>
            ))}
        </div>
    )
}

function NoResults({ query, onReset }: { query: string; onReset: () => void }) {
    return (
        <div className="text-center py-8">
            <p className="text-xs text-paper/60">
                {query.trim() ? <>No currency matches &ldquo;{query.trim()}&rdquo;</> : 'No currencies match your filters'}
            </p>
            <button
                type="button"
                onClick={onReset}
                className="mt-2 min-h-11 px-3 text-xs text-gold underline underline-offset-2 rounded focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold"
            >
                Clear search
            </button>
        </div>
    )
}

function CopyableWalletId({ value }: { value: string }) {
    const [copied, setCopied] = useState(false)
    const copy = async () => {
        try {
            await navigator.clipboard.writeText(value)
            setCopied(true)
            toast.success('Wallet address copied')
            setTimeout(() => setCopied(false), 1500)
        } catch {
            toast.error('Could not copy — select and copy manually')
        }
    }
    return (
        <div className="bg-ink rounded-md p-3 border border-emerald/20 flex items-center gap-2">
            <p className="font-mono text-sm text-paper break-all flex-1">{value || '—'}</p>
            {value && (
                <button
                    type="button"
                    onClick={copy}
                    aria-label="Copy wallet address"
                    className="shrink-0 w-8 h-8 rounded-md flex items-center justify-center text-paper/50 hover:text-gold hover:bg-ink2 transition-colors"
                >
                    {copied ? (
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#1F7A5C" strokeWidth="2.5">
                            <path d="M20 6L9 17l-5-5" />
                        </svg>
                    ) : (
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8">
                            <rect x="9" y="9" width="12" height="12" rx="2" />
                            <path d="M5 15V5a2 2 0 012-2h10" />
                        </svg>
                    )}
                </button>
            )}
        </div>
    )
}

// --- main component ------------------------------------------------------

export default function AuthenticatedExchangeWizard({ currencies: currenciesProp, compact = false }: Props) {
    const pageWrap = compact ? '' : 'py-2'
    const shell = 'w-full bg-ink border border-paper/10 rounded-2xl'
    const qc = useQueryClient()

    const { data: currenciesRaw, isLoading: currenciesLoading } = useQuery<Currency[]>({
        queryKey: ['currencies'],
        queryFn: () =>
            CurrencyApi.list().then((r) => {
                const d = r.data.data ?? r.data
                return Array.isArray(d) ? d : []
            }),
        staleTime: 0,
        initialData: currenciesProp,
    })

    const activeCurrencies = useMemo(() => {
        const list = Array.isArray(currenciesRaw) ? currenciesRaw : Array.isArray(currenciesProp) ? currenciesProp : []
        return list
            .filter((c) => c.status === 'active' && ((c as any).source === 'classic' || !(c as any).source))
            .map((c) => ({ ...c, wallet_fields: parseWalletFields((c as any).wallet_fields) }))
    }, [currenciesRaw, currenciesProp])

    const availableNetworks = useMemo(() => {
        const seen = new Set<string>()
        activeCurrencies.forEach((c) => {
            const n = extractNetwork((c as any).instruction)
            if (n) seen.add(n)
        })
        return KNOWN_NETWORKS.filter((n) => n.key === 'all' || seen.has(n.key))
    }, [activeCurrencies])

    const [step, setStep] = useState<Step>(1)
    const [fromCode, setFromCode] = useState<string | null>(null)
    const [toCode, setToCode] = useState<string | null>(null)
    const [amount, setAmount] = useState('')
    const [receiveWallet, setReceiveWallet] = useState<Record<string, string>>({})
    const [proofFile, setProofFile] = useState<File | null>(null)
    const [proofPreviewUrl, setProofPreviewUrl] = useState<string | null>(null)
    const [txRef, setTxRef] = useState('')
    const [remarks, setRemarks] = useState('')
    const [dragging, setDragging] = useState(false)
    const [fileError, setFileError] = useState<string | null>(null)
    const [submittedSummary, setSubmittedSummary] = useState<{ from: string; to: string } | null>(null)

    const [sendSearch, setSendSearch] = useState('')
    const [receiveSearch, setReceiveSearch] = useState('')
    const [sendCategory, setSendCategory] = useState<CategoryFilter>('all')
    const [receiveCategory, setReceiveCategory] = useState<CategoryFilter>('all')
    const [sendNetwork, setSendNetwork] = useState<string>('all')
    const [receiveNetwork, setReceiveNetwork] = useState<string>('all')

    const fromCurr = activeCurrencies.find((c) => c.code === fromCode)
    const toCurr = activeCurrencies.find((c) => c.code === toCode)

    // Debounce the amount before it drives the priced (fee-inclusive) API call.
    const debouncedAmount = useDebounced(amount, 250)
    const amountValid = !!debouncedAmount && parseFloat(debouncedAmount) > 0

    const {
        data: calc,
        isFetching: calcLoading,
        isError: calcError,
        isPlaceholderData: calcIsStale,
        refetch: refetchCalc,
    } = useQuery({
        queryKey: ['calc', fromCurr?.id, toCurr?.id, debouncedAmount],
        // The signal aborts the in-flight request when the amount/pair changes.
        queryFn: ({ signal }) =>
            ExchangeApi.calculate({
                type: 'buy',
                from_currency_id: fromCurr!.id,
                to_currency_id: toCurr!.id,
                amount: debouncedAmount,
            }, signal).then((r) => r.data),
        enabled: !!fromCurr && !!toCurr && amountValid,
        // Keep the last result on screen while the next amount is priced.
        placeholderData: (prev, prevQuery) =>
            prevQuery?.queryKey[1] === fromCurr?.id && prevQuery?.queryKey[2] === toCurr?.id ? prev : undefined,
        staleTime: 30_000,
        // A 422 (e.g. amount below fees) won't change on retry; only retry transport/5xx errors.
        retry: (count, err: any) => count < 1 && !(err?.response?.status >= 400 && err?.response?.status < 500),
    })

    const toDecimals = toCurr?.decimal_places ?? 2
    const isTyping = amount !== debouncedAmount
    const calcConfirmed = !!calc && !calcLoading && !isTyping && !calcIsStale
    const estimate = fromCurr && toCurr ? estimateReceive(fromCurr, toCurr, amount) : null
    let receiveAmount: string | null = null
    let receiveState: 'confirmed' | 'estimate' | 'stale' | 'empty' = 'empty'
    if (calcConfirmed && calc?.you_receive) {
        receiveAmount = parseFloat(String(calc.you_receive)).toFixed(toDecimals)
        receiveState = 'confirmed'
    } else if (estimate !== null && !calcError) {
        receiveAmount = estimate.toFixed(toDecimals)
        receiveState = 'estimate'
    } else if (calc?.you_receive && (calcLoading || isTyping)) {
        receiveAmount = parseFloat(String(calc.you_receive)).toFixed(toDecimals)
        receiveState = 'stale'
    }

    const MAX_FILE_MB = 10
    const ACCEPTED_MIME = ['image/', 'application/pdf']
    const ACCEPTED_EXT = ['.jpg', '.jpeg', '.png', '.webp', '.pdf']

    const filterCurrencies = (list: Currency[], search: string, category: CategoryFilter, network: string = 'all') => {
        return list.filter((c) => {
            const matchCat =
                category === 'all' ||
                (category === 'fiat' ? c.type === 'fiat' : category === 'stable' ? c.type === 'stablecoin' : c.type === 'crypto')
            const q = search.trim().toLowerCase()
            const matchSearch = !q || c.code.toLowerCase().includes(q) || c.name.toLowerCase().includes(q)
            if (!matchCat || !matchSearch) return false
            if (network !== 'all') {
                const n = extractNetwork((c as any).instruction)
                if (n !== network) return false
            }
            return true
        })
    }

    useEffect(() => {
        if (activeCurrencies.length > 0 && !fromCode) {
            setFromCode(activeCurrencies[0].code)
        }
    }, [activeCurrencies.length, fromCode])

    const sendCurrencies = filterCurrencies(activeCurrencies, sendSearch, sendCategory, sendNetwork).filter((c) => c.code !== toCode)
    const receiveCurrencies = filterCurrencies(activeCurrencies, receiveSearch, receiveCategory, receiveNetwork).filter(
        (c) => c.code !== fromCode
    )

    const swapCurrencies = () => {
        if (!fromCode || !toCode) return
        setFromCode(toCode)
        setToCode(fromCode)
        setAmount('')
    }

    const validateAndSetFile = (f: File | null) => {
        setFileError(null)
        if (!f) {
            setProofFile(null)
            return
        }
        const mimeOk = ACCEPTED_MIME.some((t) => f.type.startsWith(t))
        const extOk = ACCEPTED_EXT.some((ext) => f.name.toLowerCase().endsWith(ext))
        if (!mimeOk && !extOk) {
            setFileError('Upload an image or PDF file.')
            return
        }
        if (f.size > MAX_FILE_MB * 1024 * 1024) {
            setFileError(`File is too large. Keep it under ${MAX_FILE_MB}MB.`)
            return
        }
        setProofFile(f)
    }

    useEffect(() => {
        if (proofFile && proofFile.type.startsWith('image/')) {
            const url = URL.createObjectURL(proofFile)
            setProofPreviewUrl(url)
            return () => URL.revokeObjectURL(url)
        }
        setProofPreviewUrl(null)
    }, [proofFile])

    const submit = useMutation({
        mutationFn: () => {
            if (!proofFile) throw new Error('Please select a proof file')
            const fd = new FormData()
            fd.append('type', 'buy')
            fd.append('from_currency_id', String(fromCurr!.id))
            fd.append('to_currency_id', String(toCurr!.id))
            fd.append('amount', amount)
            fd.append('receiving_wallet_data', JSON.stringify(receiveWallet))
            fd.append('proof', proofFile)
            if (txRef) fd.append('transaction_ref', txRef)
            if (remarks) fd.append('remarks', remarks)
            return ExchangeApi.create(fd)
        },
        onSuccess: () => {
            qc.invalidateQueries({ queryKey: ['wallets'] })
            qc.invalidateQueries({ queryKey: ['exchange-requests'] })
            toast.success('Exchange submitted')
            setSubmittedSummary({
                from: `${amount} ${fromCurr?.code}`,
                to: `${receiveAmount ?? ''} ${toCurr?.code}`,
            })
            setStep('done')
        },
        onError: (e: any) => {
            const message = e?.response?.data?.message || e?.message || 'Submission failed — try again.'
            toast.error(message)
        },
    })

    const walletFieldsForTo: WalletField[] = (toCurr as any)?.wallet_fields ?? []
    const walletComplete =
        walletFieldsForTo.length > 0
            ? !walletFieldsForTo.some((f) => f.required && !receiveWallet[f.name]?.trim())
            : !!receiveWallet.wallet?.trim()

    const canProceedStep1 = !!fromCurr && !!toCurr && amountValid && calcConfirmed
    const canSubmit = !!proofFile && !fileError && !submit.isPending

    const resetAll = () => {
        setStep(1)
        setFromCode(null)
        setToCode(null)
        setAmount('')
        setReceiveWallet({})
        setProofFile(null)
        setTxRef('')
        setRemarks('')
        setFileError(null)
        setSubmittedSummary(null)
        setSendSearch('')
        setReceiveSearch('')
        setSendCategory('all')
        setReceiveCategory('all')
        setSendNetwork('all')
        setReceiveNetwork('all')
    }

    // Clear stale wallet input if the receiving currency changes.
    useEffect(() => {
        setReceiveWallet({})
    }, [toCurr?.id])

    const proofRef = useRef<HTMLInputElement>(null)

    // Shared amount-key filter: single leading digits, at most one decimal point.
    const sanitizeAmount = (raw: string) => {
        let v = raw.replace(/[^0-9.]/g, '')
        const firstDot = v.indexOf('.')
        if (firstDot !== -1) {
            v = v.slice(0, firstDot + 1) + v.slice(firstDot + 1).replace(/\./g, '')
        }
        return v
    }

    // --- loading / empty guards ---

    if (currenciesLoading && activeCurrencies.length === 0) {
        return (
            <div className={pageWrap}>
                <div className={`${shell} p-4 sm:p-6`}>
                    <ListSkeleton />
                </div>
            </div>
        )
    }

    if (!currenciesLoading && activeCurrencies.length === 0) {
        return (
            <div className={pageWrap}>
                <div className={`${shell} p-8 flex items-center justify-center`}>
                    <div className="text-center max-w-sm">
                        <p className="text-paper text-sm font-medium">No currencies available</p>
                        <p className="text-paper/50 text-xs mt-1">Check back once currencies are enabled for exchange.</p>
                    </div>
                </div>
            </div>
        )
    }

    // STEP 1
    if (step === 1) {
        const resetSend = () => { setSendSearch(''); setSendCategory('all'); setSendNetwork('all') }
        const resetReceive = () => { setReceiveSearch(''); setReceiveCategory('all'); setReceiveNetwork('all') }

        let hint = ''
        let hintIsError = false
        if (!fromCurr) hint = 'Choose a currency to send'
        else if (!toCurr) hint = 'Choose a currency to receive'
        else if (!amountValid && !isTyping) hint = 'Enter an amount'
        else if (calcLoading || isTyping) hint = receiveState === 'estimate' ? 'Estimated. Confirming exact amount…' : 'Calculating…'
        else if (calcError) {
            hint = "Couldn't calculate this rate right now. Check the amount or try again in a moment."
            hintIsError = true
        }

        const localRate = fromCurr && toCurr ? calculateLocalRate(fromCurr, toCurr) : NaN
        const calcRate = calc ? Number(calc.rate) : NaN
        const summaryRate = Number.isFinite(calcRate) && calcRate > 0
            ? formatRate(calcRate)
            : Number.isFinite(localRate) && localRate > 0
                ? formatRate(localRate)
                : null
        const toReserve = toCurr ? formatReserve(toCurr.reserve) : null
        const minBuy = fromCurr ? parseFloat(String(fromCurr.min_buy)) : NaN
        const maxBuy = fromCurr ? parseFloat(String(fromCurr.max_buy)) : NaN
        const hasLimits = Number.isFinite(minBuy) && Number.isFinite(maxBuy) && minBuy > 0 && maxBuy > 0

        return (
            <div className={pageWrap}>
                <div className={`${shell} px-4 sm:px-6 pt-4 sm:pt-6 pb-0`}>
                    <div className="mb-6">
                        <div className="flex items-center gap-2 flex-wrap mb-1">
                            <p className="text-paper/50 font-mono text-[11px] tracking-[0.1em] uppercase">Classic Exchange</p>
                            <span className="inline-flex items-center gap-1 bg-ink2 text-paper/60 border border-paper/10 px-2 py-0.5 rounded-full text-[10px] font-mono">
                                <span className="w-1.5 h-1.5 rounded-full bg-emerald/70" />
                                System: classic
                            </span>
                        </div>
                        <h2 className="text-paper text-lg font-medium">Manual exchange, verified by our team</h2>
                        <p className="text-paper/60 text-sm mt-1">Pay, upload proof, and an admin processes it, usually within 30 Minute.</p>
                    </div>

                    <StepProgress current={1} />

                    <div className="grid gap-3 lg:gap-4 lg:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] mb-6">
                        {/* You Send */}
                        <section aria-labelledby="classic-send-heading" className="bg-ink border border-paper/10 rounded-xl p-4 min-w-0">
                            <h3 id="classic-send-heading" className="text-paper text-sm font-medium mb-3">You send</h3>
                            <div className="mb-3">
                                <CategoryPills value={sendCategory} onChange={setSendCategory} />
                            </div>
                            {sendCategory !== 'fiat' && (
                                <div className="mb-3">
                                    <NetworkPills value={sendNetwork} onChange={setSendNetwork} networks={availableNetworks} />
                                </div>
                            )}
                            <div className="mb-3">
                                <SearchBox value={sendSearch} onChange={setSendSearch} label="Search currencies to send" />
                            </div>
                            <div className="px-3 pb-2 mb-1 border-b border-paper/10">
                                <p className="text-[10px] uppercase tracking-wide text-paper/50 font-mono">Currency</p>
                            </div>
                            <div className="space-y-1.5 scrollbar-dark max-h-72 lg:max-h-[26rem] overflow-y-auto overscroll-contain pr-1">
                                {sendCurrencies.length === 0 ? (
                                    <NoResults query={sendSearch} onReset={resetSend} />
                                ) : (
                                    sendCurrencies.map((curr) => (
                                        <SendCurrencyRow
                                            key={curr.code}
                                            currency={curr}
                                            isSelected={fromCode === curr.code}
                                            onSelect={() => {
                                                setFromCode(curr.code)
                                                setAmount('')
                                            }}
                                        />
                                    ))
                                )}
                                <div aria-hidden="true" className="sticky bottom-0 h-6 bg-gradient-to-t from-ink to-transparent pointer-events-none" />
                            </div>
                        </section>

                        {/* Swap */}
                        <button
                            type="button"
                            onClick={swapCurrencies}
                            disabled={!fromCode || !toCode}
                            aria-label="Swap send and receive currencies"
                            title={!fromCode || !toCode ? 'Choose both currencies to swap' : 'Swap send and receive currencies'}
                            className="justify-self-center self-center w-11 h-11 rounded-full bg-ink2 border border-paper/10 flex items-center justify-center text-paper/70 hover:text-gold hover:border-gold/40 transition-colors disabled:opacity-40 disabled:cursor-not-allowed disabled:hover:text-paper/70 disabled:hover:border-paper/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold"
                        >
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" aria-hidden="true">
                                <path d="M7 4v13M7 4L3 8m4-4l4 4M17 20V7m0 13l4-4m-4 4l-4-4" />
                            </svg>
                        </button>

                        {/* You Receive */}
                        <section aria-labelledby="classic-receive-heading" className="bg-ink border border-paper/10 rounded-xl p-4 min-w-0">
                            <h3 id="classic-receive-heading" className="text-paper text-sm font-medium mb-3">You receive</h3>
                            <div className="mb-3">
                                <CategoryPills value={receiveCategory} onChange={setReceiveCategory} />
                            </div>
                            {receiveCategory !== 'fiat' && (
                                <div className="mb-3">
                                    <NetworkPills value={receiveNetwork} onChange={setReceiveNetwork} networks={availableNetworks} />
                                </div>
                            )}
                            <div className="mb-3">
                                <SearchBox value={receiveSearch} onChange={setReceiveSearch} label="Search currencies to receive" />
                            </div>
                            <div className="flex items-center justify-between px-3 pb-2 mb-1 border-b border-paper/10">
                                <p className="text-[10px] uppercase tracking-wide text-paper/50 font-mono">Currency</p>
                                <p className="text-[10px] uppercase tracking-wide text-paper/50 font-mono text-right">
                                    {fromCurr ? `Rate per 1 ${fromCurr.code}` : 'Rate'}
                                </p>
                            </div>
                            <div className="space-y-1.5 scrollbar-dark max-h-72 lg:max-h-[26rem] overflow-y-auto overscroll-contain pr-1">
                                {receiveCurrencies.length === 0 ? (
                                    <NoResults query={receiveSearch} onReset={resetReceive} />
                                ) : (
                                    receiveCurrencies.map((curr) => (
                                        <ReceiveCurrencyRow
                                            key={curr.code}
                                            currency={curr}
                                            fromCurr={fromCurr}
                                            isSelected={toCode === curr.code}
                                            onSelect={() => setToCode(curr.code)}
                                        />
                                    ))
                                )}
                                <div aria-hidden="true" className="sticky bottom-0 h-6 bg-gradient-to-t from-ink to-transparent pointer-events-none" />
                            </div>
                        </section>
                    </div>

                    {/* Amount and pair summary */}
                    <div className="-mx-4 sm:-mx-6 px-4 sm:px-6 pt-4 border-t border-paper/10">
                        <div className="grid grid-cols-2 gap-3 sm:gap-4 mb-3">
                            <div>
                                <label htmlFor="amount-send" className="text-paper/60 font-mono text-[11px] uppercase tracking-wide block mb-1.5">
                                    Amount to send
                                </label>
                                <input
                                    id="amount-send"
                                    type="text"
                                    inputMode="decimal"
                                    value={amount}
                                    onChange={(e) => setAmount(sanitizeAmount(e.target.value))}
                                    disabled={!toCurr}
                                    placeholder={toCurr ? '0.00' : 'Select a pair'}
                                    className="w-full min-h-11 bg-ink2 rounded-md px-3 py-3 text-sm font-mono text-paper outline-none focus-visible:ring-2 focus-visible:ring-gold placeholder:text-paper/30 disabled:opacity-60 disabled:cursor-not-allowed"
                                />
                            </div>
                            <div>
                                <label htmlFor="amount-receive" className="text-paper/60 font-mono text-[11px] uppercase tracking-wide block mb-1.5">
                                    You&apos;ll receive
                                </label>
                                <div className="relative">
                                    <input
                                        id="amount-receive"
                                        type="text"
                                        readOnly
                                        value={receiveAmount ? (receiveState === 'confirmed' ? receiveAmount : `≈ ${receiveAmount}`) : ''}
                                        placeholder={calcLoading || isTyping ? 'Calculating…' : '0.00'}
                                        data-state={receiveState}
                                        aria-busy={receiveState !== 'confirmed' && (calcLoading || isTyping)}
                                        className={`w-full min-h-11 bg-ink2/60 rounded-md pl-3 pr-9 py-3 text-sm font-mono outline-none cursor-default placeholder:text-paper/30 transition-colors ${receiveState === 'confirmed' ? 'text-gold' : 'text-paper/60'}`}
                                    />
                                    {(calcLoading || isTyping) && !!amount && (
                                        <svg className="animate-spin h-4 w-4 absolute right-3 top-1/2 -translate-y-1/2 text-paper/30" viewBox="0 0 24 24" aria-hidden="true">
                                            <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" fill="none" />
                                            <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
                                        </svg>
                                    )}
                                </div>
                            </div>
                        </div>

                        {fromCurr && toCurr && (
                            <div className="mb-3 rounded-md border border-paper/10 bg-ink2/40 px-3 py-2.5 flex flex-wrap items-center gap-x-4 gap-y-2" aria-label="Selected pair summary">
                                <div className="flex items-center gap-2 font-mono text-sm text-paper">
                                    <CurrencyAvatar currency={fromCurr} size={24} />
                                    {fromCurr.code}
                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" className="text-paper/40" aria-hidden="true">
                                        <path d="M5 12h14M13 6l6 6-6 6" />
                                    </svg>
                                    <CurrencyAvatar currency={toCurr} size={24} />
                                    {toCurr.code}
                                </div>
                                <p className="text-[11px] font-mono text-paper/60">
                                    <span className="text-paper/40 uppercase">Rate </span>
                                    {summaryRate ? `1 ${fromCurr.code} ≈ ${summaryRate} ${toCurr.code}` : 'Rate on request'}
                                </p>
                                <p className="text-[11px] font-mono text-paper/60">
                                    <span className="text-paper/40 uppercase">Reserve </span>
                                    {toReserve ? `${toReserve} ${toCurr.code}` : 'on request'}
                                </p>
                                {hasLimits && (
                                    <p className="text-[11px] font-mono text-paper/60">
                                        <span className="text-paper/40 uppercase">Limits </span>
                                        {formatLimit(minBuy)} – {formatLimit(maxBuy)} {fromCurr.code}
                                    </p>
                                )}
                            </div>
                        )}

                        {calcConfirmed && (
                            <p className="text-paper/50 text-[11px] font-mono mb-3">
                                Rate: 1 {fromCurr?.code} ≈ {Number(calc.rate).toFixed(6)} {toCurr?.code} · Fee: {calc.fee} {fromCurr?.code} ({calc.fee_pct}%)
                            </p>
                        )}
                    </div>

                    {/* Hint and Continue stay pinned to the viewport bottom while scrolling the lists */}
                    <div className="sticky bottom-0 z-10 -mx-4 sm:-mx-6 px-4 sm:px-6 pt-3 pb-4 sm:pb-6 bg-ink border-t border-paper/10 rounded-b-2xl">
                        <p
                            id="classic-continue-hint"
                            aria-live="polite"
                            className={`min-h-[1rem] mb-2 text-[11px] font-mono ${hintIsError ? 'text-brick' : 'text-paper/60'}`}
                        >
                            {hint}
                            {hintIsError && (
                                <button
                                    type="button"
                                    onClick={() => refetchCalc()}
                                    className="ml-2 underline underline-offset-2 text-paper/80 hover:text-gold focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold rounded-sm"
                                >
                                    Retry
                                </button>
                            )}
                        </p>

                        <button
                            type="button"
                            disabled={!canProceedStep1}
                            onClick={() => setStep(2)}
                            aria-describedby="classic-continue-hint"
                            className="w-full min-h-11 bg-gold text-ink font-semibold text-sm py-3 rounded-md hover:bg-goldDark hover:text-white transition-colors disabled:opacity-40 disabled:cursor-not-allowed focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-gold focus-visible:ring-offset-2 focus-visible:ring-offset-ink"
                        >
                            Continue
                        </button>
                    </div>
                </div>
            </div>
        )
    }

    // STEP 2
    if (step === 2) {
        return (
            <div className={pageWrap}>
                <div className={`${shell} p-4 sm:p-6`}>
                    <StepProgress current={2} />
                    <div className="bg-ink border border-paper/10 rounded-xl flex flex-col max-h-[calc(100vh-200px)]">
                        <div className="p-6 overflow-y-auto flex-1">
                            <div className="flex items-center justify-between mb-5">
                                <div>
                                    <p className="text-paper/50 font-mono text-[11px] tracking-[0.1em] uppercase">Exchange order</p>
                                    <p className="text-paper text-sm font-medium mt-0.5">Review and send payment</p>
                                </div>
                            </div>

                            <div className="bg-ink2/60 rounded-md p-4 mb-6">
                                <div className="flex items-center justify-between mb-2">
                                    <div className="flex items-baseline gap-2 font-mono text-sm">
                                        <span className="text-paper">{amount} {fromCurr?.code}</span>
                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" className="text-paper/30">
                                            <path d="M5 12h14M13 6l6 6-6 6" />
                                        </svg>
                                        <span className="text-gold">{receiveAmount} {toCurr?.code}</span>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => setStep(1)}
                                        className="text-[11px] text-paper/40 hover:text-gold uppercase tracking-wide transition-colors"
                                    >
                                        Edit
                                    </button>
                                </div>
                                {calc && (
                                    <p className="text-paper/40 text-[11px] font-mono">
                                        Rate: 1 {fromCurr?.code} ≈ {Number(calc.rate).toFixed(6)} {toCurr?.code} · Fee: {calc.fee} {fromCurr?.code}
                                    </p>
                                )}
                            </div>

                            <div className="space-y-6">
                                {fromCurr && (
                                    <div>
                                        <p className="text-paper text-sm font-medium mb-3">Send payment to this wallet</p>
                                        <div className="bg-emerald/10 border border-emerald/30 rounded-md p-4">
                                            <p className="text-emerald font-semibold text-sm mb-3">{fromCurr.name} wallet</p>
                                            <CopyableWalletId value={fromCurr.wallet_id ?? ''} />
                                        </div>
                                    </div>
                                )}

                                <div>
                                    <p className="text-paper text-sm font-medium mb-3">Receive payment at your wallet</p>
                                    <div className="bg-ink2/30 border border-paper/10 rounded-md p-4 space-y-4">
                                        {walletFieldsForTo.length > 0 ? (
                                            walletFieldsForTo.map((field) => (
                                                <div key={field.name}>
                                                    <label className="text-paper/80 text-sm font-semibold block mb-2">
                                                        {field.label}
                                                        {field.required && <span className="text-brick ml-1">*</span>}
                                                    </label>
                                                    <input
                                                        type={field.type || 'text'}
                                                        value={receiveWallet[field.name] || ''}
                                                        onChange={(e) => setReceiveWallet((prev) => ({ ...prev, [field.name]: e.target.value }))}
                                                        placeholder={field.placeholder || `Enter ${field.label.toLowerCase()}`}
                                                        required={field.required}
                                                        className="w-full bg-ink border border-paper/10 rounded-md px-3 py-2.5 text-sm font-mono text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30"
                                                    />
                                                </div>
                                            ))
                                        ) : (
                                            <div>
                                                <label className="text-paper/80 text-sm font-semibold block mb-2">Wallet address</label>
                                                <input
                                                    type="text"
                                                    value={receiveWallet.wallet || ''}
                                                    onChange={(e) => setReceiveWallet({ wallet: e.target.value })}
                                                    placeholder={`Enter your ${toCurr?.code} wallet address`}
                                                    className="w-full bg-ink border border-paper/10 rounded-md px-3 py-2.5 text-sm font-mono text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30"
                                                />
                                            </div>
                                        )}
                                        <p className="text-xs text-paper/40 leading-relaxed pt-2 border-t border-paper/10">
                                            ⓘ Double-check these details — payments sent to the wrong address can&apos;t be recovered.
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div className="border-t border-paper/10 p-6 flex gap-3 shrink-0">
                            <button
                                onClick={() => setStep(1)}
                                className="flex-1 border border-paper/20 text-paper/80 font-semibold text-sm py-3 rounded-md hover:bg-ink2 transition-colors"
                            >
                                Back
                            </button>
                            <button
                                onClick={() => setStep(3)}
                                disabled={!walletComplete}
                                className="flex-1 bg-gold text-ink font-semibold text-sm py-3 rounded-md hover:bg-goldDark hover:text-white transition-colors disabled:opacity-40 disabled:cursor-not-allowed"
                            >
                                Continue to proof
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        )
    }

    // STEP 3
    if (step === 3) {
        return (
            <div className={pageWrap}>
                <div className={`${shell} p-4 sm:p-6`}>
                    <StepProgress current={3} />
                    <div className="bg-ink border border-paper/10 rounded-xl flex flex-col max-h-[calc(100vh-200px)]">
                        <div className="p-6 overflow-y-auto flex-1">
                            <div className="flex items-center justify-between mb-5">
                                <div>
                                    <p className="text-paper/50 font-mono text-[11px] tracking-[0.1em] uppercase">Exchange proof</p>
                                    <p className="text-paper text-sm font-medium mt-0.5">Upload your payment proof</p>
                                </div>
                            </div>

                            <div className="space-y-6">
                                <button
                                    type="button"
                                    onClick={() => setStep(1)}
                                    className="w-full text-left bg-ink2/50 hover:bg-ink2 border border-paper/10 rounded-md p-4 transition-colors group"
                                >
                                    <div className="flex items-center justify-between">
                                        <div className="flex items-baseline gap-2 font-mono text-sm">
                                            <span className="text-paper">{amount}</span>
                                            <span className="text-paper/50">{fromCurr?.code}</span>
                                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" className="text-paper/30">
                                                <path d="M5 12h14M13 6l6 6-6 6" />
                                            </svg>
                                            <span className="text-gold">{receiveAmount}</span>
                                            <span className="text-gold/60">{toCurr?.code}</span>
                                        </div>
                                        <span className="text-xs text-paper/40 group-hover:text-gold uppercase tracking-wide transition-colors font-semibold">
                      Edit
                    </span>
                                    </div>
                                    {calc && (
                                        <p className="text-paper/40 text-xs font-mono mt-2">
                                            Rate: 1 {fromCode} ≈ {Number(calc.rate).toFixed(6)} {toCode} · Fee: {calc.fee} {fromCode}
                                        </p>
                                    )}
                                </button>

                                <div>
                                    <p className="text-paper text-sm font-medium mb-3">Payment proof</p>
                                    {!proofFile ? (
                                        <div
                                            onDragEnter={(e) => { e.preventDefault(); setDragging(true) }}
                                            onDragOver={(e) => { e.preventDefault(); setDragging(true) }}
                                            onDragLeave={() => setDragging(false)}
                                            onDrop={(e) => {
                                                e.preventDefault()
                                                setDragging(false)
                                                const f = e.dataTransfer.files[0]
                                                if (f) validateAndSetFile(f)
                                            }}
                                            onClick={() => proofRef.current?.click()}
                                            role="button"
                                            tabIndex={0}
                                            onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') proofRef.current?.click() }}
                                            className={`border-2 border-dashed rounded-md p-8 text-center cursor-pointer transition-all ${
                                                dragging ? 'border-gold bg-gold/10' : fileError ? 'border-brick/50' : 'border-ink2 hover:border-paper/20 hover:bg-ink2/30'
                                            }`}
                                        >
                                            <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="1.5" className="mx-auto mb-3">
                                                <path d="M12 16V4M12 4l-4 4M12 4l4 4" />
                                                <path d="M4 16v3a2 2 0 002 2h12a2 2 0 002-2v-3" />
                                            </svg>
                                            <p className="text-paper font-semibold mb-1">Drag and drop your screenshot or PDF</p>
                                            <p className="text-paper/50 text-sm">
                                                or <span className="text-gold underline">browse your files</span>
                                            </p>
                                            <p className="text-paper/30 text-xs mt-2">JPG, PNG or PDF (max {MAX_FILE_MB}MB)</p>
                                            <input
                                                ref={proofRef}
                                                type="file"
                                                accept="image/*,.pdf"
                                                className="hidden"
                                                onChange={(e) => validateAndSetFile(e.target.files?.[0] ?? null)}
                                            />
                                        </div>
                                    ) : (
                                        <div className="border border-emerald/30 bg-emerald/5 rounded-md p-4 flex items-center gap-4">
                      <span className="w-14 h-14 rounded-md bg-ink2 flex items-center justify-center shrink-0">
                        {proofPreviewUrl ? (
                            <img src={proofPreviewUrl} alt="Payment proof preview" className="w-full h-full rounded-md object-cover" />
                        ) : (
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#D4AF37" strokeWidth="1.5">
                                <path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z" />
                                <path d="M14 2v6h6" />
                            </svg>
                        )}
                      </span>
                                            <div className="flex-1 min-w-0">
                                                <p className="text-emerald font-semibold text-sm truncate">{proofFile.name}</p>
                                                <p className="text-paper/50 text-xs mt-0.5">{(proofFile.size / 1024 / 1024).toFixed(2)} MB</p>
                                            </div>
                                            <button
                                                type="button"
                                                onClick={() => { validateAndSetFile(null); if (proofRef.current) proofRef.current.value = '' }}
                                                aria-label="Remove file"
                                                className="text-paper/40 hover:text-brick transition-colors shrink-0 w-9 h-9 rounded-md hover:bg-brick/10 flex items-center justify-center"
                                            >
                                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                                                    <path d="M18 6L6 18M6 6l12 12" />
                                                </svg>
                                            </button>
                                        </div>
                                    )}
                                    {fileError && <p className="text-brick text-xs font-mono mt-2">{fileError}</p>}
                                </div>

                                <div className="grid grid-cols-2 gap-4">
                                    <div>
                                        <label htmlFor="tx-ref" className="text-paper/60 text-xs uppercase tracking-wide font-semibold block mb-2">
                                            Transaction reference
                                        </label>
                                        <input
                                            id="tx-ref"
                                            type="text"
                                            value={txRef}
                                            onChange={(e) => setTxRef(e.target.value)}
                                            placeholder="e.g. bank confirmation ID"
                                            className="w-full bg-ink border border-paper/10 rounded-md px-3 py-2.5 text-sm text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30"
                                        />
                                    </div>
                                    <div>
                                        <label htmlFor="remarks" className="text-paper/60 text-xs uppercase tracking-wide font-semibold block mb-2">
                                            Remarks (optional)
                                        </label>
                                        <input
                                            id="remarks"
                                            type="text"
                                            value={remarks}
                                            onChange={(e) => setRemarks(e.target.value)}
                                            placeholder="Additional notes"
                                            className="w-full bg-ink border border-paper/10 rounded-md px-3 py-2.5 text-sm text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30"
                                        />
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div className="border-t border-paper/10 p-6 flex gap-3 shrink-0">
                            <button
                                onClick={() => setStep(2)}
                                className="flex-1 border border-paper/20 text-paper/80 font-semibold text-sm py-3 rounded-md hover:bg-ink2 transition-colors"
                            >
                                Back
                            </button>
                            <button
                                disabled={!canSubmit}
                                onClick={() => submit.mutate()}
                                className="flex-1 bg-emerald text-white font-semibold text-sm py-3 rounded-md hover:bg-emerald/90 transition-all disabled:opacity-40 disabled:cursor-not-allowed flex items-center justify-center gap-2"
                            >
                                {submit.isPending && (
                                    <svg className="animate-spin h-4 w-4" viewBox="0 0 24 24">
                                        <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" fill="none" />
                                        <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
                                    </svg>
                                )}
                                {submit.isPending ? 'Submitting…' : 'Submit exchange'}
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        )
    }

    // DONE
    if (step === 'done') {
        return (
            <div className={pageWrap}>
                <div className="w-full">
                    <div className="bg-ink border border-paper/10 rounded-2xl px-8 py-16 text-center">
            <span className="inline-flex items-center justify-center w-14 h-14 rounded-full bg-emerald/20 mb-6 animate-[popIn_0.4s_ease]">
              <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#1F7A5C" strokeWidth="2">
                <path d="M20 6L9 17l-5-5" />
              </svg>
            </span>
                        <h2 className="text-paper text-2xl font-semibold mb-3">Exchange submitted successfully</h2>
                        <p className="text-paper/60 text-base max-w-sm mx-auto mb-8">
                            We&apos;ve received your exchange request. An admin will verify your payment and process it within 24 hours.
                        </p>

                        {submittedSummary && (
                            <div className="inline-flex items-center gap-2 bg-ink2 rounded-md px-4 py-2.5 mb-8 font-mono text-sm">
                                <span className="text-paper">{submittedSummary.from}</span>
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" className="text-paper/30">
                                    <path d="M5 12h14M13 6l6 6-6 6" />
                                </svg>
                                <span className="text-gold">{submittedSummary.to}</span>
                            </div>
                        )}

                        <button
                            onClick={resetAll}
                            className="inline-block bg-gold text-ink font-semibold px-8 py-3 rounded-md hover:bg-goldDark hover:text-white transition-all"
                        >
                            Start a new exchange
                        </button>
                    </div>
                </div>
            </div>
        )
    }

    return null
}
