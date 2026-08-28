'use client'
import { useState, useEffect, useCallback } from 'react'
import { createPortal } from 'react-dom'
import { useWithdrawalCurrencies, useSubmitWithdrawal, useWithdrawalHistory } from '@/lib/hooks'
import { WithdrawalApi } from '@/lib/api'
import type { FeeCalculation, WithdrawPayload } from '@/lib/types'

type WithdrawCurrency = {
  id: number; code: string; name: string; symbol: string; type: string
  min_sell: string; max_sell: string; sell_fixed_charge: string; sell_percent_charge: string
  available_balance: string; has_wallet: boolean; wallet_frozen: boolean
}
type Withdrawal = {
  id: number; reference: string; amount: string; fee_amount: string; net_amount: string
  withdrawal_address: string; status: string
  currency?: { code: string; symbol: string }
  created_at: string; approved_at?: string; admin_notes?: string; transaction_hash?: string
}

function fmt(d?: string) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}

function StatusBadge({ status }: { status: string }) {
  const map: Record<string, string> = {
    pending: 'bg-gold/20 text-amber-700',
    approved: 'bg-blue-100 text-blue-700',
    processing: 'bg-purple-100 text-purple-700',
    completed: 'bg-emerald/20 text-emerald',
    rejected: 'bg-brick/20 text-brick',
  }
  return (
    <span className={`text-[11px] font-semibold px-2 py-0.5 rounded-full ${map[status] ?? 'bg-paper2 text-muted'}`}>
      {status.charAt(0).toUpperCase() + status.slice(1)}
    </span>
  )
}

