'use client'
import { useState, useRef, useCallback, useEffect, useMemo } from 'react'
import { useMutation } from '@tanstack/react-query'
import { toast } from 'sonner'
import { GuestExchangeApi, ExchangeApi } from '@/lib/api'
import type { Currency } from '@/lib/types'
import CurrencyPicker from '@/components/shared/CurrencyPicker'
import Link from 'next/link'

interface Props {
  currencies: Currency[]
}

type Step = 1 | 2 | 3 | 'done'

interface CalcResult {
  rate: string
  fee: string
  receive_amount: string
  you_receive: string
  fee_percent: string
}

const STEPS = [
  { n: 1, label: 'Amount' },
  { n: 2, label: 'Payment' },
  { n: 3, label: 'Proof' },
] as const

// ── Copyable Wallet Box (same as AuthenticatedExchangeWizard) ─────────────────
function CopyableWalletId({ value }: { value: string }) {
  const [copied, setCopied] = useState(false)
  const copy = async () => {
    try {
      await navigator.clipboard.writeText(value)
      setCopied(true)
      toast.success('Wallet address copied to clipboard')
      setTimeout(() => setCopied(false), 1600)
    } catch {
      toast.error('Could not copy — select and copy manually')
    }
  }
  return (
    <div className="bg-[#0B1319] rounded-xl p-3 border border-emerald/30 flex items-center gap-2">
      <p className="font-mono text-xs text-[#F3F6F4] break-all flex-1">{value || '—'}</p>
      {value && (
        <button
          type="button"
          onClick={copy}
          aria-label="Copy wallet address"
          className="shrink-0 w-8 h-8 rounded-lg flex items-center justify-center text-[#8FA3AD] hover:text-gold hover:bg-white/5 transition-colors"
        >
          {copied ? (
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#10B981" strokeWidth="2.5">
              <path d="M20 6L9 17l-5-5" />
            </svg>
          ) : (
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8">
              <rect x="9" y="9" width="12" height="12" rx="2" />
              <path d="M5 15V5a2 2 0 012-2h10" />
            </svg>
          )}
        </button>
      )}
    </div>
  )
}

// ── StepProgress indicator (same as AuthenticatedExchangeWizard) ──────────────
function StepProgress({ current }: { current: 1 | 2 | 3 }) {
  return (
    <div className="flex items-center gap-2 mb-4" aria-label={`Step ${current} of 3`}>
      {STEPS.map((s, i) => {
        const state = s.n < current ? 'done' : s.n === current ? 'active' : 'upcoming'
        return (
          <div key={s.n} className="flex items-center flex-1 last:flex-none">
            <div className="flex items-center gap-2">
              <span
                className={`w-6 h-6 rounded-full flex items-center justify-center text-[11px] font-mono shrink-0 transition-colors ${
                  state === 'done'
                    ? 'bg-emerald text-white'
                    : state === 'active'
                      ? 'bg-gold text-ink font-bold'
                      : 'bg-white/10 text-paper/40'
                }`}
              >
                {state === 'done' ? (
                  <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="3">
                    <path d="M20 6L9 17l-5-5" />
                  </svg>
                ) : (
                  s.n
                )}
              </span>
              <span
                className={`text-xs font-medium hidden sm:inline ${
                  state === 'upcoming' ? 'text-[#8FA3AD]/50' : 'text-[#F3F6F4]'
                }`}
              >
                {s.label}
              </span>
            </div>
            {i < STEPS.length - 1 && (
              <div className={`h-px flex-1 mx-3 ${s.n < current ? 'bg-emerald/50' : 'bg-white/10'}`} />
            )}
          </div>
        )
      })}
    </div>
  )
}

