'use client'
import { useEffect, useMemo, useRef, useState } from 'react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { PAGE_TITLE, PAUSED, PROVIDER_DOWN, UNAVAILABLE } from '@/lib/privateSend/copy'
import { errorKind, isUnavailable, messageFor, type ErrorKind } from '@/lib/privateSend/errors'
import { usePsAssets, usePsCreateTransfer } from '@/lib/privateSend/hooks'
import { getToken, saveToken } from '@/lib/privateSend/tokenStore'
import { useQuoteSession } from '@/lib/privateSend/useQuoteSession'
import { AmountStep } from './AmountStep'
import { ConfirmStep } from './ConfirmStep'
import { HowItWorks } from './HowItWorks'
import { PrivacyNotice } from './PrivacyNotice'
import { EMPTY_RECIPIENT, RecipientStep, type RecipientValues } from './RecipientStep'
import { Stepper } from './Stepper'
import { CARD, HEADING, Notice, PILL } from './ui'

type Step = 1 | 2 | 3

/** One compact widget: amount, recipient, confirm. The server decides everything; this only collects input. */
export function PrivateSendWizard() {
  const router = useRouter()
  const assets = usePsAssets()
  const createM = usePsCreateTransfer()
  const list = useMemo(() => assets.data?.data ?? [], [assets.data])
  const session = useQuoteSession(list)

  const [step, setStep] = useState<Step>(1)
  const [values, setValues] = useState<RecipientValues>(EMPTY_RECIPIENT)
  const [createError, setCreateError] = useState<{ message: string; kind: ErrorKind } | null>(null)
  const [recipientError, setRecipientError] = useState<string | null>(null)
  const heading = useRef<HTMLHeadingElement>(null)
  const first = useRef(true)

  useEffect(() => {
    if (first.current) {
      first.current = false
      return
    }
    heading.current?.focus()
  }, [step])

  let body: React.ReactNode
  if (assets.isLoading) {
    body = (
      <div role="status" aria-label="Loading" className="space-y-3">
        <div className="h-6 w-40 rounded bg-white/10 motion-safe:animate-pulse" />
        <div className="h-16 rounded-xl bg-white/10 motion-safe:animate-pulse" />
        <div className="h-16 rounded-xl bg-white/10 motion-safe:animate-pulse" />
      </div>
    )
  } else if (assets.isError || !assets.data) {
    if (errorKind(assets.error) === 'provider_down') {
      body = (
        <Notice tone="warn" role="alert" testId="ps-provider-down">
          <p>{PROVIDER_DOWN}</p>
          <button type="button" onClick={() => assets.refetch()} className="mt-2 text-gold underline">Try again</button>
        </Notice>
      )
    } else {
      body = (
        <Notice tone="warn" role="alert" testId="ps-unavailable">
          {isUnavailable(assets.error) ? UNAVAILABLE : messageFor(assets.error)}
        </Notice>
      )
    }
  } else if (!assets.data.meta.create_enabled) {
    body = <Notice tone="warn" role="alert" testId="ps-paused">{PAUSED}</Notice>
  } else {
    const { quote, selected } = session
    const meta = assets.data.meta
    if (step === 1 || !quote || !selected) {
      body = (
        <AmountStep
          assets={list}
          session={session}
          quoteTtl={meta.quote_ttl_seconds}
          headingRef={heading}
          onContinue={() => setStep(2)}
        />
      )
    } else if (step === 2) {
      body = (
        <RecipientStep
          asset={quote.asset}
          network={quote.network}
          receiveAmount={quote.receive_amount}
          memo={selected.memo}
          values={values}
          serverError={recipientError}
          headingRef={heading}
          onChange={(v) => {
            setValues(v)
            setRecipientError(null)
          }}
          onBack={() => setStep(1)}
          onNext={() => {
            setCreateError(null)
            setStep(3)
          }}
        />
      )
    } else {
      body = (
        <ConfirmStep
          quote={quote}
          status={session.status}
          secondsLeft={session.secondsLeft}
          quoteTtl={meta.quote_ttl_seconds}
          values={values}
          submitting={createM.isPending}
          error={createError}
          headingRef={heading}
          onRefresh={() => {
            setCreateError(null)
            session.refresh()
          }}
          onBack={() => setStep(2)}
          onConfirm={(acknowledgeFee) => {
            setCreateError(null)
            const guestToken = getToken(quote.id)
            createM.mutate(
              {
                body: {
                  quote_id: quote.id,
                  recipient_address: values.address.trim(),
                  recipient_extra_id: selected.memo === 'none' || values.memo.trim() === '' ? null : values.memo.trim(),
                  refund_address: values.refund.trim() === '' ? null : values.refund.trim(),
                  refund_extra_id: values.refund.trim() === '' || values.refundMemo.trim() === '' ? null : values.refundMemo.trim(),
                  acknowledge_fee: acknowledgeFee,
                  acknowledge_terms: true,
                },
                guestToken,
              },
              {
                onSuccess: (t) => {
                  if (guestToken) saveToken(t.id, guestToken)
                  router.push(`/private-send/${t.id}`)
                },
                onError: (err) => {
                  const kind = errorKind(err)
                  if (kind === 'recipient_invalid' || kind === 'memo_required') {
                    setRecipientError(messageFor(err))
                    setStep(2)
                    return
                  }
                  setCreateError({ message: messageFor(err), kind })
                },
              },
            )
          }}
        />
      )
    }
  }

  const stepNumber: Step = session.quote && step > 1 ? step : 1
  return (
    <>
      <div className={CARD}>
        <div className="flex items-center justify-between gap-3 mb-4">
          <h1 className={`${HEADING} text-2xl`}>{PAGE_TITLE}</h1>
          <span className={PILL}>Private routing</span>
        </div>
        {assets.data?.meta.create_enabled && <div className="mb-5"><Stepper step={stepNumber} /></div>}
        {body}
      </div>
      <HowItWorks />
      <div className="mt-6 space-y-3">
        <PrivacyNotice />
        <p className="text-xs text-[#8FA3AD]">
          Signed in? <Link href="/private-send/history" className="text-gold underline">View your transfers</Link>
        </p>
      </div>
    </>
  )
}
