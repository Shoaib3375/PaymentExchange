'use client'
import { useState, useRef, useEffect } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { ExchangeApi, CurrencyApi } from '@/lib/api'
import type { Currency } from '@/lib/types'

type Step = 1 | 2 | 3 | 'done'
type CategoryFilter = 'all' | 'fiat' | 'stable' | 'coin'

export default function ExchangePage() {
    const qc = useQueryClient()

    // Use CurrencyApi for currency selection
    const { data: currenciesRaw } = useQuery<Currency[]>({
        queryKey: ['currencies', 'v4'], // Incremented version to bust cache
        queryFn: () => CurrencyApi.list().then((r) => { const d = r.data.data ?? r.data; return Array.isArray(d) ? d : [] }),
        staleTime: 0, // Don't cache - always fresh
    })

    const currencies: Currency[] = Array.isArray(currenciesRaw) ? currenciesRaw : []
    const activeCurrencies = currencies.filter((c) => c.status === 'active').map(c => ({
        ...c,
        wallet_fields: typeof c.wallet_fields === 'string' ? (() => {
            try {
                return JSON.parse(c.wallet_fields)
            } catch (e) {
                return []
            }
        })() : (Array.isArray(c.wallet_fields) ? c.wallet_fields : [])
    }))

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
    const [submittedSummary, setSubmittedSummary] = useState<{ from: string; to: string; amount: string; receive: string } | null>(null)

    // Dual-panel state
    const [sendSearch, setSendSearch] = useState('')
    const [receiveSearch, setReceiveSearch] = useState('')
    const [sendCategory, setSendCategory] = useState<CategoryFilter>('all')
    const [receiveCategory, setReceiveCategory] = useState<CategoryFilter>('all')

    // Find selected currencies
    const fromCurr = activeCurrencies.find((c) => c.code === fromCode)
    const toCurr = activeCurrencies.find((c) => c.code === toCode)

    // Calculate rates locally using rate_to_base (no API calls needed for display)
    const calculateLocalRate = (from: Currency, to: Currency): number => {
        // Convert: from -> base -> to
        // Example: USD -> BDT -> EUR
        // 1 USD = 120 BDT, 1 EUR = 130 BDT
        // Rate = 120 / 130 = 0.923 EUR per USD
        const fromRate = parseFloat(String(from.rate_to_base))
        const toRate = parseFloat(String(to.rate_to_base))
        return fromRate / toRate
    }

    // Only call API when user enters amount for final calculation with fees
    const { data: calc, isFetching: calcLoading } = useQuery({
        queryKey: ['calc', fromCurr?.id, toCurr?.id, amount],
        queryFn: () => {
            if (!fromCurr || !toCurr || !amount || parseFloat(amount) <= 0) return null
            return ExchangeApi.calculate({
                type: 'buy',
                from_currency_id: fromCurr.id,
                to_currency_id: toCurr.id,
                amount: amount,
            }).then((r) => r.data)
        },
        enabled: !!fromCurr && !!toCurr && !!amount && parseFloat(amount) > 0,
    })

    const toDecimals = toCurr?.decimal_places ?? 2
    const receiveAmount = calc?.you_receive ? parseFloat(String(calc.you_receive)).toFixed(toDecimals) : null

    const MAX_FILE_MB = 10
    const ACCEPTED_TYPES = ['image/', 'application/pdf']

    const filterCurrencies = (currencies: Currency[], search: string, category: CategoryFilter) => {
        return currencies.filter((c) => {
            const matchCat = category === 'all' || 
                (category === 'fiat' ? c.type === 'fiat' : 
                 category === 'stable' ? c.type === 'stablecoin' : 
                 c.type === 'crypto')
            const matchSearch = !search || 
                c.code.toLowerCase().includes(search.toLowerCase()) || 
                c.name.toLowerCase().includes(search.toLowerCase())
            return matchCat && matchSearch
        })
    }

    // Auto-select first currency on load
    useEffect(() => {
        if (activeCurrencies.length > 0 && !fromCode) {
            setFromCode(activeCurrencies[0].code)
        }
    }, [activeCurrencies.length, fromCode])

    const sendCurrencies = filterCurrencies(activeCurrencies, sendSearch, sendCategory).filter(
        (c) => c.code !== toCode
    )
    const receiveCurrencies = filterCurrencies(activeCurrencies, receiveSearch, receiveCategory).filter(
        (c) => c.code !== fromCode
    )

    const validateAndSetFile = (f: File | null) => {
        setFileError(null)
        if (!f) { setProofFile(null); return }
        const typeOk = ACCEPTED_TYPES.some((t) => f.type.startsWith(t))
        if (!typeOk) { setFileError('Upload an image or PDF file.'); return }
        if (f.size > MAX_FILE_MB * 1024 * 1024) { setFileError(`File is too large. Keep it under ${MAX_FILE_MB}MB.`); return }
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
                amount, receive: receiveAmount ?? '',
            })
            setStep('done')
        },
        onError: (e: any) => {
            const message = e?.response?.data?.message || e?.message || 'Submission failed — try again.'
            toast.error(message)
        },
    })

    const canProceedStep1 = !!fromCurr && !!toCurr && !!amount && parseFloat(amount) > 0 && !!calc && !calcLoading
    const canSubmit = !!proofFile && !fileError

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
    }

    // Reset receiveWallet when moving to step 2
    useEffect(() => {
        if (step === 2) {
            setReceiveWallet({})
        }
    }, [step, toCurr?.id])

    const proofRef = useRef<HTMLInputElement>(null)

    const CategoryFilter = ({ categories }: { categories: CategoryFilter[] }) => (
        <div className="flex gap-1 flex-wrap">
            {categories.map((cat) => (
                <button
                    key={cat}
                    onClick={() => {
                        setSendCategory(cat)
                        setReceiveCategory(cat)
                    }}
                    className={`text-[10px] font-mono px-2.5 py-1 rounded border transition-colors ${
                        sendCategory === cat && receiveCategory === cat
                            ? 'bg-gold text-ink border-gold'
                            : 'bg-ink2 text-paper/50 border-paper/10 hover:border-paper/30'
                    }`}
                >
                    {cat === 'all' ? 'ALL' : cat === 'fiat' ? 'FIAT' : cat === 'stable' ? 'STABLE' : 'COIN'}
                </button>
            ))}
        </div>
    )

    const CurrencyItem = ({ currency, isSelected, onSelect }: { currency: Currency; isSelected: boolean; onSelect: () => void }) => {
        const reserve = parseFloat(String(currency.reserve || 0)).toLocaleString('en-US', {
            minimumFractionDigits: 0,
            maximumFractionDigits: 2,
        })

        return (
            <button
                onClick={onSelect}
                className={`w-full flex items-center gap-3 px-3 py-2.5 rounded-md transition-colors text-left ${
                    isSelected
                        ? 'bg-gold/20 border border-gold/30'
                        : 'hover:bg-ink2 border border-transparent'
                }`}
            >
                <span
                    className="w-6 h-6 rounded-full flex items-center justify-center text-[10px] font-semibold shrink-0 overflow-hidden flex-shrink-0"
                    style={{ background: currency.image_path ? 'transparent' : '#1B323F' }}
                >
                    {currency.image_path ? (
                        <img
                            src={`${process.env.NEXT_PUBLIC_API_BASE_URL}/currencies/${currency.id}/image`}
                            alt={currency.code}
                            className="w-full h-full object-cover"
                            onError={(e) => {
                                e.currentTarget.style.display = 'none'
                                e.currentTarget.parentElement!.textContent = currency.symbol
                            }}
                        />
                    ) : (
                        currency.symbol
                    )}
                </span>
                <div className="flex-1 min-w-0">
                    <p className="text-sm font-medium text-paper">{currency.name}</p>
                    <p className="text-xs text-paper/50">{currency.code}</p>
                </div>
            </button>
        )
    }

    const SendCurrencyRow = ({ currency, isSelected, onSelect }: { currency: Currency; isSelected: boolean; onSelect: () => void }) => {
        return (
            <button
                onClick={onSelect}
                className={`w-full flex items-center gap-3 px-3 py-2.5 rounded-md transition-colors text-left ${
                    isSelected
                        ? 'bg-gold/20 border border-gold/30'
                        : 'hover:bg-ink2 border border-transparent'
                }`}
            >
                <span
                    className="w-6 h-6 rounded-full flex items-center justify-center text-[10px] font-semibold shrink-0 overflow-hidden"
                    style={{ background: currency.image_path ? 'transparent' : '#1B323F' }}
                >
                    {currency.image_path ? (
                        <img
                            src={`${process.env.NEXT_PUBLIC_API_BASE_URL}/currencies/${currency.id}/image`}
                            alt={currency.code}
                            className="w-full h-full object-cover"
                            onError={(e) => {
                                e.currentTarget.style.display = 'none'
                                e.currentTarget.parentElement!.textContent = currency.symbol
                            }}
                        />
                    ) : (
                        currency.symbol
                    )}
                </span>
                <div className="flex-1 min-w-0">
                    <p className="text-sm font-medium text-paper">{currency.name}</p>
                    <p className="text-xs text-paper/50">{currency.code}</p>
                </div>
                {isSelected && (
                    <svg 
                        width="20" 
                        height="20" 
                        viewBox="0 0 24 24" 
                        fill="none" 
                        stroke="currentColor" 
                        strokeWidth="2.5" 
                        className="text-gold shrink-0"
                    >
                        <path d="M20 6L9 17l-5-5" />
                    </svg>
                )}
            </button>
        )
    }

    const ReceiveCurrencyRow = ({ currency, isSelected, onSelect }: { currency: Currency; isSelected: boolean; onSelect: () => void }) => {
        let rate = '—'
        let reserve = '—'

        // Calculate rate locally using rate_to_base (instant, no API call)
        if (fromCurr && currency.id !== fromCurr.id) {
            const localRate = calculateLocalRate(fromCurr, currency)
            rate = `1 ${fromCurr.code} → ${localRate.toFixed(8)} ${currency.code}`
        }

        if (currency.reserve) {
            reserve = parseFloat(String(currency.reserve)).toLocaleString('en-US', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2,
            })
        }

        return (
            <button
                onClick={onSelect}
                className={`w-full px-3 py-2.5 rounded-md transition-colors text-left ${
                    isSelected ? 'bg-gold/20 border border-gold/30' : 'hover:bg-ink2 border border-transparent'
                }`}
            >
                <div className="grid grid-cols-[220px_1fr_140px] gap-4 items-center">
                    {/* Currency Icon & Name */}
                    <div className="flex items-center gap-3 min-w-0">
                        <span
                            className="w-6 h-6 rounded-full flex items-center justify-center text-[10px] font-semibold shrink-0 overflow-hidden"
                            style={{ background: currency.image_path ? 'transparent' : '#1B323F' }}
                        >
                            {currency.image_path ? (
                                <img
                                    src={`${process.env.NEXT_PUBLIC_API_BASE_URL}/currencies/${currency.id}/image`}
                                    alt={currency.code}
                                    className="w-full h-full object-cover"
                                    onError={(e) => {
                                        e.currentTarget.style.display = 'none'
                                        e.currentTarget.parentElement!.textContent = currency.symbol
                                    }}
                                />
                            ) : (
                                currency.symbol
                            )}
                        </span>
                        <div className="min-w-0 flex-1">
                            <p className="text-sm font-medium text-paper truncate">{currency.name}</p>
                            <p className="text-xs text-paper/50">{currency.code}</p>
                        </div>
                        {isSelected && (
                            <svg 
                                width="18" 
                                height="18" 
                                viewBox="0 0 24 24" 
                                fill="none" 
                                stroke="currentColor" 
                                strokeWidth="2.5" 
                                className="text-gold shrink-0"
                            >
                                <path d="M20 6L9 17l-5-5" />
                            </svg>
                        )}
                    </div>

                    {/* Rate */}
                    <div className="text-left min-w-0">
                        <p className="text-xs font-mono text-paper/80 truncate">{rate}</p>
                    </div>

                    {/* Reserve */}
                    <div className="text-right whitespace-nowrap">
                        <p className="text-xs font-mono text-paper/70">{reserve} {currency.code}</p>
                    </div>
                </div>
            </button>
        )
    }

    // STEP 1: Dual-panel currency selection
    if (step === 1) {
        return (
            <div className="min-h-screen bg-paper p-4 sm:p-6">
                <div className="max-w-6xl mx-auto">
                    {/* Header */}
                    <div className="mb-6">
                        <p className="text-paper/50 text-xs tracking-[0.1em] uppercase">Authenticated Exchange</p>
                        <p className="text-paper text-lg font-medium mt-1">Quick currency conversion with secure payment</p>
                    </div>

                    {/* Dual panel layout - You Receive gets more width */}
                    <div className="grid md:grid-cols-[380px_1fr] gap-4">
                        {/* LEFT: You Send */}
                        <div className="bg-ink rounded-xl p-6 shadow-[0_20px_60px_-20px_rgba(18,33,43,0.5)]">
                            <div className="mb-3">
                                <p className="text-paper text-sm font-medium">You Send</p>
                            </div>
                            {/* Send Category Filter */}
                            <div className="mb-3">
                                <div className="flex gap-1 flex-wrap">
                                    {(['all', 'fiat', 'stable', 'coin'] as const).map((cat) => (
                                        <button
                                            key={cat}
                                            onClick={() => setSendCategory(cat)}
                                            className={`text-[10px] font-mono px-2.5 py-1 rounded border transition-colors ${
                                                sendCategory === cat
                                                    ? 'bg-gold text-ink border-gold'
                                                    : 'bg-ink2 text-paper/50 border-paper/10 hover:border-paper/30'
                                            }`}
                                        >
                                            {cat === 'all' ? 'ALL' : cat === 'fiat' ? 'FIAT' : cat === 'stable' ? 'STABLE' : 'COIN'}
                                        </button>
                                    ))}
                                </div>
                            </div>
                            <div className="mb-4">
                                <input
                                    type="text"
                                    placeholder="Search"
                                    value={sendSearch}
                                    onChange={(e) => setSendSearch(e.target.value)}
                                    className="w-full bg-ink2 rounded-md px-3 py-2 text-sm text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30"
                                />
                            </div>
                            
                            {/* Column Header */}
                            <div className="px-3 pb-2 mb-1 border-b border-paper/10">
                                <p className="text-[10px] uppercase tracking-wide text-paper/40 font-semibold">Currency</p>
                            </div>
                            
                            <div className="space-y-1.5 max-h-[500px] overflow-y-auto pr-2">
                                {sendCurrencies.length === 0 ? (
                                    <p className="text-xs text-paper/50 text-center py-8">No currencies match</p>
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
                            </div>
                        </div>

                        {/* RIGHT: You Receive */}
                        <div className="bg-ink rounded-xl p-6 shadow-[0_20px_60px_-20px_rgba(18,33,43,0.5)]">
                            <div className="flex items-center justify-between mb-3">
                                <p className="text-paper text-sm font-medium">You Receive</p>
                            </div>
                            {/* Receive Category Filter */}
                            <div className="mb-3">
                                <div className="flex gap-1 flex-wrap">
                                    {(['all', 'fiat', 'stable', 'coin'] as const).map((cat) => (
                                        <button
                                            key={cat}
                                            onClick={() => setReceiveCategory(cat)}
                                            className={`text-[10px] font-mono px-2.5 py-1 rounded border transition-colors ${
                                                receiveCategory === cat
                                                    ? 'bg-gold text-ink border-gold'
                                                    : 'bg-ink2 text-paper/50 border-paper/10 hover:border-paper/30'
                                            }`}
                                        >
                                            {cat === 'all' ? 'ALL' : cat === 'fiat' ? 'FIAT' : cat === 'stable' ? 'STABLE' : 'COIN'}
                                        </button>
                                    ))}
                                </div>
                            </div>
                            <div className="mb-4">
                                <input
                                    type="text"
                                    placeholder="Search"
                                    value={receiveSearch}
                                    onChange={(e) => setReceiveSearch(e.target.value)}
                                    className="w-full bg-ink2 rounded-md px-3 py-2 text-sm text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30"
                                />
                            </div>
                            
                            {/* Column Headers */}
                            {fromCode && (
                                <div className="grid grid-cols-[220px_1fr_140px] gap-4 px-3 pb-2 mb-1 border-b border-paper/10">
                                    <p className="text-[10px] uppercase tracking-wide text-paper/40 font-semibold">Currency</p>
                                    <p className="text-[10px] uppercase tracking-wide text-paper/40 font-semibold">Rate</p>
                                    <p className="text-[10px] uppercase tracking-wide text-paper/40 font-semibold text-right">Reserve</p>
                                </div>
                            )}
                            
                            <div className="space-y-1.5 max-h-[500px] overflow-y-auto pr-2">
                                {receiveCurrencies.length === 0 ? (
                                    <p className="text-xs text-paper/50 text-center py-8">No currencies match</p>
                                ) : (
                                    receiveCurrencies.map((curr) => (
                                        <ReceiveCurrencyRow
                                            key={curr.code}
                                            currency={curr}
                                            isSelected={toCode === curr.code}
                                            onSelect={() => setToCode(curr.code)}
                                        />
                                    ))
                                )}
                            </div>
                        </div>
                    </div>

                    {/* Amount input section */}
                    {fromCode && toCode && (
                        <div className="mt-6 bg-ink rounded-xl p-6 shadow-[0_20px_60px_-20px_rgba(18,33,43,0.5)]">
                            <div className="grid grid-cols-2 gap-4 mb-4">
                                <div>
                                    <label className="text-paper/50 text-[11px] uppercase tracking-wide block mb-1.5">
                                        Amount to send
                                    </label>
                                    <input
                                        type="text"
                                        inputMode="decimal"
                                        value={amount}
                                        onChange={(e) => setAmount(e.target.value.replace(/[^0-9.]/g, ''))}
                                        placeholder="0.00"
                                        className="w-full bg-ink2 rounded-md px-3 py-2.5 text-sm font-mono text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30"
                                    />
                                </div>
                                <div>
                                    <label className="text-paper/50 text-[11px] uppercase tracking-wide block mb-1.5">
                                        You'll receive
                                    </label>
                                    <input
                                        type="text"
                                        readOnly
                                        value={calcLoading ? '' : receiveAmount ?? ''}
                                        placeholder="0.00"
                                        className="w-full bg-ink2/60 rounded-md px-3 py-2.5 text-sm font-mono text-gold outline-none cursor-default placeholder:text-paper/30"
                                    />
                                </div>
                            </div>

                            {calc && (
                                <p className="text-paper/40 text-[11px] font-mono mb-6">
                                    Rate: 1 {fromCurr?.code} ≈ {Number(calc.rate).toFixed(6)} {toCurr?.code} · Fee: {calc.fee} {fromCurr?.code} ({calc.fee_pct}%)
                                </p>
                            )}

                            <button
                                disabled={!canProceedStep1}
                                onClick={() => setStep(2)}
                                className="w-full bg-gold text-ink font-semibold text-sm py-3 rounded-md hover:bg-goldDark hover:text-white transition-colors disabled:opacity-40 disabled:cursor-not-allowed"
                            >
                                Continue
                            </button>
                        </div>
                    )}
                </div>
            </div>
        )
    }

    // STEP 2: Payment wallet info
    if (step === 2) {
        return (
            <div className="min-h-screen bg-paper p-4 sm:p-6">
                <div className="max-w-2xl mx-auto">
                    <div className="bg-ink rounded-xl p-6 shadow-[0_20px_60px_-20px_rgba(18,33,43,0.5)]">
                        <div className="flex items-center justify-between mb-5">
                            <div>
                                <p className="text-paper/50 text-xs tracking-[0.1em] uppercase">Exchange Order</p>
                                <p className="text-paper text-sm font-medium mt-0.5">Review and send payment</p>
                            </div>
                            <span className="stamp text-gold">Step 2 / 3</span>
                        </div>

                        {/* Order Summary */}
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

                        <p className="text-paper text-sm font-medium mb-4">Send payment to wallet</p>

                        {/* Admin wallet message */}
                        <div className="bg-emerald/10 border border-emerald/30 rounded-md p-4 mb-6">
                            <p className="text-sm text-emerald font-medium flex items-center gap-2 mb-2">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                                    <path d="M12 3l7 3v6c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6l7-3z" />
                                    <path d="M9 12l2 2 4-4" />
                                </svg>
                                {fromCurr?.name} Wallet
                            </p>
                            <div className="bg-ink2 rounded p-2">
                                <p className="font-mono text-xs text-paper break-all">{fromCurr?.wallet_id || '—'}</p>
                            </div>
                        </div>

                        {/* Receive Payment Wallet Input - Dynamic Fields */}
                        <div className="mb-6">
                            <p className="text-paper text-sm font-medium mb-3">Your {toCurr?.name} wallet to receive payment</p>
                            <div className="bg-ink2/60 border border-paper/10 rounded-md p-4 space-y-4">
                                {toCurr?.wallet_fields && toCurr.wallet_fields.length > 0 ? (
                                    toCurr.wallet_fields.map((field: any) => (
                                        <div key={field.name}>
                                            <div className="flex items-center gap-2 mb-2">
                                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="text-gold/70">
                                                    <circle cx="12" cy="12" r="1" />
                                                </svg>
                                                <label className="text-xs text-paper/80 uppercase tracking-wide font-semibold">
                                                    {field.label}
                                                    {field.required && <span className="text-brick ml-1">*</span>}
                                                </label>
                                            </div>
                                            <input
                                                type={field.type || 'text'}
                                                value={receiveWallet[field.name] || ''}
                                                onChange={(e) =>
                                                    setReceiveWallet({
                                                        ...receiveWallet,
                                                        [field.name]: e.target.value,
                                                    })
                                                }
                                                placeholder={field.placeholder || `Enter ${field.label.toLowerCase()}`}
                                                required={field.required}
                                                className="w-full bg-ink rounded-md px-3 py-2 text-sm font-mono text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30 placeholder:font-sans"
                                            />
                                        </div>
                                    ))
                                ) : (
                                    <input
                                        type="text"
                                        value={receiveWallet.wallet || ''}
                                        onChange={(e) =>
                                            setReceiveWallet({ wallet: e.target.value })
                                        }
                                        placeholder={`Enter your ${toCurr?.code} wallet address`}
                                        className="w-full bg-ink rounded-md px-3 py-2.5 text-sm font-mono text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30 placeholder:font-sans"
                                    />
                                )}
                                <p className="text-[10px] text-paper/40 leading-relaxed">
                                    ⓘ Enter the wallet details where you want to receive your {toCurr?.code}. Double-check all information carefully.
                                </p>
                            </div>
                        </div>

                        <div className="flex gap-3">
                            <button
                                onClick={() => setStep(1)}
                                className="flex-1 border border-paper/20 text-paper/80 text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors"
                            >
                                Back
                            </button>
                            <button
                                onClick={() => setStep(3)}
                                disabled={
                                    // If currency has defined wallet_fields, check if all required ones are filled
                                    toCurr?.wallet_fields && toCurr.wallet_fields.length > 0
                                        ? toCurr.wallet_fields.some((f: any) => f.required && !receiveWallet[f.name]?.trim())
                                        // If no wallet_fields defined, just check if generic wallet field is filled
                                        : !receiveWallet.wallet?.trim()
                                }
                                className="flex-1 bg-gold text-ink font-semibold text-sm py-2.5 rounded-md hover:bg-goldDark hover:text-white transition-colors disabled:opacity-40 disabled:cursor-not-allowed"
                            >
                                Continue
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        )
    }

    // STEP 3: Upload proof
    if (step === 3) {
        return (
            <div className="min-h-screen bg-paper p-4 sm:p-6">
                <div className="max-w-2xl mx-auto">
                    <div className="bg-ink rounded-xl p-6 shadow-[0_20px_60px_-20px_rgba(18,33,43,0.5)]">
                        <div className="flex items-center justify-between mb-5">
                            <div>
                                <p className="text-paper/50 text-xs tracking-[0.1em] uppercase">Exchange Proof</p>
                                <p className="text-paper text-sm font-medium mt-0.5">Upload your payment proof</p>
                            </div>
                            <span className="stamp text-gold">Step 3 / 3</span>
                        </div>

                        {/* Order Summary */}
                        <button
                            type="button"
                            onClick={() => setStep(1)}
                            className="w-full text-left bg-ink2/60 hover:bg-ink2 border border-paper/10 rounded-md p-3.5 mb-4 transition-colors group"
                        >
                            <div className="flex items-center justify-between">
                                <div className="flex items-baseline gap-2 font-mono text-sm">
                                    <span className="text-paper">{amount} {fromCurr?.code}</span>
                                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" className="text-paper/30">
                                        <path d="M5 12h14M13 6l6 6-6 6" />
                                    </svg>
                                    <span className="text-gold">{receiveAmount} {toCurr?.code}</span>
                                </div>
                                <span className="text-[11px] text-paper/40 group-hover:text-gold uppercase tracking-wide transition-colors">
                                    Edit
                                </span>
                            </div>
                            {calc && (
                                <p className="text-paper/40 text-[11px] font-mono mt-1">
                                    Rate: 1 {fromCurr?.code} ≈ {Number(calc.rate).toFixed(6)} {toCurr?.code} · Fee: {calc.fee} {fromCurr?.code}
                                </p>
                            )}
                        </button>

                        <p className="text-paper text-sm font-medium mb-4">Upload payment proof</p>
                        <div className="space-y-3">
                            {!proofFile ? (
                                <div
                                    onDragEnter={(e) => { e.preventDefault(); setDragging(true) }}
                                    onDragOver={(e) => { e.preventDefault(); setDragging(true) }}
                                    onDragLeave={() => setDragging(false)}
                                    onDrop={(e) => { e.preventDefault(); setDragging(false); const f = e.dataTransfer.files[0]; if (f) validateAndSetFile(f) }}
                                    onClick={() => proofRef.current?.click()}
                                    role="button"
                                    tabIndex={0}
                                    onKeyDown={(e) => { if (e.key === 'Enter' || e.key === ' ') proofRef.current?.click() }}
                                    className={`border-2 border-dashed rounded-md p-6 text-center cursor-pointer transition-colors ${
                                        dragging ? 'border-gold bg-gold/10' : fileError ? 'border-brick/50' : 'border-ink2 hover:border-gold/50'
                                    }`}
                                >
                                    <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="1.6" className="mx-auto mb-2">
                                        <path d="M12 16V4M12 4l-4 4M12 4l4 4" />
                                        <path d="M4 16v3a2 2 0 002 2h12a2 2 0 002-2v-3" />
                                    </svg>
                                    <p className="text-sm font-medium text-paper">Drag and drop a screenshot or PDF</p>
                                    <p className="text-xs text-paper/50 mt-1">
                                        or <span className="text-gold underline">browse your files</span>
                                    </p>
                                    <p className="text-[10px] text-paper/30 mt-2">JPG, PNG or PDF, up to {MAX_FILE_MB}MB</p>
                                    <input
                                        ref={proofRef}
                                        type="file"
                                        accept="image/*,.pdf"
                                        className="hidden"
                                        onChange={(e) => validateAndSetFile(e.target.files?.[0] ?? null)}
                                    />
                                </div>
                            ) : (
                                <div className="border border-emerald/30 bg-emerald/5 rounded-md p-3 flex items-center gap-3">
                                    {proofPreviewUrl ? (
                                        <img
                                            src={proofPreviewUrl}
                                            alt="Payment proof preview"
                                            className="w-14 h-14 rounded object-cover border border-ink2 shrink-0"
                                        />
                                    ) : (
                                        <span className="w-14 h-14 rounded bg-ink2 flex items-center justify-center shrink-0">
                                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#D4AF37" strokeWidth="1.6">
                                                <path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z" />
                                                <path d="M14 2v6h6" />
                                            </svg>
                                        </span>
                                    )}
                                    <div className="min-w-0 flex-1">
                                        <p className="text-sm font-medium text-emerald truncate">{proofFile.name}</p>
                                        <p className="text-xs text-paper/40">{(proofFile.size / 1024 / 1024).toFixed(2)} MB</p>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => { validateAndSetFile(null); if (proofRef.current) proofRef.current.value = '' }}
                                        aria-label="Remove file"
                                        className="text-paper/40 hover:text-brick transition-colors shrink-0 w-7 h-7 rounded-full hover:bg-brick/10 flex items-center justify-center"
                                    >
                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2">
                                            <path d="M18 6L6 18M6 6l12 12" />
                                        </svg>
                                    </button>
                                    <input
                                        ref={proofRef}
                                        type="file"
                                        accept="image/*,.pdf"
                                        className="hidden"
                                        onChange={(e) => validateAndSetFile(e.target.files?.[0] ?? null)}
                                    />
                                </div>
                            )}
                            {fileError && <p className="text-brick text-[11px] font-mono -mt-1">{fileError}</p>}

                            <div className="grid grid-cols-2 gap-2">
                                <div>
                                    <label className="text-paper/50 text-[11px] uppercase tracking-wide block mb-1.5">
                                        Transaction reference
                                    </label>
                                    <input
                                        type="text"
                                        value={txRef}
                                        onChange={(e) => setTxRef(e.target.value)}
                                        placeholder="e.g. bank confirmation ID"
                                        className="w-full bg-ink2 rounded-md px-3 py-2.5 text-sm text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30"
                                    />
                                </div>
                                <div>
                                    <label className="text-paper/50 text-[11px] uppercase tracking-wide block mb-1.5">
                                        Remarks (optional)
                                    </label>
                                    <input
                                        type="text"
                                        value={remarks}
                                        onChange={(e) => setRemarks(e.target.value)}
                                        placeholder="Additional notes"
                                        className="w-full bg-ink2 rounded-md px-3 py-2.5 text-sm text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30"
                                    />
                                </div>
                            </div>
                        </div>

                        <div className="flex gap-3 mt-6">
                            <button
                                onClick={() => setStep(2)}
                                className="flex-1 border border-paper/20 text-paper/80 text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors"
                            >
                                Back
                            </button>
                            <button
                                disabled={!canSubmit || submit.isPending}
                                onClick={() => submit.mutate()}
                                className="flex-1 bg-emerald text-white font-semibold text-sm py-2.5 rounded-md hover:bg-emerald/90 transition-colors disabled:opacity-40 disabled:cursor-not-allowed flex items-center justify-center gap-2"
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
            <div className="min-h-screen bg-paper p-4 sm:p-6">
                <div className="max-w-2xl mx-auto">
                    <div className="bg-ink rounded-xl p-6 shadow-[0_20px_60px_-20px_rgba(18,33,43,0.5)] text-center py-12">
                        <span className="inline-flex items-center justify-center w-14 h-14 rounded-full bg-emerald/20 mb-4 animate-[popIn_0.4s_ease]">
                            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#1F7A5C" strokeWidth="2">
                                <path d="M20 6L9 17l-5-5" />
                            </svg>
                        </span>
                        <p className="text-paper text-lg font-semibold">Exchange submitted</p>
                        <p className="text-paper/60 text-sm mt-2 max-w-sm mx-auto">
                            We've received your request. An admin will verify your payment and process it shortly.
                        </p>

                        {submittedSummary && (
                            <div className="inline-flex items-center gap-2 bg-ink2 rounded-md px-4 py-2.5 mt-4 font-mono text-sm">
                                <span className="text-paper">{submittedSummary.from}</span>
                                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" className="text-paper/30">
                                    <path d="M5 12h14M13 6l6 6-6 6" />
                                </svg>
                                <span className="text-gold">{submittedSummary.to}</span>
                            </div>
                        )}

                        <button
                            onClick={resetAll}
                            className="mt-6 bg-gold text-ink font-semibold text-sm px-6 py-2.5 rounded-md hover:bg-goldDark hover:text-white transition-colors"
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