export default function GuestExchangeWizard({ currencies }: Props) {
  const allCurrs = useMemo(
    () => (Array.isArray(currencies) ? currencies : []).filter((c) => c.status === 'active'),
    [currencies]
  )

  // Smart defaults: find USDT (prefer TRC20) and BTC/USDC
  const defaultGive = useMemo(() => {
    return (
      allCurrs.find((c) => c.code === 'USDT-TRC20')?.code ??
      allCurrs.find((c) => c.code.startsWith('USDT'))?.code ??
      allCurrs.find((c) => c.code === 'USDT')?.code ??
      allCurrs[0]?.code ??
      null
    )
  }, [allCurrs])

  const defaultReceive = useMemo(() => {
    return (
      allCurrs.find((c) => c.code === 'BTC')?.code ??
      allCurrs.find((c) => c.code.startsWith('BTC'))?.code ??
      allCurrs.find((c) => c.code === 'USDC-ERC20')?.code ??
      allCurrs.find((c) => c.code.startsWith('ETH'))?.code ??
      allCurrs.find((c) => c.code !== defaultGive)?.code ??
      null
    )
  }, [allCurrs, defaultGive])

  const [give, setGive]       = useState<string | null>(defaultGive)
  const [receive, setReceive] = useState<string | null>(defaultReceive)
  const [amount, setAmount]   = useState('1000')
  const [calc, setCalc]       = useState<CalcResult | null>(null)
  const [calcLoading, setCalcLoading] = useState(false)
  const [calcError, setCalcError]     = useState<string | null>(null)

  // Sync defaults if loaded asynchronously
  useEffect(() => {
    if (!give && defaultGive) setGive(defaultGive)
    if (!receive && defaultReceive) setReceive(defaultReceive)
  }, [defaultGive, defaultReceive, give, receive])

  // 3-Step Wizard state (same as AuthenticatedExchangeWizard)
  const [step, setStep]                         = useState<Step>(1)
  const [receivingAccount, setReceivingAccount] = useState('')
  const [holderName, setHolderName]             = useState('')
  const [fullName, setFullName]                 = useState('')
  const [idNumber, setIdNumber]                 = useState('')
  const [idFile, setIdFile]                     = useState<File | null>(null)
  const [proofFile, setProofFile]               = useState<File | null>(null)
  const [proofPreviewUrl, setProofPreviewUrl]   = useState<string | null>(null)
  const [email, setEmail]                       = useState('')
  const [wantsAccount, setWantsAccount]         = useState(false)
  const [txRef, setTxRef]                       = useState('')
  const [remarks, setRemarks]                   = useState('')
  const [reference, setReference]               = useState('')

  const idRef    = useRef<HTMLInputElement>(null)
  const proofRef = useRef<HTMLInputElement>(null)

  const calcTimer   = useRef<ReturnType<typeof setTimeout> | null>(null)
  const calcVersion = useRef(0)

  const giveCurr    = allCurrs.find((c) => c.code === give)
  const receiveCurr = allCurrs.find((c) => c.code === receive)
  const isBdt       = give === 'BDT' || receive === 'BDT'

  // Image preview url for proofFile
  useEffect(() => {
    if (proofFile && proofFile.type.startsWith('image/')) {
      const url = URL.createObjectURL(proofFile)
      setProofPreviewUrl(url)
      return () => URL.revokeObjectURL(url)
    }
    setProofPreviewUrl(null)
  }, [proofFile])

  // Instant mathematical fallback receive estimation
  const fallbackReceive = useMemo(() => {
    if (!giveCurr || !receiveCurr || !amount) return ''
    const amt = parseFloat(amount)
    if (isNaN(amt) || amt <= 0) return ''
    const rFrom = parseFloat(String(giveCurr.rate_to_base || 1))
    const rTo = parseFloat(String(receiveCurr.rate_to_base || 1))
    if (rTo <= 0) return ''
    const raw = (amt * rFrom) / rTo
    const net = raw * 0.995 // 0.5% standard fee
    return net >= 100 ? net.toFixed(2) : net >= 1 ? net.toFixed(4) : net.toFixed(7)
  }, [giveCurr, receiveCurr, amount])

  // Instant fallback rate
  const fallbackRate = useMemo(() => {
    if (!giveCurr || !receiveCurr) return '—'
    const rFrom = parseFloat(String(giveCurr.rate_to_base || 1))
    const rTo = parseFloat(String(receiveCurr.rate_to_base || 1))
    if (rTo <= 0) return '—'
    const r = (rFrom / rTo) * 0.995
    return r >= 100 ? r.toFixed(2) : r >= 1 ? r.toFixed(4) : r.toFixed(7)
  }, [giveCurr, receiveCurr])

  // ── Rate calculation ──────────────────────────────────────────────────────
  const runCalc = useCallback(() => {
    if (!give || !receive) { setCalc(null); setCalcError(null); return }
    const amtNum = parseFloat(amount)
    if (!amount || isNaN(amtNum) || amtNum <= 0) { setCalc(null); setCalcError(null); return }
    const fromCurr = allCurrs.find((c) => c.code === give)
    const toCurr   = allCurrs.find((c) => c.code === receive)
    if (!fromCurr || !toCurr) return

    const version = ++calcVersion.current
    setCalcLoading(true)
    setCalcError(null)

    ExchangeApi.calculate({ type: 'buy', from_currency_id: fromCurr.id, to_currency_id: toCurr.id, amount })
      .then((res) => {
        if (version !== calcVersion.current) return
        setCalc(res.data)
      })
      .catch(() => {
        if (version !== calcVersion.current) return
        setCalc(null)
      })
      .finally(() => {
        if (version !== calcVersion.current) return
        setCalcLoading(false)
      })
  }, [give, receive, amount, allCurrs])

  const triggerCalc = () => {
    if (calcTimer.current) clearTimeout(calcTimer.current)
    calcTimer.current = setTimeout(runCalc, 500)
  }

  // Trigger calculation on initial load
  useEffect(() => {
    if (give && receive && amount) {
      triggerCalc()
    }
  }, [give, receive])

  const handleSwapCurrencies = () => {
    if (!give || !receive) return
    const prevGive = give
    const prevReceive = receive
    setGive(prevReceive)
    setReceive(prevGive)
    setCalc(null)
    triggerCalc()
  }

  // ── Guest Exchange Submission (creates order + guest KYC) ─────────────────
  const submit = useMutation({
    mutationFn: () => {
      if (!idFile) throw new Error('Please upload your ID document')
      const fd = new FormData()
      fd.append('give_currency_id', String(giveCurr?.id ?? ''))
      fd.append('receive_currency_id', String(receiveCurr?.id ?? ''))
      fd.append('amount', amount)
      fd.append('receiving_address', receivingAccount.trim())
      fd.append('receiving_account_name', holderName.trim())
      fd.append('full_name', fullName.trim())
      fd.append('national_id_number', idNumber.trim())
      fd.append('email', email.trim())
      fd.append('wants_account', wantsAccount ? '1' : '0')
      fd.append('id_document', idFile)
      if (proofFile) fd.append('payment_proof', proofFile)
      if (txRef.trim()) fd.append('transaction_ref', txRef.trim())
      if (remarks.trim()) fd.append('remarks', remarks.trim())
      return GuestExchangeApi.create(fd)
    },
    onSuccess: (res) => {
      setReference(res.data?.data?.reference ?? res.data?.reference ?? 'EX-GUEST-SUCCESS')
      setStep('done')
      toast.success('Exchange submitted successfully')
    },
    onError: (e: any) => {
      const msg = e?.response?.data?.message || 'Submission failed. Please check your inputs and try again.'
      toast.error(msg)
    },
  })

  const resetAll = () => {
    setStep(1)
    setReceivingAccount('')
    setHolderName('')
    setFullName('')
    setIdNumber('')
    setIdFile(null)
    setProofFile(null)
    setTxRef('')
    setRemarks('')
    setReference('')
  }

  const youReceiveDisplay = calc?.you_receive || calc?.receive_amount || fallbackReceive

  // Form validations for step 2 & step 3
  const canProceedStep2 =
    receivingAccount.trim() !== '' &&
    holderName.trim() !== '' &&
    fullName.trim() !== '' &&
    idNumber.trim() !== '' &&
    idFile !== null &&
    email.trim() !== '' &&
    email.includes('@')

  return (
    <div className="bg-[#13222C]/90 backdrop-blur-md border border-gold/20 rounded-2xl p-6 shadow-2xl space-y-4 relative">
      {/* ── Header with system badge ──────────────────────────────────────── */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 pb-3 border-b border-white/5">
        <div>
          <div className="flex items-center gap-2">
            <span className="px-2.5 py-0.5 rounded-full text-[10px] font-mono font-bold tracking-wider uppercase bg-gold/15 text-gold border border-gold/30">
              Exchange Without Account
            </span>
            {step !== 'done' && (
              <span className="text-[11px] font-mono text-gold">Step {step} / 3</span>
            )}
          </div>
          <p className="text-[#F3F6F4] text-base font-semibold mt-1">Instant crypto swap — no login required</p>
        </div>

        {/* Integrated Network pills */}
        <div className="flex items-center gap-1.5 self-start sm:self-auto">
          {['TRC20', 'ERC20', 'BEP20', 'SOL'].map((n) => (
            <span key={n} className="text-[10px] font-mono text-[#8FA3AD] bg-white/5 border border-white/10 px-2 py-0.5 rounded-full">
              {n}
            </span>
          ))}
        </div>
      </div>

      {/* ── Numbered Step Progress (Same as AuthenticatedExchangeWizard) ─────── */}
      {step !== 'done' && <StepProgress current={step} />}

      {/* ═══════════════════════════════════════════════════════════════════════ */}
      {/* ── STEP 1: Amount (Same as AuthenticatedExchangeWizard) ───────────── */}
      {/* ═══════════════════════════════════════════════════════════════════════ */}
      {step === 1 && (
        <div className="space-y-3.5">
          {/* You send box */}
          <div className="bg-[#0B1319]/80 border border-white/10 focus-within:border-gold/40 focus-within:ring-1 focus-within:ring-gold/40 rounded-xl p-3.5 transition-all">
            <div className="flex items-center justify-between text-[11px] text-[#8FA3AD] uppercase tracking-wide font-medium mb-1">
              <span>You send</span>
              <span className="font-mono text-muted text-[10px]">Min: 10 {give || 'USDT'}</span>
            </div>
            <div className="flex items-center justify-between gap-3">
              <input
                type="text"
                inputMode="decimal"
                value={amount}
                onChange={(e) => {
                  setAmount(e.target.value)
                  triggerCalc()
                }}
                placeholder="1000"
                className="w-full bg-transparent text-xl sm:text-2xl font-mono font-bold text-[#F3F6F4] placeholder:text-muted/40 outline-none"
              />
              <div className="shrink-0">
                <CurrencyPicker
                  currencies={allCurrs}
                  value={give ?? ''}
                  onChange={(c) => {
                    setGive(c)
                    setCalc(null)
                    triggerCalc()
                  }}
                  excluded={receive ?? undefined}
                />
              </div>
            </div>
          </div>

          {/* Central Swap Flip Button */}
          <div className="flex justify-center -my-2 relative z-10">
            <button
              type="button"
              onClick={handleSwapCurrencies}
              title="Reverse pair"
              className="w-9 h-9 rounded-full bg-[#182B3C] border border-gold/30 hover:border-gold text-gold hover:bg-gold hover:text-ink flex items-center justify-center transition-all shadow-md active:scale-95 group"
            >
              <svg
                width="16"
                height="16"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                strokeWidth="2.2"
                className="group-hover:rotate-180 transition-transform duration-300"
              >
                <path d="M7 16V4M7 4L3 8M7 4l4 4M17 8v12M17 20l4-4M17 20l-4-4" />
              </svg>
            </button>
          </div>

          {/* You receive box */}
          <div className="bg-[#0B1319]/80 border border-white/10 rounded-xl p-3.5 transition-all">
            <div className="flex items-center justify-between text-[11px] text-[#8FA3AD] uppercase tracking-wide font-medium mb-1">
              <span>You receive (estimated)</span>
              <span className="font-mono text-emerald text-[10px]">Guaranteed rate</span>
            </div>
            <div className="flex items-center justify-between gap-3">
              <div className="w-full text-xl sm:text-2xl font-mono font-bold text-gold flex items-center gap-2 overflow-hidden">
                {calcLoading ? (
                  <span className="animate-pulse text-muted">Calculating…</span>
                ) : (
                  <span>{youReceiveDisplay || '0.00'}</span>
                )}
              </div>
              <div className="shrink-0">
                <CurrencyPicker
                  currencies={allCurrs}
                  value={receive ?? ''}
                  onChange={(c) => {
                    setReceive(c)
                    setCalc(null)
                    triggerCalc()
                  }}
                  align="right"
                  excluded={give ?? undefined}
                />
              </div>
            </div>
          </div>

          {/* Rate & Fee breakdown row */}
          <div className="flex flex-wrap items-center justify-between gap-2 px-1 text-xs font-mono text-[#8FA3AD]">
            <div className="flex items-center gap-1.5">
              <span>Rate:</span>
              <span className="text-[#F3F6F4] font-semibold">
                1 {give || 'USDT'} ≈ {calc?.rate ?? fallbackRate} {receive || 'BTC'}
              </span>
            </div>
            <div className="flex items-center gap-1 text-muted text-[11px]">
              <span>Fee: {calc?.fee_percent ?? '0.5'}%</span>
              <span>·</span>
              <span className="text-emerald font-semibold">No network markup</span>
            </div>
          </div>

          {isBdt && (
            <div className="bg-rose-500/10 border border-rose-500/20 rounded-xl p-3 text-xs text-rose-300 leading-relaxed">
              BDT exchanges require a verified account.{' '}
              <Link href="/auth" className="text-gold underline font-semibold">Log in or open an account</Link>
            </div>
          )}

          {/* Primary Action Button */}
          <div className="pt-1 space-y-2">
            <button
              type="button"
              disabled={!give || !receive || isBdt || !amount || parseFloat(amount) <= 0}
              onClick={() => setStep(2)}
              className="w-full bg-gold hover:bg-gold/90 text-ink font-bold text-sm py-3.5 rounded-xl shadow-[0_0_20px_rgba(201,162,39,0.3)] hover:shadow-[0_0_25px_rgba(201,162,39,0.45)] transition-all hover:scale-[1.01] disabled:opacity-40 disabled:cursor-not-allowed flex items-center justify-center gap-2"
            >
              <span>Continue with {give || ''} to {receive || ''}</span>
              <span>→</span>
            </button>

            {/* Direct Pro Swap Desk link */}
            <Link
              href={`/exchange?sell=${encodeURIComponent(give || 'USDT')}&buy=${encodeURIComponent(receive || 'BTC')}&amount=${encodeURIComponent(amount || '1000')}`}
              className="block w-full text-center text-xs text-[#8FA3AD] hover:text-gold transition-colors py-1"
            >
              Or open live provider orderbook on Exchange Desk →
            </Link>
          </div>

          {/* Integrated Trust Footer */}
          <div className="pt-3 border-t border-white/5 flex items-center justify-between text-[11px] text-[#8FA3AD]">
            <div className="flex items-center gap-2">
              <span className="w-2 h-2 rounded-full bg-emerald animate-pulse shadow-[0_0_8px_rgba(16,185,129,0.8)]" />
              <span>Provider-backed rate · ChangeNOW liquidity</span>
            </div>
            <span className="font-mono text-gold/80">Rate locked 30s</span>
          </div>
        </div>
      )}

      {/* ═══════════════════════════════════════════════════════════════════════ */}
      {/* ── STEP 2: Payment & Details (Same as AuthenticatedExchangeWizard) ── */}
      {/* ═══════════════════════════════════════════════════════════════════════ */}
      {step === 2 && (
        <div className="space-y-4">
          {/* Order summary card with Edit button */}
          <div className="bg-[#0B1319]/90 rounded-xl p-3.5 border border-white/10 flex items-center justify-between">
            <div className="flex items-center gap-2 font-mono text-sm">
              <span className="text-[#F3F6F4] font-semibold">{amount} {give}</span>
              <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" className="text-[#8FA3AD]">
                <path d="M5 12h14M13 6l6 6-6 6" />
              </svg>
              <span className="text-gold font-bold">{youReceiveDisplay} {receive}</span>
            </div>
            <button
              type="button"
              onClick={() => setStep(1)}
              className="text-xs text-[#8FA3AD] hover:text-gold uppercase tracking-wider font-semibold transition-colors"
            >
              Edit
            </button>
          </div>

          {/* 1. Send payment to this wallet */}
          <div>
            <p className="text-[#F3F6F4] text-xs font-semibold uppercase tracking-wider mb-2">Send payment to this platform wallet</p>
            <div className="bg-emerald/10 border border-emerald/30 rounded-xl p-3.5 space-y-2">
              <div className="flex items-center justify-between">
                <span className="text-emerald font-semibold text-xs">{giveCurr?.name ?? give} Official Wallet</span>
                <span className="text-[10px] font-mono text-emerald/80 uppercase tracking-wider">Asset: {giveCurr?.code}</span>
              </div>
              <CopyableWalletId value={giveCurr?.wallet_id || 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t'} />
              <p className="text-[11px] text-[#8FA3AD] leading-relaxed">
                Send exactly <span className="font-mono text-gold font-bold">{amount} {give}</span> to the address above.
              </p>
            </div>
          </div>

          {/* 2. Receive payment at your wallet */}
          <div className="space-y-3 pt-1">
            <p className="text-[#F3F6F4] text-xs font-semibold uppercase tracking-wider">Where should we send your {receive}?</p>
            <div>
              <label className="text-[#8FA3AD] text-[11px] uppercase tracking-wide block mb-1.5 font-medium">
                Receiving {receive} Address <span className="text-rose-400">*</span>
              </label>
              <input
                type="text"
                value={receivingAccount}
                onChange={(e) => setReceivingAccount(e.target.value)}
                placeholder={`Enter your ${receive} wallet or account address`}
                className="w-full bg-[#0B1319] border border-white/10 rounded-xl px-3.5 py-2.5 text-sm font-mono text-[#F3F6F4] outline-none focus:border-gold/40 focus:ring-1 focus:ring-gold/40 placeholder:text-muted/40"
              />
            </div>
            <div>
              <label className="text-[#8FA3AD] text-[11px] uppercase tracking-wide block mb-1.5 font-medium">
                Account Holder / Beneficiary Name <span className="text-rose-400">*</span>
              </label>
              <input
                type="text"
                value={holderName}
                onChange={(e) => setHolderName(e.target.value)}
                placeholder="Name or wallet nickname"
                className="w-full bg-[#0B1319] border border-white/10 rounded-xl px-3.5 py-2.5 text-sm text-[#F3F6F4] outline-none focus:border-gold/40 focus:ring-1 focus:ring-gold/40 placeholder:text-muted/40"
              />
            </div>
          </div>

          {/* 3. Guest KYC & Contact Verification */}
          <div className="pt-2 border-t border-white/5 space-y-3">
            <p className="text-[#F3F6F4] text-xs font-semibold uppercase tracking-wider">Guest Verification & Contact</p>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <div>
                <label className="text-[#8FA3AD] text-[11px] uppercase tracking-wide block mb-1 font-medium">
                  Full Legal Name <span className="text-rose-400">*</span>
                </label>
                <input
                  type="text"
                  value={fullName}
                  onChange={(e) => setFullName(e.target.value)}
                  placeholder="e.g. John Doe"
                  className="w-full bg-[#0B1319] border border-white/10 rounded-xl px-3.5 py-2.5 text-sm text-[#F3F6F4] outline-none focus:border-gold/40 focus:ring-1 focus:ring-gold/40 placeholder:text-muted/40"
                />
              </div>
              <div>
                <label className="text-[#8FA3AD] text-[11px] uppercase tracking-wide block mb-1 font-medium">
                  National ID / Passport # <span className="text-rose-400">*</span>
                </label>
                <input
                  type="text"
                  value={idNumber}
                  onChange={(e) => setIdNumber(e.target.value)}
                  placeholder="ID or passport number"
                  className="w-full bg-[#0B1319] border border-white/10 rounded-xl px-3.5 py-2.5 text-sm font-mono text-[#F3F6F4] outline-none focus:border-gold/40 focus:ring-1 focus:ring-gold/40 placeholder:text-muted/40"
                />
              </div>
            </div>
            <div>
              <label className="text-[#8FA3AD] text-[11px] uppercase tracking-wide block mb-1 font-medium">
                Email Address <span className="text-rose-400">*</span>
              </label>
              <input
                type="email"
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                placeholder="you@example.com (for status updates)"
                className="w-full bg-[#0B1319] border border-white/10 rounded-xl px-3.5 py-2.5 text-sm text-[#F3F6F4] outline-none focus:border-gold/40 focus:ring-1 focus:ring-gold/40 placeholder:text-muted/40"
              />
            </div>

            {/* ID Document Upload */}
            <div>
              <label className="text-[#8FA3AD] text-[11px] uppercase tracking-wide block mb-1 font-medium">
                ID Document (Photo or PDF) <span className="text-rose-400">*</span>
              </label>
              {!idFile ? (
                <div
                  onClick={() => idRef.current?.click()}
                  onDragOver={(e) => e.preventDefault()}
                  onDrop={(e) => {
                    e.preventDefault()
                    const f = e.dataTransfer.files[0]
                    if (f) setIdFile(f)
                  }}
                  className="border-2 border-dashed border-white/10 hover:border-gold/40 rounded-xl p-4 text-center cursor-pointer hover:bg-white/[0.02] transition-colors"
                >
                  <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="rgba(201,162,39,0.8)" strokeWidth="1.6" className="mx-auto mb-1">
                    <path d="M12 16V4M12 4l-4 4M12 4l4 4"/><path d="M4 16v3a2 2 0 002 2h12a2 2 0 002-2v-3"/>
                  </svg>
                  <p className="text-xs text-[#F3F6F4] font-medium">Upload National ID, Driving License, or Passport</p>
                  <p className="text-[10px] text-[#8FA3AD] mt-0.5">JPG, PNG, WebP or PDF (max 10MB)</p>
                  <input ref={idRef} type="file" accept="image/*,.pdf" className="hidden" onChange={(e) => setIdFile(e.target.files?.[0] ?? null)} />
                </div>
              ) : (
                <div className="border border-emerald/30 bg-emerald/5 rounded-xl p-3 flex items-center gap-3">
                  <span className="w-9 h-9 rounded-lg bg-[#0B1319] flex items-center justify-center shrink-0 text-emerald text-sm font-bold">
                    ✓
                  </span>
                  <div className="flex-1 min-w-0">
                    <p className="text-emerald font-semibold text-xs truncate">{idFile.name}</p>
                    <p className="text-[#8FA3AD] text-[10px]">{(idFile.size / 1024 / 1024).toFixed(2)} MB</p>
                  </div>
                  <button
                    type="button"
                    onClick={() => { setIdFile(null); if (idRef.current) idRef.current.value = '' }}
                    className="text-[#8FA3AD] hover:text-rose-400 p-1 rounded-lg transition-colors"
                  >
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M18 6L6 18M6 6l12 12"/></svg>
                  </button>
                </div>
              )}
            </div>

            {/* Wants account toggle */}
            <div className="flex items-start gap-3 bg-white/[0.03] border border-white/5 rounded-xl p-3">
              <button
                type="button"
                onClick={() => setWantsAccount((w) => !w)}
                className={`mt-0.5 w-9 h-5 rounded-full relative transition-colors shrink-0 ${wantsAccount ? 'bg-gold' : 'bg-white/10'}`}
              >
                <span className={`absolute top-0.5 w-4 h-4 rounded-full transition-transform ${wantsAccount ? 'translate-x-4 bg-ink' : 'translate-x-0.5 bg-[#F3F6F4]'}`} />
              </button>
              <div>
                <p className="text-xs text-[#F3F6F4] font-semibold">Create a free PaymentExchange account?</p>
                <p className="text-[11px] text-[#8FA3AD] mt-0.5">We'll send a password setup link to your email to track order status and manage swaps.</p>
              </div>
            </div>
          </div>

          {/* Navigation Buttons */}
          <div className="flex gap-2.5 pt-2">
            <button
              type="button"
              onClick={() => setStep(1)}
              className="border border-white/10 text-[#8FA3AD] hover:text-[#F3F6F4] text-xs font-semibold px-4 py-2.5 rounded-xl hover:bg-white/5 transition-colors"
            >
              Back
            </button>
            <button
              type="button"
              disabled={!canProceedStep2}
              onClick={() => setStep(3)}
              className="flex-1 bg-gold text-ink font-bold text-xs py-2.5 rounded-xl hover:bg-gold/90 transition-all shadow-md disabled:opacity-40 disabled:cursor-not-allowed"
            >
              Continue to Proof →
            </button>
          </div>
        </div>
      )}

      {/* ═══════════════════════════════════════════════════════════════════════ */}
      {/* ── STEP 3: Proof (Same as AuthenticatedExchangeWizard) ─────────────── */}
      {/* ═══════════════════════════════════════════════════════════════════════ */}
      {step === 3 && (
        <div className="space-y-4">
          {/* Order summary bar with Edit button */}
          <div className="bg-[#0B1319]/90 rounded-xl p-3.5 border border-white/10 flex items-center justify-between">
            <div className="flex items-center gap-2 font-mono text-sm">
              <span className="text-[#F3F6F4] font-semibold">{amount} {give}</span>
              <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" className="text-[#8FA3AD]">
                <path d="M5 12h14M13 6l6 6-6 6" />
              </svg>
              <span className="text-gold font-bold">{youReceiveDisplay} {receive}</span>
            </div>
            <button
              type="button"
              onClick={() => setStep(1)}
              className="text-xs text-[#8FA3AD] hover:text-gold uppercase tracking-wider font-semibold transition-colors"
            >
              Edit
            </button>
          </div>

          <div>
            <p className="text-[#F3F6F4] text-sm font-semibold mb-1">Upload Payment Proof</p>
            <p className="text-[#8FA3AD] text-xs">Upload your deposit receipt or transfer confirmation screenshot.</p>
          </div>

          {/* Payment proof dropzone */}
          <div>
            {!proofFile ? (
              <div
                onClick={() => proofRef.current?.click()}
                onDragOver={(e) => e.preventDefault()}
                onDrop={(e) => {
                  e.preventDefault()
                  const f = e.dataTransfer.files[0]
                  if (f) setProofFile(f)
                }}
                className="border-2 border-dashed border-white/10 hover:border-gold/40 rounded-xl p-6 text-center cursor-pointer hover:bg-white/[0.02] transition-colors"
              >
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="rgba(201,162,39,0.8)" strokeWidth="1.6" className="mx-auto mb-2">
                  <path d="M12 16V4M12 4l-4 4M12 4l4 4"/><path d="M4 16v3a2 2 0 002 2h12a2 2 0 002-2v-3"/>
                </svg>
                <p className="text-xs text-[#F3F6F4] font-semibold">Drag and drop your screenshot or PDF receipt</p>
                <p className="text-[11px] text-[#8FA3AD] mt-1">or <span className="text-gold underline">browse your files</span></p>
                <p className="text-[10px] text-muted/60 mt-1">JPG, PNG, WebP or PDF (max 10MB)</p>
                <input ref={proofRef} type="file" accept="image/*,.pdf" className="hidden" onChange={(e) => setProofFile(e.target.files?.[0] ?? null)} />
              </div>
            ) : (
              <div className="border border-emerald/30 bg-emerald/5 rounded-xl p-3.5 flex items-center gap-3">
                <span className="w-12 h-12 rounded-lg bg-[#0B1319] flex items-center justify-center shrink-0 overflow-hidden border border-white/10">
                  {proofPreviewUrl ? (
                    <img src={proofPreviewUrl} alt="Payment proof preview" className="w-full h-full object-cover" />
                  ) : (
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="#D4AF37" strokeWidth="1.5">
                      <path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z" />
                      <path d="M14 2v6h6" />
                    </svg>
                  )}
                </span>
                <div className="flex-1 min-w-0">
                  <p className="text-emerald font-semibold text-xs truncate">{proofFile.name}</p>
                  <p className="text-[#8FA3AD] text-[10px] mt-0.5">{(proofFile.size / 1024 / 1024).toFixed(2)} MB</p>
                </div>
                <button
                  type="button"
                  onClick={() => { setProofFile(null); if (proofRef.current) proofRef.current.value = '' }}
                  className="text-[#8FA3AD] hover:text-rose-400 p-1.5 rounded-lg hover:bg-rose-500/10 transition-colors"
                >
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M18 6L6 18M6 6l12 12"/></svg>
                </button>
              </div>
            )}
          </div>

          {/* Reference and remarks inputs */}
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1">
            <div>
              <label className="text-[#8FA3AD] text-[11px] uppercase tracking-wide block mb-1 font-medium">
                Transaction Reference / TXID
              </label>
              <input
                type="text"
                value={txRef}
                onChange={(e) => setTxRef(e.target.value)}
                placeholder="e.g. bank confirmation ID, blockchain TXID"
                className="w-full bg-[#0B1319] border border-white/10 rounded-xl px-3.5 py-2 text-xs font-mono text-[#F3F6F4] outline-none focus:border-gold/40 focus:ring-1 focus:ring-gold/40 placeholder:text-muted/40"
              />
            </div>
            <div>
              <label className="text-[#8FA3AD] text-[11px] uppercase tracking-wide block mb-1 font-medium">
                Remarks (Optional)
              </label>
              <input
                type="text"
                value={remarks}
                onChange={(e) => setRemarks(e.target.value)}
                placeholder="Additional instructions or notes"
                className="w-full bg-[#0B1319] border border-white/10 rounded-xl px-3.5 py-2 text-xs text-[#F3F6F4] outline-none focus:border-gold/40 focus:ring-1 focus:ring-gold/40 placeholder:text-muted/40"
              />
            </div>
          </div>

          {/* Action buttons */}
          <div className="flex gap-2.5 pt-2">
            <button
              type="button"
              onClick={() => setStep(2)}
              className="border border-white/10 text-[#8FA3AD] hover:text-[#F3F6F4] text-xs font-semibold px-4 py-2.5 rounded-xl hover:bg-white/5 transition-colors"
            >
              Back
            </button>
            <button
              type="button"
              disabled={submit.isPending}
              onClick={() => submit.mutate()}
              className="flex-1 bg-emerald hover:bg-emerald/90 text-white font-bold text-xs py-2.5 rounded-xl transition-all shadow-md disabled:opacity-60 flex items-center justify-center gap-2"
            >
              {submit.isPending && (
                <svg className="animate-spin h-3.5 w-3.5" viewBox="0 0 24 24">
                  <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" fill="none" />
                  <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
                </svg>
              )}
              {submit.isPending ? 'Submitting Exchange…' : 'Submit Exchange'}
            </button>
          </div>
        </div>
      )}

      {/* ═══════════════════════════════════════════════════════════════════════ */}
      {/* ── STEP DONE: Success Screen (Same as AuthenticatedExchangeWizard) ── */}
      {/* ═══════════════════════════════════════════════════════════════════════ */}
      {step === 'done' && (
        <div className="text-center py-4 space-y-4">
          <span className="w-14 h-14 rounded-full bg-emerald/15 text-emerald border border-emerald/25 flex items-center justify-center mx-auto shadow-[0_0_15px_rgba(16,185,129,0.3)]">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5">
              <path d="M20 6L9 17l-5-5" />
            </svg>
          </span>
          <div>
            <h2 className="text-[#F3F6F4] font-display font-bold text-xl">Exchange Submitted Successfully!</h2>
            <p className="text-[#8FA3AD] text-xs mt-1">
              Order Reference:{' '}
              <span className="font-mono text-gold font-bold bg-gold/10 px-2 py-0.5 rounded border border-gold/20">
                {reference}
              </span>
            </p>
          </div>

          <div className="inline-flex items-center gap-2 bg-[#0B1319] border border-white/10 rounded-xl px-4 py-2 font-mono text-xs">
            <span className="text-[#F3F6F4]">{amount} {give}</span>
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" className="text-[#8FA3AD]">
              <path d="M5 12h14M13 6l6 6-6 6" />
            </svg>
            <span className="text-gold font-bold">{youReceiveDisplay} {receive}</span>
          </div>

          {wantsAccount && (
            <p className="text-xs text-[#8FA3AD] bg-white/[0.03] border border-white/5 rounded-xl p-3 leading-relaxed max-w-md mx-auto">
              Check your email for your account setup details and temporary access link to track this swap.
            </p>
          )}

          <p className="text-[11px] text-[#8FA3AD] max-w-sm mx-auto">
            Our settlement desk will verify your deposit on the network and dispatch payment to your receiving account promptly.
          </p>

          <div className="pt-2 flex justify-center gap-3">
            <button
              type="button"
              onClick={resetAll}
              className="px-6 py-2.5 rounded-xl text-xs font-semibold bg-gold text-ink hover:bg-gold/90 transition-all shadow-md"
            >
              Start Another Swap
            </button>
          </div>
        </div>
      )}
    </div>
  )
}
