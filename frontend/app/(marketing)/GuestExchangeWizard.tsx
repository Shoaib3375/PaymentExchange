'use client'
import { useState, useRef, useEffect } from 'react'
import { useMutation } from '@tanstack/react-query'
import { toast } from 'sonner'
import { GuestExchangeApi, ExchangeApi } from '@/lib/api'
import type { Currency } from '@/lib/types'
import CurrencyPicker from '@/components/shared/CurrencyPicker'

interface Props { currencies: Currency[] }

const FALLBACK_CURRENCIES: Currency[] = [
  { id: 1, code: 'USD', name: 'US Dollar', symbol: '$', type: 'fiat', rate_to_base: 1, reserve: 0, gateway: 'Manual', available_for_sell: true, available_for_buy: true, show_rate: true, auto_rate_update: false, percent_decrease_for_buy: 0, percent_increase_for_sell: 0, add_automatic_rate: 0, decimal_places: 2, min_buy: 10, max_buy: 50000, buy_fixed_charge: 0, buy_percent_charge: 1.5, min_sell: 10, max_sell: 50000, sell_fixed_charge: 0, sell_percent_charge: 1.2, status: 'active' },
  { id: 2, code: 'EUR', name: 'Euro', symbol: '€', type: 'fiat', rate_to_base: 0.9241, reserve: 0, gateway: 'Manual', available_for_sell: true, available_for_buy: true, show_rate: true, auto_rate_update: false, percent_decrease_for_buy: 0, percent_increase_for_sell: 0, add_automatic_rate: 0, decimal_places: 2, min_buy: 10, max_buy: 40000, buy_fixed_charge: 0, buy_percent_charge: 1.5, min_sell: 10, max_sell: 40000, sell_fixed_charge: 0, sell_percent_charge: 1.2, status: 'active' },
  { id: 3, code: 'GBP', name: 'British Pound', symbol: '£', type: 'fiat', rate_to_base: 0.7871, reserve: 0, gateway: 'Manual', available_for_sell: true, available_for_buy: true, show_rate: true, auto_rate_update: false, percent_decrease_for_buy: 0, percent_increase_for_sell: 0, add_automatic_rate: 0, decimal_places: 2, min_buy: 10, max_buy: 30000, buy_fixed_charge: 0, buy_percent_charge: 1.6, min_sell: 10, max_sell: 30000, sell_fixed_charge: 0, sell_percent_charge: 1.3, status: 'active' },
  { id: 4, code: 'JPY', name: 'Japanese Yen', symbol: '¥', type: 'fiat', rate_to_base: 157.42, reserve: 0, gateway: 'Manual', available_for_sell: true, available_for_buy: true, show_rate: true, auto_rate_update: false, percent_decrease_for_buy: 0, percent_increase_for_sell: 0, add_automatic_rate: 0, decimal_places: 2, min_buy: 1000, max_buy: 4000000, buy_fixed_charge: 0, buy_percent_charge: 1.4, min_sell: 1000, max_sell: 4000000, sell_fixed_charge: 0, sell_percent_charge: 1.1, status: 'active' },
  { id: 5, code: 'AED', name: 'UAE Dirham', symbol: 'A', type: 'fiat', rate_to_base: 3.6725, reserve: 0, gateway: 'Manual', available_for_sell: true, available_for_buy: true, show_rate: true, auto_rate_update: false, percent_decrease_for_buy: 0, percent_increase_for_sell: 0, add_automatic_rate: 0, decimal_places: 2, min_buy: 10, max_buy: 50000, buy_fixed_charge: 0, buy_percent_charge: 1.5, min_sell: 10, max_sell: 50000, sell_fixed_charge: 0, sell_percent_charge: 1.2, status: 'active' },
  { id: 6, code: 'BTC', name: 'Bitcoin', symbol: '₿', type: 'crypto', rate_to_base: 0.0000156, reserve: 0, gateway: 'Manual', available_for_sell: true, available_for_buy: true, show_rate: true, auto_rate_update: false, percent_decrease_for_buy: 0, percent_increase_for_sell: 0, add_automatic_rate: 0, decimal_places: 8, min_buy: 10, max_buy: 20000, buy_fixed_charge: 0, buy_percent_charge: 1.8, min_sell: 10, max_sell: 20000, sell_fixed_charge: 0, sell_percent_charge: 1.5, status: 'active' },
  { id: 7, code: 'ETH', name: 'Ethereum', symbol: 'Ξ', type: 'crypto', rate_to_base: 0.00029, reserve: 0, gateway: 'Manual', available_for_sell: true, available_for_buy: true, show_rate: true, auto_rate_update: false, percent_decrease_for_buy: 0, percent_increase_for_sell: 0, add_automatic_rate: 0, decimal_places: 8, min_buy: 10, max_buy: 20000, buy_fixed_charge: 0, buy_percent_charge: 1.8, min_sell: 10, max_sell: 20000, sell_fixed_charge: 0, sell_percent_charge: 1.5, status: 'active' },
  { id: 8, code: 'USDT', name: 'Tether', symbol: 'T', type: 'stablecoin', rate_to_base: 1, reserve: 0, gateway: 'Manual', available_for_sell: true, available_for_buy: true, show_rate: true, auto_rate_update: false, percent_decrease_for_buy: 0, percent_increase_for_sell: 0, add_automatic_rate: 0, decimal_places: 2, min_buy: 10, max_buy: 50000, buy_fixed_charge: 0, buy_percent_charge: 1.2, min_sell: 10, max_sell: 50000, sell_fixed_charge: 0, sell_percent_charge: 1.0, status: 'active' },
]

