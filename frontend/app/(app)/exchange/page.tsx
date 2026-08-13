'use client'
import { useState, useRef, useEffect } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { ExchangeApi, PaymentMethodApi, CurrencyApi } from '@/lib/api'
import { useDebouncedValue } from '@/lib/hooks'
import CurrencyPicker from '@/components/shared/CurrencyPicker'
import type { Currency, PaymentMethod } from '@/lib/types'

type Step = 1 | 2 | 3 | 'done'

export default function ExchangePage() {
    const qc = useQueryClient()

    const { data: currenciesRaw } = useQuery<Currency[]>({
        queryKey: ['currencies'],
        queryFn: () => CurrencyApi.list().then((r) => { const d = r.data.data ?? r.data; return Array.isArray(d) ? d : [] }),
        staleTime: 5 * 60_000,
    })
    const { data: paymentMethodsRaw } = useQuery<PaymentMethod[]>({
        queryKey: ['payment-methods'],
        queryFn: () => PaymentMethodApi.list().then((r) => { const d = r.data.data ?? r.data; return Array.isArray(d) ? d : [] }),
        staleTime: 5 * 60_000,
    })

    const currencies: Currency[] = Array.isArray(currenciesRaw) ? currenciesRaw : []
    const paymentMethods: PaymentMethod[] = Array.isArray(paymentMethodsRaw) ? paymentMethodsRaw : []

    const [step, setStep] = useState<Step>(1)
    const [direction, setDirection] = useState<1 | -1>(1) // for transition direction
    const [fromCode, setFromCode] = useState<string | null>(null)
    const [toCode, setToCode] = useState<string | null>(null)
    const [amount, setAmount] = useState('')
    const [methodId, setMethodId] = useState<number | null>(null)
    const [proofFile, setProofFile] = useState<File | null>(null)
    const [proofPreviewUrl, setProofPreviewUrl] = useState<string | null>(null)
    const [txRef, setTxRef] = useState('')
    const [remarks, setRemarks] = useState('')
    const [dragging, setDragging] = useState(false)
    const [fileError, setFileError] = useState<string | null>(null)
    const [copiedKey, setCopiedKey] = useState<string | null>(null)
    const proofRef = useRef<HTMLInputElement>(null)
    const [submittedSummary, setSubmittedSummary] = useState<{ from: string; to: string; amount: string; receive: string } | null>(null)

    const activeCurrencies = currencies.filter((c) => c.status === 'active')
    const fromCurr = activeCurrencies.find((c) => c.code === fromCode)
    const toCurr = activeCurrencies.find((c) => c.code === toCode)

    // Filter payment methods based on selected currency
    const availablePaymentMethods = fromCurr
        ? paymentMethods.filter((m) => !m.currency_id || m.currency_id === fromCurr.id)
        : paymentMethods

    const debouncedAmount = useDebouncedValue(amount, 600)

    const { data: calc, isFetching: calcLoading, error: calcError } = useQuery({
        queryKey: ['calc', fromCurr?.id, toCurr?.id, debouncedAmount],
        queryFn: () => ExchangeApi.calculate({
            type: 'buy',
            from_currency_id: fromCurr!.id,
            to_currency_id: toCurr!.id,
            amount: debouncedAmount,
        }).then((r) => r.data),
        enabled: !!fromCurr && !!toCurr && !!debouncedAmount && parseFloat(debouncedAmount) > 0,
    })

    const selectedMethod = availablePaymentMethods.find((m) => m.id === methodId)
    const toDecimals = toCurr?.decimal_places ?? 2
    const receiveAmount = calc?.you_receive ? parseFloat(String(calc.you_receive)).toFixed(toDecimals) : null

    const MAX_FILE_MB = 10
    const ACCEPTED_TYPES = ['image/', 'application/pdf']

    const goTo = (s: Step) => {
        setDirection(typeof s === 'number' && typeof step === 'number' ? (s > step ? 1 : -1) : 1)
        setStep(s)
    }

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

    const copyToClipboard = async (key: string, value: string) => {
        try {
            await navigator.clipboard.writeText(value)
            setCopiedKey(key)
            setTimeout(() => setCopiedKey((k) => (k === key ? null : k)), 1500)
        } catch {
            toast.error('Could not copy — select and copy manually.')
        }
    }

    const submit = useMutation({
        mutationFn: () => {
            const fd = new FormData()
            fd.append('from_currency_id', String(fromCurr!.id))
            fd.append('to_currency_id', String(toCurr!.id))
            fd.append('amount', amount)
            fd.append('payment_method_id', String(methodId))
            if (txRef) fd.append('transaction_reference', txRef)
            if (remarks) fd.append('remarks', remarks)
            if (proofFile) fd.append('proof', proofFile)
            return ExchangeApi.create(fd)
        },
        onSuccess: () => {
            qc.invalidateQueries({ queryKey: ['wallets'] })
            qc.invalidateQueries({ queryKey: ['exchange-requests'] })
            toast.success('Exchange submitted')
            setSubmittedSummary({
                from: `${amount} ${fromCode}`,
                to: `${receiveAmount ?? ''} ${toCode}`,
                amount, receive: receiveAmount ?? '',
            })
            goTo('done')
        },
        onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Submission failed — try again.'),
    })

    const canProceedStep1 = !!fromCurr && !!toCurr && !!amount && parseFloat(amount) > 0 && !!calc && !calcLoading
    const canProceedStep2 = !!methodId
    const canSubmit = !!proofFile && canProceedStep2 && !fileError

    const resetAll = () => {
        goTo(1)
        setFromCode(null); setToCode(null); setAmount(''); setMethodId(null)
        setProofFile(null); setTxRef(''); setRemarks(''); setFileError(null)
        setSubmittedSummary(null)
    }

    const swapCurrencies = () => {
        if (!fromCode && !toCode) return
        const prevFrom = fromCode
        setFromCode(toCode)
        setToCode(prevFrom)
        setAmount('')
        setMethodId(null)
    }

    const Dot = ({ n }: { n: number }) => {
        const cur = step === 'done' ? 4 : (step as number)
        const done = n < cur
        const active = n === cur
        return (
            <span
                className={`relative w-7 h-7 rounded-full flex items-center justify-center text-xs font-semibold transition-all duration-300 ${
                    done ? 'bg-emerald text-ink' : active ? 'bg-gold text-ink ring-4 ring-gold/20' : 'bg-ink2 text-paper/40'
                }`}
            >
        {done ? (
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="3"><path d="M20 6L9 17l-5-5" /></svg>
        ) : n}
      </span>
        )
    }

    const Line = ({ n }: { n: number }) => {
        const cur = step === 'done' ? 4 : (step as number)
        return (
            <span className="flex-1 h-px bg-ink2 relative overflow-hidden">
        <span
            className="absolute inset-0 bg-emerald transition-transform duration-500 origin-left"
            style={{ transform: n < cur ? 'scaleX(1)' : 'scaleX(0)' }}
        />
      </span>
        )
    }

    const stepLabels: Record<number, string> = { 1: 'Amount', 2: 'Payment', 3: 'Proof' }

    // Order summary shown in steps 2 & 3 to keep context visible
    const OrderSummary = () => (
        <button
            type="button"
            onClick={() => goTo(1)}
            className="w-full text-left bg-ink2/60 hover:bg-ink2 border border-paper/10 rounded-md p-3.5 mb-4 transition-colors group"
        >
            <div className="flex items-center justify-between">
                <div className="flex items-baseline gap-2 font-mono text-sm">
                    <span className="text-paper">{amount} {fromCode}</span>
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" className="text-paper/30"><path d="M5 12h14M13 6l6 6-6 6" /></svg>
                    <span className="text-gold">{receiveAmount} {toCode}</span>
                </div>
                <span className="text-[11px] text-paper/40 group-hover:text-gold uppercase tracking-wide transition-colors">Edit</span>
            </div>
            {calc && (
                <p className="text-paper/40 text-[11px] font-mono mt-1">
                    rate 1 {fromCode} ≈ {Number(calc.rate).toFixed(6)} {toCode} · fee {calc.fee} {fromCode}
                </p>
            )}
        </button>
    )

    return (
        <div className="min-h-screen bg-paper p-4 sm:p-6">
            <div className="max-w-2xl mx-auto">
                <div className="bg-ink rounded-xl p-6 shadow-[0_20px_60px_-20px_rgba(18,33,43,0.5)]">
                    {/* Header */}
                    <div className="flex items-center justify-between mb-5">
                        <div>
                            <p className="text-paper/50 text-xs tracking-[0.1em] uppercase">Authenticated Exchange</p>
                            <p className="text-paper text-sm font-medium mt-0.5">Quick currency conversion with secure payment</p>
                        </div>
                        {step !== 'done' && <span className="stamp text-gold shrink-0">Step {step} / 3</span>}
                    </div>

                    {/* Progress dots with labels */}
                    {step !== 'done' && (
                        <div className="mb-6">
                            <div className="flex items-center gap-2">
                                {[1, 2, 3].map((n, i) => (
                                    <span key={n} className="contents">
                    <Dot n={n} />
                                        {i < 2 && <Line n={n} />}
                  </span>
                                ))}
                            </div>
                            <div className="flex justify-between mt-1.5 px-0.5">
                                {[1, 2, 3].map((n) => (
                                    <span
                                        key={n}
                                        className={`text-[10px] uppercase tracking-wide transition-colors ${
                                            n === step ? 'text-gold font-medium' : n < (step as number) ? 'text-emerald' : 'text-paper/30'
                                        }`}
                                    >
                    {stepLabels[n]}
                  </span>
                                ))}
                            </div>
                        </div>
                    )}

                    <div
                        key={String(step)}
                        className="animate-[fadeSlide_0.28s_ease]"
                        style={{ ['--dir' as any]: direction }}
                    >
                        {/* STEP 1: Select currencies & amount */}
                        {step === 1 && (
                            <div>
                                <p className="text-paper text-sm font-medium mb-4">Select currencies & amount</p>
                                <div className="space-y-3">
                                    <div className="grid grid-cols-[1fr_auto_1fr] gap-2 items-end">
                                        <CurrencyPicker
                                            currencies={activeCurrencies}
                                            value={fromCode ?? ''}
                                            onChange={(code) => { setFromCode(code); setAmount('') }}
                                            label="From"
                                        />
                                        <button
                                            type="button"
                                            onClick={swapCurrencies}
                                            disabled={!fromCode && !toCode}
                                            title="Swap currencies"
                                            aria-label="Swap from and to currencies"
                                            className="mb-2.5 w-8 h-8 rounded-full flex items-center justify-center text-paper/40 bg-ink2 hover:bg-gold hover:text-ink transition-colors disabled:opacity-30 disabled:hover:bg-ink2 disabled:hover:text-paper/40"
                                        >
                                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2"><path d="M7 10l5-5 5 5M7 14l5 5 5-5" /></svg>
                                        </button>
                                        <CurrencyPicker
                                            currencies={activeCurrencies}
                                            value={toCode ?? ''}
                                            onChange={(code) => setToCode(code)}
                                            label="To"
                                        />
                                    </div>

                                    <div className="grid grid-cols-2 gap-2">
                                        <div>
                                            <label className="text-paper/50 text-[11px] uppercase tracking-wide block mb-1.5">Amount to send</label>
                                            <input
                                                type="text" inputMode="decimal" value={amount}
                                                onChange={(e) => setAmount(e.target.value.replace(/[^0-9.]/g, ''))}
                                                placeholder="0.00"
                                                disabled={!fromCode}
                                                className="w-full bg-ink2 rounded-md px-3 py-2.5 text-sm font-mono text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30 disabled:opacity-40 transition-shadow"
                                            />
                                        </div>
                                        <div>
                                            <label className="text-paper/50 text-[11px] uppercase tracking-wide block mb-1.5">You'll receive</label>
                                            <input
                                                type="text" readOnly
                                                value={calcLoading ? '' : receiveAmount ?? ''}
                                                placeholder={!fromCode || !toCode ? '—' : '0.00'}
                                                className="w-full bg-ink2/60 rounded-md px-3 py-2.5 text-sm font-mono text-gold outline-none cursor-default placeholder:text-paper/30"
                                            />
                                        </div>
                                    </div>

                                    {/* Rate info */}
                                    <div className="min-h-[1.25rem] mt-2 flex items-center gap-1.5">
                                        {calcLoading && (
                                            <>
                                                <span className="w-3 h-3 border-[1.5px] border-paper/30 border-t-gold rounded-full animate-spin inline-block" />
                                                <p className="text-paper/40 text-[11px] font-mono">Getting the rate…</p>
                                            </>
                                        )}
                                        {!calcLoading && calcError && <p className="text-brick text-[11px] font-mono">{(calcError as any)?.response?.data?.message || 'Rate unavailable — try a different amount.'}</p>}
                                        {!calcLoading && !calcError && calc && (
                                            <p className="text-paper/40 text-[11px] font-mono">
                                                1 {fromCode} ≈ {Number(calc.rate).toFixed(6)} {toCode} · fee {calc.fee} {fromCode} ({calc.fee_pct}%)
                                            </p>
                                        )}
                                        {!calcLoading && !calcError && !calc && fromCode && toCode && amount && (
                                            <p className="text-paper/40 text-[11px] font-mono">Enter a valid amount</p>
                                        )}
                                        {!calcLoading && !calcError && !calc && (!fromCode || !toCode) && (
                                            <p className="text-paper/40 text-[11px] font-mono">Select both currencies to see the rate</p>
                                        )}
                                    </div>
                                </div>

                                <button
                                    disabled={!canProceedStep1}
                                    onClick={() => goTo(2)}
                                    className="w-full mt-6 bg-gold text-ink font-semibold text-sm py-3 rounded-md hover:bg-goldDark hover:text-white transition-colors disabled:opacity-40 disabled:cursor-not-allowed"
                                >
                                    Continue
                                </button>
                            </div>
                        )}

                        {/* STEP 2: Payment method */}
                        {step === 2 && (
                            <div>
                                <OrderSummary />
                                <p className="text-paper text-sm font-medium mb-4">Choose a payment method</p>

                                {/* Admin wallet message */}
                                <div className="bg-emerald/10 border border-emerald/30 rounded-md p-4 mb-4">
                                    <p className="text-sm text-emerald font-medium flex items-center gap-2 mb-2">
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M12 3l7 3v6c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6l7-3z" /><path d="M9 12l2 2 4-4" /></svg>
                                        Secure admin account
                                    </p>
                                    <div className="flex items-center gap-2">
                                        <p className="text-xs text-emerald/80 leading-relaxed">
                                            Send payment to {fromCurr?.name} administrators:
                                        </p>
                                        {fromCurr?.wallet_id && (
                                            <button
                                                type="button"
                                                onClick={() => copyToClipboard('admin-wallet', fromCurr.wallet_id!)}
                                                className="font-mono font-semibold text-xs text-emerald bg-emerald/10 hover:bg-emerald/20 px-1.5 py-0.5 rounded transition-colors inline-flex items-center gap-1"
                                            >
                                                {fromCurr.wallet_id}
                                                {copiedKey === 'admin-wallet' ? (
                                                    <span className="text-[10px]">✓ copied</span>
                                                ) : (
                                                    <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><rect x="9" y="9" width="13" height="13" rx="2" /><path d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1" /></svg>
                                                )}
                                            </button>
                                        )}
                                    </div>
                                </div>

                                {availablePaymentMethods.length === 0 ? (
                                    <div className="text-center py-6 border border-dashed border-ink2 rounded-md mb-4">
                                        <p className="text-sm text-paper/60">No payment methods are set up for {fromCode} yet.</p>
                                        <p className="text-xs text-paper/40 mt-1">Try a different currency or check back soon.</p>
                                    </div>
                                ) : (
                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-4">
                                        {availablePaymentMethods.map((m) => (
                                            <button
                                                key={m.id}
                                                type="button"
                                                onClick={() => setMethodId(m.id)}
                                                aria-pressed={methodId === m.id}
                                                className={`text-left border rounded-md p-3.5 transition-all ${
                                                    methodId === m.id ? 'border-gold bg-gold/10 ring-1 ring-gold/30' : 'border-ink2 hover:border-gold/50'
                                                }`}
                                            >
                                                <div className="flex items-center justify-between">
                                                    <p className="text-sm font-medium text-paper">{m.name}</p>
                                                    {methodId === m.id && (
                                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" className="text-gold"><path d="M20 6L9 17l-5-5" /></svg>
                                                    )}
                                                </div>
                                                <p className="text-xs text-paper/50 mt-1">{m.type}</p>
                                            </button>
                                        ))}
                                    </div>
                                )}

                                {selectedMethod && (
                                    <div className="bg-ink2 rounded-md p-4 mb-4">
                                        <p className="text-paper/50 text-xs uppercase tracking-wide mb-2">Send to</p>
                                        {Object.entries(selectedMethod.account_details ?? {}).map(([k, v]) => v ? (
                                            <div key={k} className="flex items-center justify-between gap-2 py-0.5 group">
                                                <p className="font-mono text-xs text-paper">{k.replace(/_/g, ' ')}: {v}</p>
                                                <button
                                                    type="button"
                                                    onClick={() => copyToClipboard(k, String(v))}
                                                    className="text-paper/30 hover:text-gold transition-colors opacity-0 group-hover:opacity-100"
                                                    aria-label={`Copy ${k}`}
                                                >
                                                    {copiedKey === k ? (
                                                        <span className="text-[10px] text-emerald">✓ copied</span>
                                                    ) : (
                                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><rect x="9" y="9" width="13" height="13" rx="2" /><path d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1" /></svg>
                                                    )}
                                                </button>
                                            </div>
                                        ) : null)}
                                        {selectedMethod.instructions && (
                                            <p className="text-xs text-paper/60 mt-2">{selectedMethod.instructions}</p>
                                        )}
                                    </div>
                                )}

                                <div className="flex gap-3">
                                    <button onClick={() => goTo(1)} className="flex-1 border border-paper/20 text-paper/80 text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors">
                                        Back
                                    </button>
                                    <button
                                        disabled={!canProceedStep2}
                                        onClick={() => goTo(3)}
                                        className="flex-1 bg-gold text-ink font-semibold text-sm py-2.5 rounded-md hover:bg-goldDark hover:text-white transition-colors disabled:opacity-40 disabled:cursor-not-allowed"
                                    >
                                        Continue
                                    </button>
                                </div>
                            </div>
                        )}

                        {/* STEP 3: Upload proof */}
                        {step === 3 && (
                            <div>
                                <OrderSummary />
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
                                            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="1.6" className="mx-auto mb-2"><path d="M12 16V4M12 4l-4 4M12 4l4 4" /><path d="M4 16v3a2 2 0 002 2h12a2 2 0 002-2v-3" /></svg>
                                            <p className="text-sm font-medium text-paper">Drag and drop a screenshot or PDF</p>
                                            <p className="text-xs text-paper/50 mt-1">or <span className="text-gold underline">browse your files</span></p>
                                            <p className="text-[10px] text-paper/30 mt-2">JPG, PNG or PDF, up to {MAX_FILE_MB}MB</p>
                                            <input ref={proofRef} type="file" accept="image/*,.pdf" className="hidden" onChange={(e) => validateAndSetFile(e.target.files?.[0] ?? null)} />
                                        </div>
                                    ) : (
                                        <div className="border border-emerald/30 bg-emerald/5 rounded-md p-3 flex items-center gap-3">
                                            {proofPreviewUrl ? (
                                                <img src={proofPreviewUrl} alt="Payment proof preview" className="w-14 h-14 rounded object-cover border border-ink2 shrink-0" />
                                            ) : (
                                                <span className="w-14 h-14 rounded bg-ink2 flex items-center justify-center shrink-0">
                          <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#D4AF37" strokeWidth="1.6"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z" /><path d="M14 2v6h6" /></svg>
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
                                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2"><path d="M18 6L6 18M6 6l12 12" /></svg>
                                            </button>
                                            <input ref={proofRef} type="file" accept="image/*,.pdf" className="hidden" onChange={(e) => validateAndSetFile(e.target.files?.[0] ?? null)} />
                                        </div>
                                    )}
                                    {fileError && <p className="text-brick text-[11px] font-mono -mt-1">{fileError}</p>}

                                    <div className="grid grid-cols-2 gap-2">
                                        <div>
                                            <label className="text-paper/50 text-[11px] uppercase tracking-wide block mb-1.5">Transaction reference</label>
                                            <input
                                                type="text"
                                                value={txRef}
                                                onChange={(e) => setTxRef(e.target.value)}
                                                placeholder="e.g. bank confirmation ID"
                                                className="w-full bg-ink2 rounded-md px-3 py-2.5 text-sm text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30"
                                            />
                                        </div>
                                        <div>
                                            <label className="text-paper/50 text-[11px] uppercase tracking-wide block mb-1.5">Remarks (optional)</label>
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
                                    <button onClick={() => goTo(2)} className="flex-1 border border-paper/20 text-paper/80 text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors">
                                        Back
                                    </button>
                                    <button
                                        disabled={!canSubmit || submit.isPending}
                                        onClick={() => submit.mutate()}
                                        className="flex-1 bg-emerald text-white font-semibold text-sm py-2.5 rounded-md hover:bg-emerald/90 transition-colors disabled:opacity-40 disabled:cursor-not-allowed flex items-center justify-center gap-2"
                                    >
                                        {submit.isPending && <svg className="animate-spin h-4 w-4" viewBox="0 0 24 24"><circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" fill="none" /><path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" /></svg>}
                                        {submit.isPending ? 'Submitting…' : 'Submit exchange'}
                                    </button>
                                </div>
                            </div>
                        )}

                        {/* DONE */}
                        {step === 'done' && (
                            <div className="text-center py-6">
                <span className="inline-flex items-center justify-center w-14 h-14 rounded-full bg-emerald/20 mb-4 animate-[popIn_0.4s_ease]">
                  <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#1F7A5C" strokeWidth="2"><path d="M20 6L9 17l-5-5" /></svg>
                </span>
                                <p className="text-paper text-lg font-semibold">Exchange submitted</p>
                                <p className="text-paper/60 text-sm mt-2 max-w-sm mx-auto">We've received your request. An admin will verify your payment and process it shortly.</p>

                                {submittedSummary && (
                                    <div className="inline-flex items-center gap-2 bg-ink2 rounded-md px-4 py-2.5 mt-4 font-mono text-sm">
                                        <span className="text-paper">{submittedSummary.from}</span>
                                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" className="text-paper/30"><path d="M5 12h14M13 6l6 6-6 6" /></svg>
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
                        )}
                    </div>
                </div>
            </div>

            <style jsx global>{`
        @keyframes fadeSlide {
          from { opacity: 0; transform: translateX(calc(var(--dir, 1) * 10px)); }
          to { opacity: 1; transform: translateX(0); }
        }
        @keyframes popIn {
          0% { transform: scale(0.6); opacity: 0; }
          70% { transform: scale(1.08); opacity: 1; }
          100% { transform: scale(1); }
        }
        @media (prefers-reduced-motion: reduce) {
          .animate-\\[fadeSlide_0\\.28s_ease\\], .animate-\\[popIn_0\\.4s_ease\\] {
            animation: none !important;
          }
        }
      `}</style>
        </div>
    )
}
