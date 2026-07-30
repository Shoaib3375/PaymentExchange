'use client'
import { useState, useEffect } from 'react'
import { useQuery } from '@tanstack/react-query'
import { useCurrencies, usePaymentMethods, useCreateExchange, useDebouncedValue } from '@/lib/hooks'
import { ExchangeApi } from '@/lib/api'
import CurrencyPicker from '@/components/shared/CurrencyPicker'
import type { PaymentMethod, CalcResult } from '@/lib/types'

export default function ExchangePage() {
  const { data: currencies = [] } = useCurrencies()
  const { data: paymentMethods = [] } = usePaymentMethods()
  const createExchange = useCreateExchange()

  const [from, setFrom] = useState('USD')
  const [to, setTo] = useState('EUR')
  const [amount, setAmount] = useState('500.00')
  const [methodId, setMethodId] = useState<number | null>(null)
  const [proofFile, setProofFile] = useState<File | null>(null)

  const debouncedAmount = useDebouncedValue(amount, 300)

  const { data: calc, isFetching: calcLoading } = useQuery<CalcResult>({
    queryKey: ['calc', from, to, debouncedAmount],
    queryFn: () => ExchangeApi.calculate({ from, to, amount: debouncedAmount }).then((r) => r.data.data ?? r.data),
    enabled: !!debouncedAmount && parseFloat(debouncedAmount) > 0,
  })

  useEffect(() => {
    if (paymentMethods.length && !methodId) setMethodId(paymentMethods[0].id)
  }, [paymentMethods, methodId])

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault()
    if (!methodId) return
    const fd = new FormData()
    fd.append('from_currency', from)
    fd.append('to_currency', to)
    fd.append('amount', amount)
    fd.append('payment_method_id', String(methodId))
    if (proofFile) fd.append('proof', proofFile)
    createExchange.mutate(fd)
  }

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Exchange</h1>
        <p className="text-sm text-muted mt-0.5">Convert between currencies at the live rate</p>
      </div>

      <div className="max-w-lg">
        <form onSubmit={handleSubmit} className="bg-white border border-paper2 rounded-lg p-6 space-y-5">
          <div className="grid grid-cols-[1fr_auto_1fr] gap-3 items-end">
            <div>
              <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">From</label>
              <CurrencyPicker currencies={currencies} value={from} onChange={setFrom} />
            </div>
            <button type="button" onClick={() => { setFrom(to); setTo(from) }}
              className="mb-0.5 p-2 rounded-md border border-paper2 hover:bg-paper transition-colors text-muted">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M7 16V4m0 0L3 8m4-4l4 4M17 8v12m0 0l4-4m-4 4l-4-4"/></svg>
            </button>
            <div>
              <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">To</label>
              <CurrencyPicker currencies={currencies} value={to} onChange={setTo} align="right" />
            </div>
          </div>

          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Amount</label>
            <input type="text" inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)}
              className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono outline-none focus:border-gold" />
          </div>

          {/* Rate preview */}
          <div className="bg-paper rounded-md p-4 space-y-2 text-sm">
            {calcLoading ? (
              <p className="text-muted text-xs">Calculating…</p>
            ) : calc ? (
              <>
                <div className="flex justify-between"><span className="text-muted">Rate</span><span className="font-mono">1 {from} = {calc.rate} {to}</span></div>
                <div className="flex justify-between"><span className="text-muted">Fee ({calc.fee_pct}%)</span><span className="font-mono text-brick">−{calc.fee} {from}</span></div>
                <div className="h-px bg-paper2" />
                <div className="flex justify-between font-semibold"><span>You receive</span><span className="font-mono text-emerald">{calc.you_receive} {to}</span></div>
              </>
            ) : (
              <p className="text-muted text-xs">Enter an amount to see the rate.</p>
            )}
          </div>

          {/* Payment method */}
          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Payment method</label>
            <select value={methodId ?? ''} onChange={(e) => setMethodId(Number(e.target.value))}
              className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold bg-white">
              {paymentMethods.map((m: PaymentMethod) => (
                <option key={m.id} value={m.id}>{m.name} ({m.currency})</option>
              ))}
            </select>
          </div>

          {/* Proof upload */}
          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Payment proof <span className="normal-case text-muted/70">(optional)</span></label>
            <label className="flex items-center gap-3 border border-dashed border-paper2 rounded-md p-3 cursor-pointer hover:border-gold transition-colors">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="1.8"><path d="M12 16V4M12 4l-4 4M12 4l4 4"/><path d="M4 16v3a2 2 0 002 2h12a2 2 0 002-2v-3"/></svg>
              <span className="text-sm text-muted">{proofFile ? proofFile.name : 'Upload screenshot or PDF'}</span>
              <input type="file" accept="image/*,.pdf" className="hidden" onChange={(e) => setProofFile(e.target.files?.[0] ?? null)} />
            </label>
          </div>

          <button type="submit" disabled={createExchange.isPending || !calc}
            className="w-full bg-emerald text-white font-semibold text-sm py-3 rounded-md hover:bg-emerald/90 transition-colors disabled:opacity-60">
            {createExchange.isPending ? 'Submitting…' : 'Submit exchange'}
          </button>
        </form>
      </div>
    </>
  )
}