type Step = 1 | 2 | 3 | 4 | 5 | 'done'

interface CalcResult {
  rate: string
  fee: string
  receive_amount: string
  fee_percent: string
}

export default function GuestExchangeWizard({ currencies }: Props) {
  const safeCurrencies = Array.isArray(currencies) ? currencies : []
  const allCurrs = safeCurrencies.filter((c) => c.code !== 'BDT' && c.status === 'active').length
    ? safeCurrencies.filter((c) => c.code !== 'BDT' && c.status === 'active')
    : FALLBACK_CURRENCIES

  const [step, setStep] = useState<Step>(1)
  const [give, setGive] = useState<string | null>(null)
  const [receive, setReceive] = useState<string | null>(null)
  const [amount, setAmount] = useState('')
  const [calc, setCalc] = useState<CalcResult | null>(null)
  const [calcLoading, setCalcLoading] = useState(false)
  const [calcError, setCalcError] = useState<string | null>(null)
  const [receivingAccount, setReceivingAccount] = useState('')
  const [holderName, setHolderName] = useState('')
  const [fullName, setFullName] = useState('')
  const [idNumber, setIdNumber] = useState('')
  const [idFile, setIdFile] = useState<File | null>(null)
  const [proofFile, setProofFile] = useState<File | null>(null)
  const [email, setEmail] = useState('')
  const [wantsAccount, setWantsAccount] = useState(false)
  const [reference, setReference] = useState('')
  const idRef = useRef<HTMLInputElement>(null)
  const proofRef = useRef<HTMLInputElement>(null)
  const calcTimer = useRef<ReturnType<typeof setTimeout> | null>(null)
  const allCurrsRef = useRef(allCurrs)
  allCurrsRef.current = allCurrs

  const isBdt = give === 'BDT' || receive === 'BDT'
  const giveCurrency = allCurrs.find((c) => c.code === give)
  const receiveCurrency = allCurrs.find((c) => c.code === receive)

  useEffect(() => {
    if (calcTimer.current) clearTimeout(calcTimer.current)

    // Only calculate when both currencies are selected, amount is valid, and no BDT
    if (!give || !receive || isBdt) {
      setCalc(null)
      setCalcError(null)
      return
    }
    const amtNum = parseFloat(amount)
    if (!amount || isNaN(amtNum) || amtNum <= 0) {
      setCalc(null)
      setCalcError(null)
      return
    }

    calcTimer.current = setTimeout(async () => {
      const fromCurr = allCurrsRef.current.find((c) => c.code === give)
      const toCurr = allCurrsRef.current.find((c) => c.code === receive)
      if (!fromCurr || !toCurr) return
      setCalcLoading(true)
      setCalcError(null)
      try {
        const res = await ExchangeApi.calculate({
          type: 'buy',
          from_currency_id: fromCurr.id,
          to_currency_id: toCurr.id,
          amount,
        })
        setCalc(res.data)
      } catch (e: any) {
        setCalcError(e?.response?.data?.message ?? 'Rate unavailable')
        setCalc(null)
      } finally {
        setCalcLoading(false)
      }
    }, 600)

    return () => { if (calcTimer.current) clearTimeout(calcTimer.current) }
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [give, receive, amount])

  const receiveDecimals = receiveCurrency?.decimal_places ?? 2

  const submit = useMutation({
    mutationFn: () => {
      const fd = new FormData()
      fd.append('give_currency_id', String(giveCurrency?.id ?? ''))
      fd.append('receive_currency_id', String(receiveCurrency?.id ?? ''))
      fd.append('amount', amount)
      fd.append('receiving_address', receivingAccount)
      fd.append('receiving_account_name', holderName)
      fd.append('full_name', fullName)
      fd.append('national_id_number', idNumber)
      fd.append('email', email)
      fd.append('wants_account', wantsAccount ? '1' : '0')
      if (idFile) fd.append('id_document', idFile)
      if (proofFile) fd.append('payment_proof', proofFile)
      return GuestExchangeApi.create(fd)
    },
    onSuccess: (res) => {
      setReference(res.data?.data?.reference ?? 'AGIO-GUEST-XXXX')
      setStep('done')
    },
    onError: () => toast.error('Submission failed. Please try again.'),
  })

  const Dot = ({ n }: { n: number }) => {
    const cur = step === 'done' ? 6 : (step as number)
    return (
      <span className={`w-6 h-6 rounded-full flex items-center justify-center font-mono text-[11px] shrink-0 ${n < cur ? 'bg-emerald text-white' : n === cur ? 'bg-gold text-ink' : 'bg-ink2 text-paper/50'}`}>{n}</span>
    )
  }
  const Line = ({ n }: { n: number }) => {
    const cur = step === 'done' ? 6 : (step as number)
    return <span className={`flex-1 h-px ${n < cur ? 'bg-emerald' : 'bg-ink2'}`} />
  }

  return (
    <div className="bg-ink rounded-xl p-6 shadow-[0_20px_60px_-20px_rgba(18,33,43,0.5)]">
      <div className="flex items-center justify-between mb-5">
        <div>
          <p className="text-paper/50 text-xs tracking-[0.1em] uppercase">Exchange without an account</p>
          <p className="text-paper text-sm font-medium mt-0.5">Verify by document instead of login</p>
        </div>
        {step !== 'done' && <span className="stamp text-gold shrink-0">Step {step} / 5</span>}
      </div>

      {step !== 'done' && (
        <div className="flex items-center mb-6">
          {[1,2,3,4,5].map((n, i) => (
            <span key={n} className="contents">
              <Dot n={n} />
              {i < 4 && <Line n={n} />}
            </span>
          ))}
        </div>
      )}

      {/* STEP 1 */}
      {step === 1 && (
        <div>
              <div className="grid grid-cols-[1fr_auto_1fr] gap-2 items-end">
            <CurrencyPicker currencies={allCurrs} value={give ?? ''} onChange={setGive} label="You send" />
            <span className="mb-2.5 text-paper/30">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
            </span>
            <CurrencyPicker currencies={allCurrs} value={receive ?? ''} onChange={setReceive} label="You receive" align="right" />
          </div>

          <div className="grid grid-cols-2 gap-2 mt-3">
            <div>
              <label className="text-paper/50 text-[11px] uppercase tracking-wide block mb-1.5">Amount to send</label>
              <input
                type="text" inputMode="decimal" value={amount}
                onChange={(e) => setAmount(e.target.value)}
                placeholder="0.00"
                disabled={!give}
                className="w-full bg-ink2 rounded-md px-3 py-2.5 text-sm font-mono text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30 disabled:opacity-40"
              />
            </div>
            <div>
              <label className="text-paper/50 text-[11px] uppercase tracking-wide block mb-1.5">You&apos;ll receive</label>
              <input
                type="text" readOnly
                value={calcLoading ? '…' : calc ? Number(calc.receive_amount).toFixed(receiveDecimals) : ''}
                placeholder={!give || !receive ? '—' : '0.00'}
                className="w-full bg-ink2/60 rounded-md px-3 py-2.5 text-sm font-mono text-gold outline-none cursor-default placeholder:text-paper/30"
              />
            </div>
          </div>

          {/* Rate / fee note */}
          <div className="mt-1.5 min-h-[1.25rem]">
            {calcLoading && <p className="text-paper/40 text-[11px] font-mono">Calculating…</p>}
            {!calcLoading && calcError && <p className="text-brick text-[11px] font-mono">{calcError}</p>}
            {!calcLoading && !calcError && calc && (
              <p className="text-paper/40 text-[11px] font-mono">
                1 {give} ≈ {Number(calc.rate).toFixed(6)} {receive} · fee {calc.fee} {give} ({calc.fee_percent}%)
              </p>
            )}
            {!calcLoading && !calcError && !calc && !isBdt && give && receive && amount && (
              <p className="text-paper/40 text-[11px] font-mono">Enter a valid amount to see the rate</p>
            )}
            {!calcLoading && !calcError && !calc && (!give || !receive) && (
              <p className="text-paper/40 text-[11px] font-mono">Select both currencies to continue</p>
            )}
          </div>

          {isBdt && (
            <div className="mt-3 bg-brick/15 border border-brick/40 rounded-md p-3 text-xs text-paper/80 leading-relaxed">
              BDT exchanges require a verified AGIO account under local regulations.{' '}
              <a href="/auth" className="text-gold underline">Log in or open an account</a> to continue with BDT.
            </div>
          )}

          <button
            disabled={!give || !receive || isBdt || calcLoading || !!calcError || !calc}
            onClick={() => setStep(2)}
            className="w-full mt-4 bg-gold text-ink font-semibold text-sm py-3 rounded-md hover:bg-goldDark hover:text-white transition-colors disabled:opacity-40 disabled:cursor-not-allowed"
          >
            Continue
          </button>
        </div>
      )}

      {/* STEP 2 */}
      {step === 2 && (
        <div>
          <p className="text-paper text-sm font-medium mb-1">Where should we send your <span className="text-gold">{receive}</span>?</p>
          <p className="text-paper/50 text-xs mb-4">Bank account, card, or wallet address.</p>
          <div className="space-y-3">
            <div>
              <label className="text-paper/50 text-[11px] uppercase tracking-wide block mb-1.5">Receiving account / address</label>
              <input type="text" value={receivingAccount} onChange={(e) => setReceivingAccount(e.target.value)}
                placeholder="IBAN, account number, or wallet address"
                className="w-full bg-ink2 rounded-md px-3 py-2.5 text-sm font-mono text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30" />
            </div>
            <div>
              <label className="text-paper/50 text-[11px] uppercase tracking-wide block mb-1.5">Account holder name</label>
              <input type="text" value={holderName} onChange={(e) => setHolderName(e.target.value)}
                placeholder="As it appears on the account"
                className="w-full bg-ink2 rounded-md px-3 py-2.5 text-sm text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30" />
            </div>
          </div>
          <div className="flex gap-2 mt-5">
            <button onClick={() => setStep(1)} className="border border-paper/20 text-paper/80 text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors">Back</button>
            <button
              disabled={!receivingAccount.trim() || !holderName.trim()}
              onClick={() => setStep(3)}
              className="flex-1 bg-gold text-ink font-semibold text-sm py-2.5 rounded-md hover:bg-goldDark hover:text-white transition-colors disabled:opacity-40 disabled:cursor-not-allowed"
            >Continue</button>
          </div>
        </div>
      )}

      {/* STEP 3 */}
      {step === 3 && (
        <div>
          <p className="text-paper text-sm font-medium mb-1">A few details in place of a login</p>
          <p className="text-paper/50 text-xs mb-4">Used only to verify this transfer.</p>
          <div className="space-y-3">
            <input type="text" value={fullName} onChange={(e) => setFullName(e.target.value)} placeholder="Full name"
              className="w-full bg-ink2 rounded-md px-3 py-2.5 text-sm text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30" />
            <input type="text" value={idNumber} onChange={(e) => setIdNumber(e.target.value)} placeholder="National ID / Passport number"
              className="w-full bg-ink2 rounded-md px-3 py-2.5 text-sm font-mono text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30" />
            <input ref={idRef} type="file" accept="image/*,.pdf" className="hidden" onChange={(e) => setIdFile(e.target.files?.[0] ?? null)} />
            <button type="button" onClick={() => idRef.current?.click()}
              className="w-full border-2 border-dashed border-ink2 rounded-md p-4 text-center hover:border-gold transition-colors">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="rgba(242,244,239,0.5)" strokeWidth="1.6" className="mx-auto mb-1.5"><path d="M12 16V4M12 4l-4 4M12 4l4 4"/><path d="M4 16v3a2 2 0 002 2h12a2 2 0 002-2v-3"/></svg>
              <p className="text-xs text-paper/70">{idFile ? idFile.name : 'Upload a photo of your ID'}</p>
            </button>
          </div>
          <div className="flex gap-2 mt-5">
            <button onClick={() => setStep(2)} className="border border-paper/20 text-paper/80 text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors">Back</button>
            <button
              disabled={!fullName.trim() || !idNumber.trim() || !idFile}
              onClick={() => setStep(4)}
              className="flex-1 bg-gold text-ink font-semibold text-sm py-2.5 rounded-md hover:bg-goldDark hover:text-white transition-colors disabled:opacity-40 disabled:cursor-not-allowed"
            >Continue</button>
          </div>
        </div>
      )}

      {/* STEP 4 */}
      {step === 4 && (
        <div>
          <p className="text-paper text-sm font-medium mb-1">Send <span className="text-gold">{amount} {give}</span> to</p>
          <div className="bg-ink2 rounded-md p-3 mb-3 flex items-center justify-between">
            <div>
              <p className="text-paper/40 text-[10px] uppercase tracking-wide">AGIO wallet / account</p>
              <p className="text-sm font-mono text-paper">0021 4487 902</p>
            </div>
            <button onClick={() => navigator.clipboard.writeText('0021 4487 902')}
              className="text-[11px] font-medium border border-paper/20 text-paper/80 px-2.5 py-1 rounded hover:bg-ink transition-colors">Copy</button>
          </div>
          {calc && (
            <div className="bg-ink2/50 rounded-md p-3 mb-3 space-y-1 text-xs font-mono">
              <div className="flex justify-between text-paper/60">
                <span>Rate</span>
                <span>1 {give} = {Number(calc.rate).toFixed(6)} {receive}</span>
              </div>
              <div className="flex justify-between text-paper/60">
                <span>Fee ({calc.fee_percent}%)</span>
                <span>{calc.fee} {give}</span>
              </div>
              <div className="flex justify-between text-paper font-semibold border-t border-ink2 pt-1 mt-1">
                <span>You receive</span>
                <span className="text-gold">{Number(calc.receive_amount).toFixed(receiveDecimals)} {receive}</span>
              </div>
            </div>
          )}
          <p className="text-paper/50 text-xs mb-3">Include reference <span className="font-mono text-gold">AGIO-GUEST-XXXX</span> in the memo, then upload proof below.</p>
          <input ref={proofRef} type="file" accept="image/*,.pdf" className="hidden" onChange={(e) => setProofFile(e.target.files?.[0] ?? null)} />
          <button type="button" onClick={() => proofRef.current?.click()}
            className="w-full border-2 border-dashed border-ink2 rounded-md p-4 text-center hover:border-gold transition-colors mb-3">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="rgba(242,244,239,0.5)" strokeWidth="1.6" className="mx-auto mb-1.5"><path d="M12 16V4M12 4l-4 4M12 4l4 4"/><path d="M4 16v3a2 2 0 002 2h12a2 2 0 002-2v-3"/></svg>
            <p className="text-xs text-paper/70">{proofFile ? proofFile.name : 'Upload payment screenshot or PDF'}</p>
          </button>
          <div className="flex gap-2">
            <button onClick={() => setStep(3)} className="border border-paper/20 text-paper/80 text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors">Back</button>
            <button onClick={() => setStep(5)} className="flex-1 bg-gold text-ink font-semibold text-sm py-2.5 rounded-md hover:bg-goldDark hover:text-white transition-colors">Continue</button>
          </div>
        </div>
      )}

      {/* STEP 5 */}
      {step === 5 && (
        <div>
          <p className="text-paper text-sm font-medium mb-1">Last step</p>
          <p className="text-paper/50 text-xs mb-4">We&apos;ll email you once your transfer is verified.</p>
          <input type="email" value={email} onChange={(e) => setEmail(e.target.value)} placeholder="Email address"
            className="w-full bg-ink2 rounded-md px-3 py-2.5 text-sm text-paper outline-none focus:ring-1 focus:ring-gold placeholder:text-paper/30" />
          <div className="flex items-start gap-3 bg-ink2 rounded-md p-3 mt-3">
            <button type="button" onClick={() => setWantsAccount((w) => !w)}
              className={`mt-0.5 w-9 h-5 rounded-full relative transition-colors shrink-0 ${wantsAccount ? 'bg-gold' : 'bg-ink'}`}>
              <span className={`absolute top-0.5 w-4 h-4 rounded-full transition-transform ${wantsAccount ? 'translate-x-4 bg-ink' : 'translate-x-0.5 bg-paper'}`} />
            </button>
            <div>
              <p className="text-sm text-paper font-medium">Create an AGIO account with this exchange?</p>
              <p className="text-xs text-paper/50 mt-0.5">We&apos;ll send a temporary password. Set your own within <b className="text-gold">12 hours</b>.</p>
            </div>
          </div>
          <div className="flex gap-2 mt-5">
            <button onClick={() => setStep(4)} className="border border-paper/20 text-paper/80 text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors">Back</button>
            <button
              onClick={() => submit.mutate()}
              disabled={submit.isPending || !email.trim()}
              className="flex-1 bg-emerald text-white font-semibold text-sm py-2.5 rounded-md hover:bg-emerald/90 transition-colors disabled:opacity-60"
            >
              {submit.isPending ? 'Submitting…' : 'Submit exchange'}
            </button>
          </div>
        </div>
      )}

      {/* DONE */}
      {step === 'done' && (
        <div className="text-center py-2">
          <span className="w-12 h-12 rounded-full bg-emerald/15 text-emerald flex items-center justify-center mx-auto mb-4">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2"><path d="M20 6L9 17l-5-5"/></svg>
          </span>
          <p className="text-paper font-display font-semibold text-lg">Request submitted</p>
          <p className="text-paper/50 text-sm mt-1">Reference <span className="font-mono text-gold">{reference}</span></p>
          {wantsAccount && (
            <p className="text-xs text-paper/60 mt-4 bg-ink2 rounded-md p-3 leading-relaxed">Check your inbox for a temporary password. Sign in and set a new password within 12 hours to activate your account.</p>
          )}
          <p className="text-xs text-paper/40 mt-4">We&apos;ll verify your payment and email you once it&apos;s complete.</p>
        </div>
      )}
    </div>
  )
}
