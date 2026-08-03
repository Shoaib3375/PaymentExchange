'use client'
import { useState, useRef, useEffect } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { ExchangeApi, PaymentMethodApi, CurrencyApi } from '@/lib/api'
import { useDebouncedValue } from '@/lib/hooks'
import type { Currency, PaymentMethod } from '@/lib/types'

const QUICK_AMOUNTS = ['100', '500', '1000', '5000']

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

  const [mode, setMode] = useState<'buy' | 'sell'>('buy')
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

  useEffect(() => {
    if (paymentMethods.length && !methodId) {
      setMethodId(paymentMethods[0].id)
    }
  }, [paymentMethods, methodId])

  const debouncedAmount = useDebouncedValue(amount, 600)

  const { data: calc, isFetching: calcLoading, error: calcError } = useQuery({
    queryKey: ['calc', fromCurr?.id, toCurr?.id, debouncedAmount, mode],
    queryFn: () => ExchangeApi.calculate({
      type: mode,
      from_currency_id: fromCurr!.id,
      to_currency_id: toCurr!.id,
      amount: debouncedAmount,
    }).then((r) => r.data),
    enabled: !!fromCurr && !!toCurr && !!debouncedAmount && parseFloat(debouncedAmount) > 0,
  })

  const selectedMethod = paymentMethods.find((m) => m.id === methodId)

  const submit = useMutation({
    mutationFn: () => {
      const fd = new FormData()
      fd.append('type', mode)
      fd.append('from_currency_id', String(fromCurr!.id))
      fd.append('to_currency_id', String(toCurr!.id))
      fd.append('amount', amount)
      if (methodId) fd.append('payment_method_id', String(methodId))
      if (proofFile) fd.append('proof', proofFile)
      return ExchangeApi.create(fd)
    },
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['wallets'] })
      qc.invalidateQueries({ queryKey: ['exchange-requests'] })
      toast.success('Exchange submitted successfully')
      setAmount('')
      setProofFile(null)
      setTxRef('')
      setRemarks('')
    },
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Submission failed'),
  })

  const swap = () => {
    setFromCode(toCode)
    setToCode(fromCode)
  }

  const canSubmit = !!fromCurr && !!toCurr && !!amount && parseFloat(amount) > 0 && !!calc && !calcLoading

  return (
    <>
      {/* Page header + buy/sell tabs */}
      <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-4 mb-6">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Exchange</h1>
          <p className="text-sm text-muted mt-0.5">Calculate, choose a payment method, and submit — no wallet is touched until you confirm.</p>
        </div>
        <div role="tablist" className="inline-flex bg-white border border-paper2 rounded-md p-1 self-start">
          <button role="tab" aria-selected={mode === 'buy'} onClick={() => setMode('buy')}
            className="px-5 py-2 rounded-[5px] text-sm font-medium transition-colors aria-[selected=true]:bg-emerald aria-[selected=true]:text-white text-muted hover:text-ink">
            Buy
          </button>
          <button role="tab" aria-selected={mode === 'sell'} onClick={() => setMode('sell')}
            className="px-5 py-2 rounded-[5px] text-sm font-medium transition-colors aria-[selected=true]:bg-brick aria-[selected=true]:text-white text-muted hover:text-ink">
            Sell
          </button>
        </div>
      </div>

      <div className="grid grid-cols-1 xl:grid-cols-3 gap-6 pb-10">

        {/* ── LEFT: FORM ── */}
        <div className="xl:col-span-2 space-y-4">

          {/* Step 1: currency + amount */}
          <div className="bg-white border border-paper2 rounded-lg p-5">
            <div className="flex items-center gap-2 mb-5">
              <span className="w-6 h-6 rounded-full bg-ink text-paper flex items-center justify-center font-mono text-[11px]">1</span>
              <h2 className="font-display font-semibold">Select currency &amp; amount</h2>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-[1fr_auto_1fr] gap-3 items-end">
              {/* From */}
              <div>
                <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">From</label>
                <div className="flex border border-paper2 rounded-md overflow-hidden focus-within:border-gold">
                  <select
                    value={fromCode ?? ''}
                    onChange={(e) => setFromCode(e.target.value || null)}
                    className="bg-paper text-sm font-mono font-medium pl-3 pr-8 py-2.5 border-r border-paper2 outline-none appearance-none"
                    style={{ backgroundImage: `url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='none' stroke='%235B6B70' stroke-width='2'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E")`, backgroundRepeat: 'no-repeat', backgroundPosition: 'right .6rem center' }}
                  >
                    <option value="">Select</option>
                    {activeCurrencies.map((c) => <option key={c.id} value={c.code}>{c.code}</option>)}
                  </select>
                  <input
                    type="text" inputMode="decimal" value={amount}
                    onChange={(e) => setAmount(e.target.value)}
                    placeholder="0.00"
                    disabled={!fromCode}
                    className="w-full px-3 py-2.5 text-sm font-mono outline-none disabled:bg-paper/40 disabled:text-muted placeholder:text-muted/50"
                  />
                </div>
                <div className="flex gap-1.5 mt-2">
                  {QUICK_AMOUNTS.map((q) => (
                    <button key={q} type="button" onClick={() => setAmount(q)}
                      className="text-xs font-mono px-2 py-1 rounded border border-paper2 hover:border-ink text-muted hover:text-ink transition-colors">
                      {Number(q).toLocaleString()}
                    </button>
                  ))}
                </div>
              </div>

              {/* Swap */}
              <button type="button" onClick={swap} aria-label="Swap currencies"
                className="justify-self-center mb-1 w-9 h-9 rounded-full border border-paper2 flex items-center justify-center hover:bg-ink hover:text-white hover:border-ink transition-colors text-muted">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M7 16V4M7 4L3 8M17 8v12m0 0l4-4"/></svg>
              </button>

              {/* To */}
              <div>
                <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">To</label>
                <div className="flex border border-paper2 rounded-md overflow-hidden focus-within:border-gold">
                  <select
                    value={toCode ?? ''}
                    onChange={(e) => setToCode(e.target.value || null)}
                    className="bg-paper text-sm font-mono font-medium pl-3 pr-8 py-2.5 border-r border-paper2 outline-none appearance-none"
                    style={{ backgroundImage: `url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='none' stroke='%235B6B70' stroke-width='2'%3E%3Cpath d='M6 9l6 6 6-6'/%3E%3C/svg%3E")`, backgroundRepeat: 'no-repeat', backgroundPosition: 'right .6rem center' }}
                  >
                    <option value="">Select</option>
                    {activeCurrencies.map((c) => <option key={c.id} value={c.code}>{c.code}</option>)}
                  </select>
                  <input
                    type="text" readOnly
                    value={calcLoading ? '…' : calc ? Number(calc.you_receive).toFixed(toCurr?.decimal_places ?? 2) : ''}
                    placeholder="0.00"
                    className="w-full px-3 py-2.5 text-sm font-mono outline-none bg-paper/40 text-muted placeholder:text-muted/40"
                  />
                </div>
                <p className="text-xs text-muted mt-2">You'll receive the calculated amount below.</p>
              </div>
            </div>

            {/* Rate / fee / reserve row */}
            <div className="grid grid-cols-3 gap-3 mt-5 pt-5 border-t border-paper2 text-sm font-mono">
              <div>
                <p className="text-muted text-[11px] uppercase tracking-wide mb-1">Rate</p>
                {calcLoading
                  ? <p className="text-muted text-xs">Calculating…</p>
                  : calc
                    ? <p className="font-medium">1 {fromCode} = {Number(calc.rate).toFixed(6)} {toCode}</p>
                    : <p className="text-muted text-xs">{fromCode && toCode ? 'Enter amount' : 'Select currencies'}</p>
                }
              </div>
              <div>
                <p className="text-muted text-[11px] uppercase tracking-wide mb-1">Fee</p>
                {calc
                  ? <p className="font-medium">{calc.fee_pct}% <span className="text-muted">({calc.fee} {fromCode})</span></p>
                  : <p className="text-muted text-xs">—</p>
                }
              </div>
              <div>
                <p className="text-muted text-[11px] uppercase tracking-wide mb-1">Reserve</p>
                <p className="font-medium text-emerald">Available</p>
              </div>
            </div>

            {(calcError as any) && (
              <p className="mt-3 text-xs text-brick">{(calcError as any)?.response?.data?.message ?? 'Rate unavailable for this pair'}</p>
            )}
          </div>

          {/* Step 2: payment method */}
          <div className="bg-white border border-paper2 rounded-lg p-5">
            <div className="flex items-center gap-2 mb-5">
              <span className="w-6 h-6 rounded-full bg-ink text-paper flex items-center justify-center font-mono text-[11px]">2</span>
              <h2 className="font-display font-semibold">Choose a payment method</h2>
            </div>

            {paymentMethods.length === 0 ? (
              <p className="text-sm text-muted">No payment methods available.</p>
            ) : (
              <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                {paymentMethods.map((m) => (
                  <button key={m.id} type="button" onClick={() => setMethodId(m.id)}
                    className={`text-left border rounded-md p-3.5 transition-all ${methodId === m.id ? 'border-ink shadow-[0_0_0_1px_#12212B]' : 'border-paper2 hover:border-ink/40'}`}>
                    <div className="flex items-center justify-between mb-2">
                      <span className={`w-8 h-8 rounded flex items-center justify-center ${methodId === m.id ? 'bg-ink' : 'bg-paper'}`}>
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke={methodId === m.id ? '#C9A227' : '#12212B'} strokeWidth="1.8"><rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18"/></svg>
                      </span>
                      <span className={`w-4 h-4 rounded-full border-2 flex items-center justify-center ${methodId === m.id ? 'border-ink' : 'border-paper2'}`}>
                        {methodId === m.id && <span className="w-2 h-2 rounded-full bg-ink" />}
                      </span>
                    </div>
                    <p className="text-sm font-medium">{m.name}</p>
                    <p className="text-xs text-muted mt-0.5">{m.currency?.code ?? m.type}</p>
                  </button>
                ))}
              </div>
            )}

            {selectedMethod && (
              <div className="mt-4 bg-paper rounded-md p-4 flex flex-col sm:flex-row sm:items-center gap-3">
                <div className="flex-1 text-sm">
                  <p className="text-muted text-xs uppercase tracking-wide mb-1">Send payment to</p>
                  {Object.entries(selectedMethod.account_details ?? {}).map(([k, v]) => v ? (
                    <p key={k} className="font-mono text-xs sm:text-sm">{k.replace(/_/g, ' ')}: {v}</p>
                  ) : null)}
                  {selectedMethod.instructions && (
                    <p className="text-xs text-muted mt-1">{selectedMethod.instructions}</p>
                  )}
                </div>
                <button type="button"
                  onClick={() => { navigator.clipboard.writeText(Object.values(selectedMethod.account_details ?? {}).join(' · ')); toast.success('Copied') }}
                  className="shrink-0 text-xs font-medium border border-ink/20 px-3 py-1.5 rounded-md hover:bg-ink hover:text-white transition-colors">
                  Copy details
                </button>
              </div>
            )}
          </div>

          {/* Step 3: buy = proof upload / sell = admin notice */}
          {mode === 'buy' ? (
            <div className="bg-white border border-paper2 rounded-lg p-5">
              <div className="flex items-center gap-2 mb-5">
                <span className="w-6 h-6 rounded-full bg-ink text-paper flex items-center justify-center font-mono text-[11px]">3</span>
                <h2 className="font-display font-semibold">Upload payment proof</h2>
              </div>

              <div
                onDragEnter={(e) => { e.preventDefault(); setDragging(true) }}
                onDragOver={(e) => { e.preventDefault(); setDragging(true) }}
                onDragLeave={() => setDragging(false)}
                onDrop={(e) => { e.preventDefault(); setDragging(false); const f = e.dataTransfer.files[0]; if (f) setProofFile(f) }}
                onClick={() => proofRef.current?.click()}
                className={`border-2 border-dashed rounded-md p-8 text-center cursor-pointer transition-colors ${dragging ? 'border-gold bg-gold/5' : 'border-paper2 hover:border-gold/50'}`}
              >
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="1.6" className="mx-auto mb-2"><path d="M12 16V4M12 4l-4 4M12 4l4 4"/><path d="M4 16v3a2 2 0 002 2h12a2 2 0 002-2v-3"/></svg>
                {proofFile
                  ? <p className="text-sm font-medium text-emerald">{proofFile.name}</p>
                  : <>
                      <p className="text-sm font-medium">Drag and drop a screenshot or PDF</p>
                      <p className="text-xs text-muted mt-1">or <span className="text-emerald underline">browse your files</span> — PNG, JPG, or PDF up to 10MB</p>
                    </>
                }
                <input ref={proofRef} type="file" accept="image/*,.pdf" className="hidden" onChange={(e) => setProofFile(e.target.files?.[0] ?? null)} />
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 mt-4">
                <div>
                  <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Transaction reference</label>
                  <input type="text" value={txRef} onChange={(e) => setTxRef(e.target.value)}
                    placeholder="e.g. bank confirmation ID"
                    className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
                </div>
                <div>
                  <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Remarks (optional)</label>
                  <input type="text" value={remarks} onChange={(e) => setRemarks(e.target.value)}
                    placeholder="Anything the reviewer should know"
                    className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
                </div>
              </div>
            </div>
          ) : (
            <div className="bg-white border border-paper2 rounded-lg p-5">
              <div className="flex items-center gap-2 mb-3">
                <span className="w-6 h-6 rounded-full bg-ink text-paper flex items-center justify-center font-mono text-[11px]">3</span>
                <h2 className="font-display font-semibold">Admin verification</h2>
              </div>
              <p className="text-sm text-muted leading-relaxed">
                Once you submit, we'll send instructions for where to send your{' '}
                <span className="font-mono text-ink">{toCode ?? '—'}</span>. Your{' '}
                <span className="font-mono text-ink">{fromCode ?? '—'}</span> wallet is credited after an admin verifies the funds have arrived — usually within a few hours.
              </p>
            </div>
          )}
        </div>

        {/* ── RIGHT: ORDER SUMMARY (sticky) ── */}
        <div className="xl:col-span-1">
          <div className="sticky top-40 bg-ink rounded-lg p-5 text-paper">
            <p className="text-paper/50 text-xs tracking-[0.1em] uppercase mb-4">Order Summary</p>

            <div className="space-y-3 font-mono text-sm mb-5">
              <div className="flex justify-between">
                <span className="text-paper/60">You pay</span>
                <span className="font-medium">{amount || '0.00'} {fromCode ?? '—'}</span>
              </div>
              <div className="flex justify-between">
                <span className="text-paper/60">Fee</span>
                <span className="text-gold">{calc ? `${calc.fee} ${fromCode}` : '—'}</span>
              </div>
              <div className="flex justify-between">
                <span className="text-paper/60">Rate</span>
                <span>{calc ? Number(calc.rate).toFixed(6) : '—'}</span>
              </div>
              <div className="h-px bg-ink2 my-1" />
              <div className="flex justify-between text-base">
                <span className="text-paper/80">You receive</span>
                <span className="font-semibold text-emerald">
                  {calc ? `${Number(calc.you_receive).toFixed(toCurr?.decimal_places ?? 2)} ${toCode}` : '—'}
                </span>
              </div>
            </div>

            <div className="bg-ink2 rounded-md p-3 mb-5">
              <p className="text-paper/50 text-[11px] uppercase tracking-wide mb-1">Payment method</p>
              <p className="font-mono text-sm">{selectedMethod?.name ?? '—'}</p>
            </div>

            <button
              type="button"
              onClick={() => submit.mutate()}
              disabled={!canSubmit || submit.isPending}
              className={`w-full font-medium text-sm py-3 rounded-md transition-colors mb-2 disabled:opacity-50 disabled:cursor-not-allowed ${mode === 'buy' ? 'bg-emerald text-white hover:bg-emerald/90' : 'bg-brick text-white hover:bg-brick/90'}`}>
              {submit.isPending ? 'Submitting…' : mode === 'buy' ? 'Submit Exchange' : 'Submit Sell Request'}
            </button>
            <button type="button"
              onClick={() => { setFromCode(null); setToCode(null); setAmount(''); setProofFile(null); setTxRef(''); setRemarks('') }}
              className="w-full border border-paper/20 text-paper/80 font-medium text-sm py-3 rounded-md hover:bg-ink2 transition-colors">
              Reset
            </button>

            <p className="text-[11px] text-paper/40 mt-4 leading-relaxed">
              By submitting, you agree to the rate and fee shown above. Rates refresh every 30 seconds and may change if not submitted in time.
            </p>
          </div>
        </div>
      </div>
    </>
  )
}
