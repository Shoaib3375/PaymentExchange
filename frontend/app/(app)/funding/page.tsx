'use client'
import { useState, useEffect } from 'react'
import { createPortal } from 'react-dom'
import { useFundingCurrencies, useWalletAddresses, useSubmitDeposit, useDepositHistory } from '@/lib/hooks'
import StatusStamp from '@/components/shared/StatusStamp'
import { CardSkeleton } from '@/components/shared/Skeleton'

type FundingCurrency = {
  id: number; code: string; name: string; symbol: string; type: string
  min_buy: string; max_buy: string; image_path?: string; instruction?: string
}
type WalletAddress = {
  id: number; address: string; label?: string; extra_fields?: Record<string, string>; qr_code?: string
}
type Deposit = {
  id: number; reference: string; amount: string; status: string
  currency?: { code: string; symbol: string }
  wallet_address?: { address: string }
  created_at: string; confirmed_at?: string; admin_notes?: string; transaction_hash?: string
}

function fmt(d?: string) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}

function StatusBadge({ status }: { status: string }) {
  const map: Record<string, string> = {
    pending: 'bg-gold/20 text-amber-700',
    confirmed: 'bg-emerald/20 text-emerald',
    rejected: 'bg-brick/20 text-brick',
  }
  return (
    <span className={`text-[11px] font-semibold px-2 py-0.5 rounded-full ${map[status] ?? 'bg-paper2 text-muted'}`}>
      {status.charAt(0).toUpperCase() + status.slice(1)}
    </span>
  )
}

