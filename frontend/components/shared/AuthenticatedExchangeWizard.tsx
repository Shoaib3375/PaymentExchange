'use client'
import { useState, useRef } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { ExchangeApi, PaymentMethodApi, CurrencyApi } from '@/lib/api'
import { useDebouncedValue } from '@/lib/hooks'
import type { Currency, PaymentMethod } from '@/lib/types'

type Step = 1 | 2 | 3 | 'done'

interface Props {
  currencies: Currency[]
}

export default function AuthenticatedExchangeWizard({ currencies: currenciesProp }: Props) {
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

  const currencies: Currency[] = Array.isArray(currenciesRaw) ? currenciesRaw : (Array.isArray(currenciesProp) ? currenciesProp : [])
  const paymentMethods: PaymentMethod[] = Array.isArray(paymentMethodsRaw) ? paymentMethodsRaw : []

  const [step, setStep] = useState<Step>(1)
  const [fromCode, setFromCode] = useState<string | null>(null)
  const [toCode, setToCode] = useState<string | null>(null)
  const [amount, setAmount] = useState('')
  const [methodId, setMethodId] = useState<number | null>(null)
  const [proofFile, setProofFile] = useState<File | null>(null)
  const [txRef, setTxRef] = useState('')
  const [remarks, setRemarks] = useState('')
  const [dragging, setDragging] = useState(false)
  const proofRef = useRef<HTMLInputElement>(null)

  const activeCurrencies = currencies.filter((c) => c.status === 'active')
  const fromCurr = activeCurrencies.find((c) => c.code === fromCode)
  const toCurr = activeCurrencies.find((c) => c.code === toCode)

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

  const submit = useMutation({
    mutationFn: () => {
      const fd = new FormData()
      fd.append('from_currency_id', String(fromCurr!.id))
      fd.append('to_currency_id', String(toCurr!.id))
      fd.append('amount', amount)
      fd.append('payment_method_id', String(methodId))
      if (proofFile) fd.append('proof', proofFile)
      if (txRef) fd.append('transaction_ref', txRef)
      if (remarks) fd.append('remarks', remarks)
      return ExchangeApi.create(fd)
    },
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['wallets'] })
      qc.invalidateQueries({ queryKey: ['exchange-requests'] })
      toast.success('Exchange submitted successfully')
      setStep('done')
    },
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Submission failed'),
  })

  const canProceedStep1 = !!fromCurr && !!toCurr && !!amount && parseFloat(amount) > 0 && !!calc && !calcLoading
  const canProceedStep2 = !!methodId
  const canSubmit = !!proofFile && canProceedStep2

  const Dot = ({ n }: { n: number }) => {
    const cur = step === 'done' ? 3 : (step as number)
    return (
      <span className={`w-6 h-6 rounded-full flex items-center justify-center text-xs font-medium transition-colors ${
        n < cur ? 'bg-emerald text-ink' : n === cur ? 'bg-gold text-ink' : 'bg-ink2 text-paper/40'
      }`}>
        {n}
      </span>
    )
  }

  const Line = ({ n }: { n: number }) => {
    const cur = step === 'done' ? 3 : (step as number)
    return <span className={`flex-1 h-px ${n < cur ? 'bg-emerald' : 'bg-ink2'}`} />
  }

  return (
    <div className="relative">
      <div className="bg-ink rounded-xl p-6 shadow-[0_20px_60px_-20px_rgba(18,33,43,0.5)]">
          {/* Header */}
          <div className="flex items-center justify-between mb-5">
            <div>
              <p className="text-paper/50 text-xs tracking-[0.1em] uppercase">Quick Exchange</p>
              <p className="text-paper text-sm font-medium mt-0.5">Convert currencies with secure payment</p>
            </div>
            {step !== 'done' && <span className="stamp text-gold shrink-0">Step {step} / 3</span>}
          </div>

          {/* Progress dots */}
          {step !== 'done' && (
            <div className="flex items-center mb-6 gap-2">
              {[1, 2, 3].map((n, i) => (
                <span key={n} className="contents">
                  <Dot n={n} />
                  {i < 2 && <Line n={n} />}
                </span>
              ))}
            </div>
          )}

          {/* STEP 1: Select currencies & amount */}
          {step === 1 && (
            <div>
              <p className="text-paper text-sm font-medium mb-4">Select currencies & amount</p>
              <div className="space-y-3">
                <div className="grid grid-cols-[1fr_auto_1fr] gap-2 items-end">
                  <div>
                    <label className="text-paper/50 text-[11px] uppercase tracking-wide block mb-1.5">From</label>
                    <select
                      value={fromCode ?? ''}
                      onChange={(e) => { setFromCode(e.target.value || null); setAmount('') }}
                      className="w-full bg-ink2 rounded-md px-3 py-2.5 text-sm font-mono font-medium text-paper outline-none focus:ring-1 focus:ring-gold"
                    >
                      <option value="">Select currency</option>
                      {activeCurrencies.map((c) => <option key={c.id} value={c.code}>{c.code}</option>)}
                    </select>
                  </div>
                  <span className="mb-2.5 text-paper/30">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                  </span>
                  <div>
                    <label className="text-paper/50 text-[11px] uppercase tracking-wide block mb-1.5">To</label>
                    <select
                      value={toCode ?? ''}
                      onChange={(e) => setToCode(e.target.value || null)}
                      className="w-full bg-ink2 rounded-md px-3 py-2.5 text-sm font-mono font-medium text-paper outline-none focus:ring-1 focus:ring-gold"
                    >
                      <option value="">Select currency</option>
                      {activeCurrencies.map((c) => <option key={c.id} value={c.code}>{c.code}</option>)}
                    </select>
                  </div>
                </div>

                <div className="grid grid-cols-2 gap-2">
                  <div>
                    <label className="text-paper/50 text-[11px] uppercase tracking-wide block mb-1.5">Amount to send</label>
                    <input
                      type="text" inputMode="decimal" value={amount}
                      onChange={(e) => setAmount(e.target.value)}
                      placeholder="0.00"
                      disabled={!fromCode}
                      className="w-full bg-ink2 rounded-md px-3 py-2.5 text-sm font-mono text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30 disabled:opacity-40"
                    />
                  </div>
                  <div>
                    <label className="text-paper/50 text-[11px] uppercase tracking-wide block mb-1.5">You'll receive</label>
                    <input
                      type="text" readOnly
                      value={
                        calcLoading ? '…' : 
                        calc?.you_receive ? parseFloat(String(calc.you_receive)).toFixed(toDecimals) : 
                        ''
                      }
                      placeholder={!fromCode || !toCode ? '—' : '0.00'}
                      className="w-full bg-ink2/60 rounded-md px-3 py-2.5 text-sm font-mono text-gold outline-none cursor-default placeholder:text-paper/30"
                    />
                  </div>
                </div>

                {/* Rate info */}
                <div className="min-h-[1.25rem] mt-2">
                  {calcLoading && <p className="text-paper/40 text-[11px] font-mono">Calculating…</p>}
                  {!calcLoading && calcError && <p className="text-brick text-[11px] font-mono">{(calcError as any)?.response?.data?.message || 'Rate unavailable'}</p>}
                  {!calcLoading && !calcError && calc && (
                    <p className="text-paper/40 text-[11px] font-mono">
                      1 {fromCode} ≈ {Number(calc.rate).toFixed(6)} {toCode} · fee {calc.fee} {fromCode} ({calc.fee_pct}%)
                    </p>
                  )}
                  {!calcLoading && !calcError && !calc && fromCode && toCode && amount && (
                    <p className="text-paper/40 text-[11px] font-mono">Enter a valid amount</p>
                  )}
                  {!calcLoading && !calcError && !calc && (!fromCode || !toCode) && (
                    <p className="text-paper/40 text-[11px] font-mono">Select both currencies</p>
                  )}
                </div>
              </div>

              <button
                disabled={!canProceedStep1}
                onClick={() => setStep(2)}
                className="w-full mt-6 bg-gold text-ink font-semibold text-sm py-3 rounded-md hover:bg-goldDark hover:text-white transition-colors disabled:opacity-40 disabled:cursor-not-allowed"
              >
                Continue
              </button>
            </div>
          )}

          {/* STEP 2: Payment method */}
          {step === 2 && (
            <div>
              <p className="text-paper text-sm font-medium mb-4">Choose payment method</p>
              
              {/* Admin wallet message */}
              <div className="bg-emerald/10 border border-emerald/30 rounded-md p-4 mb-4">
                <p className="text-sm text-emerald font-medium flex items-center gap-2 mb-2">
                  <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M12 3l7 3v6c0 4.5-3 7.5-7 9-4-1.5-7-4.5-7-9V6l7-3z"/><path d="M9 12l2 2 4-4"/></svg>
                  Secure Admin Account
                </p>
                <p className="text-xs text-emerald/80 leading-relaxed">
                  Payment received by {fromCurr?.name} administrators: <span className="font-mono font-semibold">{fromCurr?.wallet_id || '—'}</span>
                </p>
              </div>

              {availablePaymentMethods.length === 0 ? (
                <p className="text-sm text-paper/60">No payment methods available for {fromCode}.</p>
              ) : (
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 mb-4">
                  {availablePaymentMethods.map((m) => (
                    <button
                      key={m.id}
                      type="button"
                      onClick={() => setMethodId(m.id)}
                      className={`text-left border rounded-md p-3.5 transition-all ${
                        methodId === m.id ? 'border-gold bg-gold/10' : 'border-ink2 hover:border-gold/50'
                      }`}
                    >
                      <p className="text-sm font-medium text-paper">{m.name}</p>
                      <p className="text-xs text-paper/50 mt-1">{m.type}</p>
                    </button>
                  ))}
                </div>
              )}

              {selectedMethod && (
                <div className="bg-ink2 rounded-md p-4 mb-4">
                  <p className="text-paper/50 text-xs uppercase tracking-wide mb-2">Send to</p>
                  {Object.entries(selectedMethod.account_details ?? {}).map(([k, v]) => v ? (
                    <p key={k} className="font-mono text-xs text-paper">{k.replace(/_/g, ' ')}: {v}</p>
                  ) : null)}
                  {selectedMethod.instructions && (
                    <p className="text-xs text-paper/60 mt-2">{selectedMethod.instructions}</p>
                  )}
                </div>
              )}

              <div className="flex gap-3">
                <button onClick={() => setStep(1)} className="flex-1 border border-paper/20 text-paper/80 text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors">
                  Back
                </button>
                <button
                  disabled={!canProceedStep2}
                  onClick={() => setStep(3)}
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
              <p className="text-paper text-sm font-medium mb-4">Upload payment proof</p>
              <div className="space-y-3">
                <div
                  onDragEnter={(e) => { e.preventDefault(); setDragging(true) }}
                  onDragOver={(e) => { e.preventDefault(); setDragging(true) }}
                  onDragLeave={() => setDragging(false)}
                  onDrop={(e) => { e.preventDefault(); setDragging(false); const f = e.dataTransfer.files[0]; if (f) setProofFile(f) }}
                  onClick={() => proofRef.current?.click()}
                  className={`border-2 border-dashed rounded-md p-6 text-center cursor-pointer transition-colors ${
                    dragging ? 'border-gold bg-gold/10' : 'border-ink2 hover:border-gold/50'
                  }`}
                >
                  <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="1.6" className="mx-auto mb-2"><path d="M12 16V4M12 4l-4 4M12 4l4 4"/><path d="M4 16v3a2 2 0 002 2h12a2 2 0 002-2v-3"/></svg>
                  {proofFile ? (
                    <p className="text-sm font-medium text-emerald">{proofFile.name}</p>
                  ) : (
                    <>
                      <p className="text-sm font-medium text-paper">Drag and drop a screenshot or PDF</p>
                      <p className="text-xs text-paper/50 mt-1">or <span className="text-gold underline">browse your files</span></p>
                    </>
                  )}
                  <input ref={proofRef} type="file" accept="image/*,.pdf" className="hidden" onChange={(e) => setProofFile(e.target.files?.[0] ?? null)} />
                </div>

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
                <button onClick={() => setStep(2)} className="flex-1 border border-paper/20 text-paper/80 text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors">
                  Back
                </button>
                <button
                  disabled={!canSubmit || submit.isPending}
                  onClick={() => submit.mutate()}
                  className="flex-1 bg-emerald text-white font-semibold text-sm py-2.5 rounded-md hover:bg-emerald/90 transition-colors disabled:opacity-40 disabled:cursor-not-allowed flex items-center justify-center gap-2"
                >
                  {submit.isPending && <svg className="animate-spin h-4 w-4" viewBox="0 0 24 24"><circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" fill="none"/><path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/></svg>}
                  {submit.isPending ? 'Submitting…' : 'Submit Exchange'}
                </button>
              </div>
            </div>
          )}

          {/* DONE */}
          {step === 'done' && (
            <div className="text-center py-6">
              <span className="inline-flex items-center justify-center w-12 h-12 rounded-full bg-emerald/20 mb-4">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#1F7A5C" strokeWidth="2"><path d="M20 6L9 17l-5-5"/></svg>
              </span>
              <p className="text-paper text-lg font-semibold">Exchange submitted!</p>
              <p className="text-paper/60 text-sm mt-2">Your exchange request has been received. Admin will verify and process your payment shortly.</p>
              <button
                onClick={() => { setStep(1); setFromCode(null); setToCode(null); setAmount(''); setMethodId(null); setProofFile(null); setTxRef(''); setRemarks('') }}
                className="mt-6 bg-gold text-ink font-semibold text-sm px-6 py-2.5 rounded-md hover:bg-goldDark hover:text-white transition-colors"
              >
                New Exchange
              </button>
            </div>
          )}
      </div>
    </div>
  )
}
