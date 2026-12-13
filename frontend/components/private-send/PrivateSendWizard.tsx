'use client'

import { useMemo, useState } from 'react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { PAGE_INTRO, UNAVAILABLE } from '@/lib/privateSend/copy'
import { apiError } from '@/lib/privateSend/api'
import { isUnavailable, messageFor } from '@/lib/privateSend/errors'
import { compareDecimal } from '@/lib/privateSend/format'
import { usePsAssets, usePsCreateTransfer, usePsQuote } from '@/lib/privateSend/hooks'
import { getToken, saveToken } from '@/lib/privateSend/tokenStore'
import type { PsFee, PsQuote } from '@/lib/privateSend/types'
import { FeeBreakdown } from './FeeBreakdown'
import { PrivacyNotice } from './PrivacyNotice'
import { RecipientStep } from './RecipientStep'

type Step = 'quote' | 'fee' | 'recipient'

const AMOUNT_RE = /^(0|[1-9]\d{0,17})(\.\d{1,8})?$/

/** quote -> fee breakdown -> recipient -> transfer page. The server decides everything; this only collects input. */
export function PrivateSendWizard() {
  const router = useRouter()
  const assets = usePsAssets()
  const quoteM = usePsQuote()
  const createM = usePsCreateTransfer()

  const [step, setStep] = useState<Step>('quote')
  const [pick, setPick] = useState(0)
  const [amount, setAmount] = useState('')
  const [quote, setQuote] = useState<PsQuote | null>(null)
  const [ackFee, setAckFee] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [blockedFee, setBlockedFee] = useState<PsFee | null>(null)

  const list = useMemo(() => assets.data?.data ?? [], [assets.data])
  const selected = list[pick]

  if (assets.isLoading) return <p role="status" className="text-sm text-[#8FA3AD]">Loading…</p>
  if (assets.isError || !assets.data) {
    return (
      <p role="alert" data-testid="ps-unavailable" className="text-sm">
        {isUnavailable(assets.error) ? UNAVAILABLE : messageFor(assets.error)}
      </p>
    )
  }
  if (!assets.data.meta.create_enabled) {
    return <p role="alert" data-testid="ps-paused" className="text-sm">Private send is paused. Try again later.</p>
  }

  function amountProblem(): string | null {
    if (!selected) return 'Choose an asset.'
    if (!AMOUNT_RE.test(amount)) return 'Enter a positive amount with at most 8 decimal places.'
    if (compareDecimal(amount, selected.min_receive) < 0) return `The minimum is ${selected.min_receive} ${selected.asset}.`
    if (compareDecimal(amount, selected.max_receive) > 0) return `The maximum is ${selected.max_receive} ${selected.asset}.`
    return null
  }

  function getQuote(e: React.FormEvent) {
    e.preventDefault()
    setError(null)
    setBlockedFee(null)
    const problem = amountProblem()
    if (problem) {
      setError(problem)
      return
    }
    quoteM.mutate(
      { asset: selected.asset, network: selected.network, receive_amount: amount },
      {
        onSuccess: (q) => {
          if (q.access_token) saveToken(q.id, q.access_token)
          setQuote(q)
          setAckFee(false)
          setStep('fee')
        },
        onError: (err) => {
          setError(messageFor(err))
          const body = apiError(err)
          if (body?.code === 'PRIVATE_SEND_FEE_TOO_HIGH' && body.fee) setBlockedFee(body.fee)
        },
      },
    )
  }

  function createTransfer(values: Parameters<React.ComponentProps<typeof RecipientStep>['onSubmit']>[0]) {
    if (!quote) return
    setError(null)
    createM.mutate(
      {
        body: { quote_id: quote.id, ...values, acknowledge_fee: ackFee },
        guestToken: getToken(quote.id),
      },
      {
        onSuccess: (t) => {
          const token = getToken(quote.id)
          if (token) saveToken(t.id, token)
          router.push(`/private-send/${t.id}`)
        },
        onError: (err) => {
          setError(messageFor(err))
          const code = apiError(err)?.code
          if (code === 'PRIVATE_SEND_QUOTE_EXPIRED' || code === 'PRIVATE_SEND_QUOTE_ALREADY_USED' || code === 'PRIVATE_SEND_CREATE_REFUSED') {
            setStep('quote')
          }
        },
      },
    )
  }

  return (
    <div className="space-y-6">
      <p className="text-sm text-[#8FA3AD]">{PAGE_INTRO}</p>

      {step === 'quote' && (
        <form onSubmit={getQuote} className="space-y-4" noValidate aria-label="Quote">
          <div>
            <label htmlFor="ps-asset" className="block text-xs text-[#8FA3AD] mb-1">Asset and network</label>
            <select
              id="ps-asset"
              value={pick}
              onChange={(e) => setPick(Number(e.target.value))}
              className="w-full rounded-md bg-[#0B1319] border border-white/10 px-3 py-2 text-sm"
            >
              {list.map((a, i) => (
                <option key={`${a.asset}-${a.network}`} value={i}>
                  {a.display_name} ({a.asset} on {a.network})
                </option>
              ))}
            </select>
          </div>
          <div>
            <label htmlFor="ps-amount" className="block text-xs text-[#8FA3AD] mb-1">Amount the recipient receives</label>
            <input
              id="ps-amount"
              inputMode="decimal"
              value={amount}
              onChange={(e) => setAmount(e.target.value.trim())}
              placeholder={selected ? `min ${selected.min_receive}` : ''}
              autoComplete="off"
              className="w-full rounded-md bg-[#0B1319] border border-white/10 px-3 py-2 font-mono text-sm"
            />
          </div>
          {error && <p role="alert" data-testid="ps-quote-error" className="text-sm text-brick">{error}</p>}
          {blockedFee && (
            <p data-testid="ps-blocked-fee" className="text-xs font-mono text-[#8FA3AD]">
              Fee would be {blockedFee.amount} ({blockedFee.percent}%). The limit is {blockedFee.block_threshold_percent}%.
            </p>
          )}
          {error === 'Sign in to use private send.' && (
            <Link href="/auth" className="text-sm text-gold underline">Sign in</Link>
          )}
          <button
            type="submit"
            disabled={quoteM.isPending}
            className="px-4 py-2 rounded-md bg-gold text-ink text-sm font-semibold disabled:opacity-40"
          >
            {quoteM.isPending ? 'Getting quote…' : 'Get quote'}
          </button>
        </form>
      )}

      {step === 'fee' && quote && (
        <FeeBreakdown
          quote={quote}
          onBack={() => setStep('quote')}
          onContinue={(acknowledged) => {
            setAckFee(acknowledged)
            setStep('recipient')
          }}
        />
      )}

      {step === 'recipient' && quote && selected && (
        <RecipientStep
          asset={quote.asset}
          network={quote.network}
          memo={list.find((a) => a.asset === quote.asset && a.network === quote.network)?.memo ?? 'none'}
          submitting={createM.isPending}
          error={error}
          onBack={() => setStep('fee')}
          onSubmit={createTransfer}
        />
      )}

      <PrivacyNotice />
    </div>
  )
}