export default function FundingPage() {
  const { data: currencies, isLoading: loadingCurr } = useFundingCurrencies()
  const { data: history, isLoading: loadingHist } = useDepositHistory()
  const submit = useSubmitDeposit()

  const [selectedCurrency, setSelectedCurrency] = useState<FundingCurrency | null>(null)
  const [step, setStep] = useState<'pick' | 'address' | 'confirm'>('pick')
  const [selectedAddress, setSelectedAddress] = useState<WalletAddress | null>(null)
  const [amount, setAmount] = useState('')
  const [txHash, setTxHash] = useState('')
  const [note, setNote] = useState('')
  const [proofFile, setProofFile] = useState<File | null>(null)
  const [detailDeposit, setDetailDeposit] = useState<Deposit | null>(null)
  const [copiedId, setCopiedId] = useState<number | null>(null)

  const { data: addressData, isLoading: loadingAddr } = useWalletAddresses(selectedCurrency?.id ?? null)
  const addresses: WalletAddress[] = addressData?.addresses ?? []
  const currencyInfo = addressData?.currency

  function copyAddress(addr: WalletAddress) {
    navigator.clipboard.writeText(addr.address)
    setCopiedId(addr.id)
    setTimeout(() => setCopiedId(null), 2000)
  }

  function reset() {
    setSelectedCurrency(null); setStep('pick'); setSelectedAddress(null)
    setAmount(''); setTxHash(''); setNote(''); setProofFile(null)
  }

  async function handleSubmit(e: React.FormEvent) {
    e.preventDefault()
    if (!selectedCurrency || !selectedAddress) return
    const fd = new FormData()
    fd.append('currency_id', String(selectedCurrency.id))
    fd.append('wallet_address_id', String(selectedAddress.id))
    fd.append('amount', amount)
    if (txHash) fd.append('transaction_hash', txHash)
    if (note) fd.append('note', note)
    if (proofFile) fd.append('proof_document', proofFile)
    await submit.mutateAsync(fd)
    reset()
  }

  const deposits: Deposit[] = Array.isArray(history) ? history : (history?.data ?? [])

  return (
    <>
      <div className="flex items-center justify-between">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Fund Wallet</h1>
          <p className="text-sm text-muted mt-0.5">Add funds to your wallet by selecting a currency and sending to our address</p>
        </div>
      </div>

      {/* ── Step indicator ── */}
      {step !== 'pick' && (
        <div className="flex items-center gap-2 text-xs text-muted">
          <button onClick={reset} className="hover:text-ink transition-colors">Currencies</button>
          <span>/</span>
          <span className={step === 'address' ? 'text-ink font-medium' : 'text-muted'}>
            {selectedCurrency?.code} Address
          </span>
          {step === 'confirm' && <><span>/</span><span className="text-ink font-medium">Submit Request</span></>}
        </div>
      )}

      {/* ── Step 1: Pick currency ── */}
      {step === 'pick' && (
        <div>
          <p className="text-xs text-muted uppercase tracking-wide mb-3">Available currencies</p>
          {loadingCurr ? (
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
              {Array.from({ length: 6 }).map((_, i) => <CardSkeleton key={i} />)}
            </div>
          ) : !currencies?.length ? (
            <p className="text-sm text-muted py-8">No currencies available for deposit.</p>
          ) : (
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
              {currencies.map((c: FundingCurrency) => (
                <button key={c.id} onClick={() => { setSelectedCurrency(c); setStep('address') }}
                  className="bg-white border border-paper2 rounded-lg p-5 text-left hover:border-gold transition-colors group">
                  <div className="flex items-center gap-3 mb-3">
                    <div className="w-10 h-10 rounded-full bg-ink text-gold flex items-center justify-center font-display font-semibold text-sm">
                      {c.code.slice(0, 2)}
                    </div>
                    <div>
                      <p className="font-medium text-sm">{c.name}</p>
                      <p className="text-xs text-muted">{c.code}</p>
                    </div>
                    <span className="ml-auto text-[10px] bg-paper2 text-muted px-2 py-0.5 rounded-full capitalize">{c.type}</span>
                  </div>
                  <div className="flex justify-between text-xs text-muted">
                    <span>Min: <span className="text-ink font-mono">{c.min_buy}</span></span>
                    <span>Max: <span className="text-ink font-mono">{c.max_buy}</span></span>
                  </div>
                  <p className="text-xs text-emerald mt-3 group-hover:underline">Deposit {c.code} →</p>
                </button>
              ))}
            </div>
          )}
        </div>
      )}

      {/* ── Step 2: Show addresses ── */}
      {step === 'address' && selectedCurrency && (
        <div className="max-w-2xl space-y-4">
          {loadingAddr ? (
            <div className="space-y-3">{Array.from({ length: 2 }).map((_, i) => <CardSkeleton key={i} />)}</div>
          ) : !addresses.length ? (
            <div className="bg-white border border-paper2 rounded-lg p-8 text-center">
              <p className="text-sm text-muted">No active deposit addresses for {selectedCurrency.code}.</p>
              <p className="text-xs text-muted mt-1">Please contact support.</p>
            </div>
          ) : (
            <>
              <div className="bg-amber-50 border border-amber-200 rounded-lg p-4">
                <p className="text-xs font-semibold text-amber-800 mb-1">Before sending</p>
                <ul className="text-xs text-amber-700 space-y-1 list-disc list-inside">
                  <li>Send only <strong>{selectedCurrency.code}</strong> to these addresses</li>
                  <li>Min deposit: <strong>{currencyInfo?.min_buy ?? selectedCurrency.min_buy} {selectedCurrency.code}</strong></li>
                  <li>Max deposit: <strong>{currencyInfo?.max_buy ?? selectedCurrency.max_buy} {selectedCurrency.code}</strong></li>
                  {currencyInfo?.instruction && <li>{currencyInfo.instruction}</li>}
                </ul>
              </div>

              {addresses.map((addr) => (
                <div key={addr.id} className="bg-white border border-paper2 rounded-lg p-5">
                  {addr.label && <p className="text-xs font-semibold text-muted uppercase tracking-wide mb-2">{addr.label}</p>}
                  <div className="flex items-center gap-2 bg-paper rounded-md px-3 py-2.5 mb-3">
                    <code className="flex-1 text-xs font-mono break-all">{addr.address}</code>
                    <button onClick={() => copyAddress(addr)}
                      className="shrink-0 text-xs font-medium text-emerald hover:text-emerald/80 transition-colors">
                      {copiedId === addr.id ? 'Copied!' : 'Copy'}
                    </button>
                  </div>
                  {addr.extra_fields && Object.keys(addr.extra_fields).length > 0 && (
                    <div className="space-y-1 mb-3">
                      {Object.entries(addr.extra_fields).map(([k, v]) => (
                        <div key={k} className="flex items-center gap-2 text-xs">
                          <span className="text-muted capitalize w-16 shrink-0">{k}:</span>
                          <code className="font-mono">{v}</code>
                        </div>
                      ))}
                    </div>
                  )}
                  {addr.qr_code && (
                    <img src={addr.qr_code} alt="QR code" className="w-32 h-32 rounded-md border border-paper2" />
                  )}
                  <button onClick={() => { setSelectedAddress(addr); setStep('confirm') }}
                    className="mt-4 w-full bg-emerald text-white text-sm font-medium py-2.5 rounded-md hover:bg-emerald/90 transition-colors">
                    I've sent to this address — submit deposit
                  </button>
                </div>
              ))}
            </>
          )}
        </div>
      )}

      {/* ── Step 3: Submit deposit form ── */}
      {step === 'confirm' && selectedCurrency && selectedAddress && (
        <form onSubmit={handleSubmit} className="max-w-lg space-y-4 bg-white border border-paper2 rounded-lg p-6">
          <div>
            <p className="text-xs font-semibold uppercase tracking-wide text-muted mb-1">Sending to address</p>
            <code className="text-xs font-mono bg-paper rounded px-2 py-1 block break-all">{selectedAddress.address}</code>
          </div>

          <div>
            <label className="text-xs font-medium text-muted uppercase tracking-wide">Amount <span className="text-brick">*</span></label>
            <div className="relative mt-1">
              <input type="number" step="any" required value={amount} onChange={(e) => setAmount(e.target.value)}
                min={currencyInfo?.min_buy ?? selectedCurrency.min_buy}
                max={currencyInfo?.max_buy ?? selectedCurrency.max_buy}
                placeholder={`Min ${currencyInfo?.min_buy ?? selectedCurrency.min_buy}`}
                className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold pr-16" />
              <span className="absolute right-3 top-1/2 -translate-y-1/2 text-xs font-mono font-semibold text-muted">
                {selectedCurrency.code}
              </span>
            </div>
          </div>

          <div>
            <label className="text-xs font-medium text-muted uppercase tracking-wide">Transaction Hash / ID</label>
            <input type="text" value={txHash} onChange={(e) => setTxHash(e.target.value)}
              placeholder="Optional but speeds up confirmation"
              className="w-full mt-1 border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold font-mono" />
          </div>

          <div>
            <label className="text-xs font-medium text-muted uppercase tracking-wide">Payment Proof (screenshot/PDF)</label>
            <input type="file" accept="image/*,.pdf" onChange={(e) => setProofFile(e.target.files?.[0] ?? null)}
              className="w-full mt-1 border border-paper2 rounded-md px-3 py-2 text-sm file:mr-3 file:text-xs file:font-medium file:bg-paper file:border-0 file:py-1 file:px-2 file:rounded" />
          </div>

          <div>
            <label className="text-xs font-medium text-muted uppercase tracking-wide">Note</label>
            <textarea rows={2} value={note} onChange={(e) => setNote(e.target.value)}
              placeholder="Optional note for admin"
              className="w-full mt-1 border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold resize-none" />
          </div>

          <div className="flex gap-3 pt-2">
            <button type="button" onClick={() => setStep('address')}
              className="flex-1 border border-paper2 text-sm font-medium py-2.5 rounded-md hover:bg-paper transition-colors">
              Back
            </button>
            <button type="submit" disabled={submit.isPending || !amount}
              className="flex-1 bg-emerald text-white text-sm font-medium py-2.5 rounded-md hover:bg-emerald/90 transition-colors disabled:opacity-60">
              {submit.isPending ? 'Submitting…' : 'Submit Deposit Request'}
            </button>
          </div>
        </form>
      )}

      {/* ── Deposit history ── */}
      <div className="bg-white border border-paper2 rounded-lg overflow-hidden mt-6">
        <div className="px-5 py-4 border-b border-paper2 flex items-center justify-between">
          <h2 className="font-display font-semibold">Deposit History</h2>
        </div>
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide bg-paper border-b border-paper2">
                <th className="font-medium px-5 py-2.5">Reference</th>
                <th className="font-medium px-5 py-2.5">Currency</th>
                <th className="font-medium px-5 py-2.5">Amount</th>
                <th className="font-medium px-5 py-2.5">Status</th>
                <th className="font-medium px-5 py-2.5">Date</th>
                <th className="font-medium px-5 py-2.5"></th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {loadingHist ? (
                <tr><td colSpan={6} className="px-5 py-8 text-center text-sm text-muted">Loading…</td></tr>
              ) : !deposits.length ? (
                <tr><td colSpan={6} className="px-5 py-8 text-center text-sm text-muted">No deposits yet.</td></tr>
              ) : deposits.map((d) => (
                <tr key={d.id} className="hover:bg-paper/50 transition-colors">
                  <td className="px-5 py-3 font-mono text-xs">{d.reference}</td>
                  <td className="px-5 py-3 font-mono font-semibold text-xs">{d.currency?.code ?? '—'}</td>
                  <td className="px-5 py-3 font-mono text-emerald font-medium">+{parseFloat(d.amount).toLocaleString()}</td>
                  <td className="px-5 py-3"><StatusBadge status={d.status} /></td>
                  <td className="px-5 py-3 text-muted text-xs">{fmt(d.created_at)}</td>
                  <td className="px-5 py-3">
                    <button onClick={() => setDetailDeposit(d)}
                      className="text-xs text-emerald hover:underline">Details</button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>

      {/* ── Detail modal ── */}
      {detailDeposit && createPortal(
        <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
          <div className="bg-white rounded-lg w-full max-w-md max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between px-5 py-4 border-b border-paper2">
              <h3 className="font-display font-semibold">Deposit {detailDeposit.reference}</h3>
              <button onClick={() => setDetailDeposit(null)} className="w-8 h-8 rounded-md hover:bg-paper flex items-center justify-center">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M18 6L6 18M6 6l12 12"/></svg>
              </button>
            </div>
            <div className="p-5 space-y-3">
              {[
                ['Reference', detailDeposit.reference],
                ['Currency', detailDeposit.currency?.code],
                ['Amount', `${detailDeposit.amount} ${detailDeposit.currency?.code ?? ''}`],
                ['Status', detailDeposit.status],
                ['Address', detailDeposit.wallet_address?.address],
                ['TX Hash', detailDeposit.transaction_hash],
                ['Submitted', fmt(detailDeposit.created_at)],
                ['Confirmed', fmt(detailDeposit.confirmed_at)],
                ['Admin note', detailDeposit.admin_notes],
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