export default function WithdrawalPage() {
  const { data: currencies, isLoading: loadingCurr } = useWithdrawalCurrencies()
  const { data: history, isLoading: loadingHist } = useWithdrawalHistory()
  const submit = useSubmitWithdrawal()

  const [selectedCurrency, setSelectedCurrency] = useState<WithdrawCurrency | null>(null)
  const [amount, setAmount] = useState('')
  const [address, setAddress] = useState('')
  const [details, setDetails] = useState<Record<string, string>>({})
  const [note, setNote] = useState('')
  const [feeCalc, setFeeCalc] = useState<FeeCalculation | null>(null)
  const [calcLoading, setCalcLoading] = useState(false)
  const [detailWithdraw, setDetailWithdraw] = useState<Withdrawal | null>(null)

  // Debounced fee calculation
  useEffect(() => {
    if (!selectedCurrency || !amount || isNaN(Number(amount)) || Number(amount) <= 0) {
      setFeeCalc(null); return
    }
    const t = setTimeout(async () => {
      setCalcLoading(true)
      try {
        const r = await WithdrawalApi.calculateFee({ currency_id: selectedCurrency.id, amount })
        setFeeCalc(r.data.calculation)
      } catch { setFeeCalc(null) }
      finally { setCalcLoading(false) }
    }, 600)
    return () => clearTimeout(t)
  }, [selectedCurrency?.id, amount])

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault()
    if (!selectedCurrency) return
    const payload: WithdrawPayload = {
      currency_id: selectedCurrency.id,
      amount,
      withdrawal_address: address,
      note: note || undefined,
      withdrawal_details: Object.keys(details).length ? details : undefined,
    }
    await submit.mutateAsync(payload)
    setAmount(''); setAddress(''); setDetails({}); setNote(''); setFeeCalc(null)
  }

  const currencies_list: WithdrawCurrency[] = Array.isArray(currencies) ? currencies : []
  const withdrawals: Withdrawal[] = Array.isArray(history) ? history : (history?.data ?? [])

  const isFiat = selectedCurrency?.type === 'fiat'
  const hasBalance = selectedCurrency
    ? parseFloat(selectedCurrency.available_balance) > 0 && !selectedCurrency.wallet_frozen
    : false

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Withdraw</h1>
        <p className="text-sm text-muted mt-0.5">Withdraw funds from your wallet — fees are deducted from the withdrawal amount</p>
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {/* ── Currency picker ── */}
        <div>
          <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-3">Select currency to withdraw</p>
          {loadingCurr ? (
            <div className="space-y-2">{Array.from({ length: 3 }).map((_, i) => (
              <div key={i} className="h-16 bg-paper2 rounded-lg animate-pulse" />
            ))}</div>
          ) : !currencies_list.length ? (
            <div className="bg-white border border-paper2 rounded-lg p-8 text-center">
              <p className="text-sm text-muted">No currencies available for withdrawal.</p>
              <p className="text-xs text-muted mt-1">Check back later or contact support.</p>
            </div>
          ) : currencies_list.map((c) => {
            const balance = parseFloat(c.available_balance)
            const canWithdraw = c.has_wallet && balance > 0 && !c.wallet_frozen
            return (
              <button key={c.id}
                onClick={() => { setSelectedCurrency(c); setAmount(''); setFeeCalc(null) }}
                className={`w-full flex items-center gap-4 p-4 rounded-lg border mb-2 text-left transition-colors
                  ${selectedCurrency?.id === c.id
                    ? 'border-gold bg-gold/5'
                    : canWithdraw
                      ? 'border-paper2 bg-white hover:border-gold/50'
                      : 'border-paper2 bg-paper opacity-60 cursor-default'
                  }`}>
                <div className="w-9 h-9 rounded-full bg-ink text-gold flex items-center justify-center font-display font-semibold text-xs shrink-0">
                  {c.code.slice(0, 2)}
                </div>
                <div className="flex-1 min-w-0">
                  <div className="flex items-center gap-2">
                    <p className="font-medium text-sm">{c.code}</p>
                    <span className="text-[10px] bg-paper2 text-muted px-1.5 py-0.5 rounded capitalize">{c.type}</span>
                    {c.wallet_frozen && (
                      <span className="text-[10px] bg-brick/10 text-brick px-1.5 py-0.5 rounded font-semibold">Frozen</span>
                    )}
                  </div>
                  <p className="text-xs text-muted truncate">{c.name}</p>
                </div>
                <div className="text-right shrink-0">
                  <p className="text-xs text-muted">Available</p>
                  <p className={`font-mono font-semibold text-sm ${canWithdraw ? 'text-emerald' : 'text-muted'}`}>
                    {balance.toFixed(4)}
                  </p>
                </div>
              </button>
            )
          })}
        </div>

        {/* ── Withdrawal form ── */}
        <div>
          {!selectedCurrency ? (
            <div className="bg-paper rounded-lg p-8 text-center border border-dashed border-paper2">
              <svg className="mx-auto mb-3 text-muted/50" width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5">
                <path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2z"/>
                <path d="M12 8v4M12 16h.01"/>
              </svg>
              <p className="text-sm text-muted">Select a currency to continue</p>
            </div>
          ) : !hasBalance ? (
            <div className="bg-white border border-paper2 rounded-lg p-8 text-center space-y-2">
              {selectedCurrency.wallet_frozen ? (
                <>
                  <svg className="mx-auto mb-2 text-brick" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                  <p className="text-sm font-medium text-brick">Wallet is frozen</p>
                  <p className="text-xs text-muted">This wallet has been frozen. Contact support.</p>
                </>
              ) : (
                <>
                  <svg className="mx-auto mb-2 text-muted/50" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7"><rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18"/></svg>
                  <p className="text-sm text-muted">No {selectedCurrency.code} balance</p>
                  <p className="text-xs text-muted">Fund your wallet first to withdraw {selectedCurrency.code}.</p>
                  <a href="/funding" className="inline-block mt-2 text-xs text-emerald hover:underline">Fund wallet →</a>
                </>
              )}
            </div>
          ) : (
            <form onSubmit={handleSubmit} className="bg-white border border-paper2 rounded-lg p-5 space-y-4">
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide mb-1 text-muted">
                  {isFiat ? 'Withdrawal Details' : 'Withdrawal Address'}
                </p>
              </div>

              {/* Address */}
              <div>
                <label className="text-xs font-medium text-muted uppercase tracking-wide">
                  {isFiat ? 'Account Number / IBAN' : `${selectedCurrency.code} Wallet Address`} <span className="text-brick">*</span>
                </label>
                <input type="text" required value={address} onChange={(e) => setAddress(e.target.value)}
                  placeholder={isFiat ? 'Your bank account number' : `Your ${selectedCurrency.code} address`}
                  className="w-full mt-1 border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold font-mono" />
              </div>

              {/* Extra bank details for fiat */}
              {isFiat && (
                <>
                  <div>
                    <label className="text-xs font-medium text-muted uppercase tracking-wide">Account Name</label>
                    <input type="text" value={details.account_name ?? ''} onChange={(e) => setDetails(p => ({ ...p, account_name: e.target.value }))}
                      placeholder="Full name on account"
                      className="w-full mt-1 border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
                  </div>
                  <div>
                    <label className="text-xs font-medium text-muted uppercase tracking-wide">Bank Name</label>
                    <input type="text" value={details.bank_name ?? ''} onChange={(e) => setDetails(p => ({ ...p, bank_name: e.target.value }))}
                      placeholder="Name of your bank"
                      className="w-full mt-1 border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
                  </div>
                </>
              )}

              {/* Amount */}
              <div>
                <label className="text-xs font-medium text-muted uppercase tracking-wide">
                  Amount <span className="text-brick">*</span>
                </label>
                <div className="relative mt-1">
                  <input type="number" step="any" required value={amount} onChange={(e) => setAmount(e.target.value)}
                    min={selectedCurrency.min_sell} max={Math.min(parseFloat(selectedCurrency.max_sell), parseFloat(selectedCurrency.available_balance)).toString()}
                    placeholder={`Min ${selectedCurrency.min_sell}`}
                    className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold pr-16" />
                  <span className="absolute right-3 top-1/2 -translate-y-1/2 text-xs font-mono font-semibold text-muted">
                    {selectedCurrency.code}
                  </span>
                </div>
                <div className="flex justify-between text-xs text-muted mt-1">
                  <span>Min: {selectedCurrency.min_sell} — Max: {selectedCurrency.max_sell}</span>
                  <button type="button" onClick={() => setAmount(selectedCurrency.available_balance)}
                    className="text-emerald hover:underline">Use max</button>
                </div>
              </div>

              {/* Fee breakdown */}
              <div className={`rounded-md border p-3 space-y-1.5 text-xs transition-all ${feeCalc ? 'bg-paper border-paper2' : 'bg-paper/50 border-dashed border-paper2'}`}>
                {calcLoading ? (
                  <p className="text-muted text-center">Calculating fee…</p>
                ) : feeCalc ? (
                  <>
                    <div className="flex justify-between"><span className="text-muted">Amount</span><span className="font-mono">{feeCalc.amount} {feeCalc.currency}</span></div>
                    <div className="flex justify-between"><span className="text-muted">Fixed fee</span><span className="font-mono text-brick">-{feeCalc.fixed_fee}</span></div>
                    <div className="flex justify-between"><span className="text-muted">% fee</span><span className="font-mono text-brick">-{feeCalc.percent_fee}</span></div>
                    <div className="flex justify-between border-t border-paper2 pt-1.5 font-semibold">
                      <span>You receive</span><span className="font-mono text-emerald">{feeCalc.net_amount} {feeCalc.currency}</span>
                    </div>
                  </>
                ) : (
                  <p className="text-muted text-center">Enter an amount to see fee breakdown</p>
                )}
              </div>

              <div>
                <label className="text-xs font-medium text-muted uppercase tracking-wide">Note</label>
                <textarea rows={2} value={note} onChange={(e) => setNote(e.target.value)}
                  placeholder="Optional note for admin"
                  className="w-full mt-1 border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold resize-none" />
              </div>

              <button type="submit" disabled={submit.isPending || !amount || !address || !feeCalc}
                className="w-full bg-brick text-white text-sm font-medium py-2.5 rounded-md hover:bg-brick/90 transition-colors disabled:opacity-60">
                {submit.isPending ? 'Submitting…' : `Withdraw ${selectedCurrency.code}`}
              </button>
            </form>
          )}
        </div>
      </div>

      {/* ── Withdrawal history ── */}
      <div className="bg-white border border-paper2 rounded-lg overflow-hidden mt-2">
        <div className="px-5 py-4 border-b border-paper2">
          <h2 className="font-display font-semibold">Withdrawal History</h2>
        </div>
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide bg-paper border-b border-paper2">
                <th className="font-medium px-5 py-2.5">Reference</th>
                <th className="font-medium px-5 py-2.5">Currency</th>
                <th className="font-medium px-5 py-2.5">Amount</th>
                <th className="font-medium px-5 py-2.5">Fee</th>
                <th className="font-medium px-5 py-2.5">You receive</th>
                <th className="font-medium px-5 py-2.5">Status</th>
                <th className="font-medium px-5 py-2.5">Date</th>
                <th className="font-medium px-5 py-2.5"></th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {loadingHist ? (
                <tr><td colSpan={8} className="px-5 py-8 text-center text-sm text-muted">Loading…</td></tr>
              ) : !withdrawals.length ? (
                <tr><td colSpan={8} className="px-5 py-8 text-center text-sm text-muted">No withdrawals yet.</td></tr>
              ) : withdrawals.map((w) => (
                <tr key={w.id} className="hover:bg-paper/50 transition-colors">
                  <td className="px-5 py-3 font-mono text-xs">{w.reference}</td>
                  <td className="px-5 py-3 font-mono font-semibold text-xs">{w.currency?.code ?? '—'}</td>
                  <td className="px-5 py-3 font-mono text-brick">-{parseFloat(w.amount).toLocaleString()}</td>
                  <td className="px-5 py-3 font-mono text-xs text-muted">{parseFloat(w.fee_amount).toLocaleString()}</td>
                  <td className="px-5 py-3 font-mono text-emerald font-medium">{parseFloat(w.net_amount).toLocaleString()}</td>
                  <td className="px-5 py-3"><StatusBadge status={w.status} /></td>
                  <td className="px-5 py-3 text-muted text-xs">{fmt(w.created_at)}</td>
                  <td className="px-5 py-3">
                    <button onClick={() => setDetailWithdraw(w)} className="text-xs text-emerald hover:underline">Details</button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>

      {/* ── Detail modal ── */}
      {detailWithdraw && createPortal(
        <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
          <div className="bg-white rounded-lg w-full max-w-md max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between px-5 py-4 border-b border-paper2">
              <h3 className="font-display font-semibold">Withdrawal {detailWithdraw.reference}</h3>
              <button onClick={() => setDetailWithdraw(null)} className="w-8 h-8 rounded-md hover:bg-paper flex items-center justify-center">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M18 6L6 18M6 6l12 12"/></svg>
              </button>
            </div>
            <div className="p-5 space-y-1">
              {[
                ['Reference', detailWithdraw.reference],
                ['Currency', detailWithdraw.currency?.code],
                ['Amount', `${detailWithdraw.amount} ${detailWithdraw.currency?.code ?? ''}`],
                ['Fee', `${detailWithdraw.fee_amount} ${detailWithdraw.currency?.code ?? ''}`],
                ['You receive', `${detailWithdraw.net_amount} ${detailWithdraw.currency?.code ?? ''}`],
                ['Status', detailWithdraw.status],
                ['To address', detailWithdraw.withdrawal_address],
                ['TX Hash', detailWithdraw.transaction_hash],
                ['Submitted', fmt(detailWithdraw.created_at)],
                ['Approved', fmt(detailWithdraw.approved_at)],
                ['Admin note', detailWithdraw.admin_notes],
              ].map(([label, value]) => value ? (
                <div key={label} className="flex gap-3 py-2 border-b border-paper2 last:border-0">
                  <span className="text-xs text-muted w-28 shrink-0">{label}</span>
                  <span className="text-xs font-mono break-all">{value}</span>
                </div>
              ) : null)}
            </div>
          </div>
        </div>,
        document.body
      )}
    </>
  )
}
