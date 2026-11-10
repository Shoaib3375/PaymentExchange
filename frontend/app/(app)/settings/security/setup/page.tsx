'use client'
import { useState, useEffect, useRef } from 'react'
import { useRouter } from 'next/navigation'
import { useMutation } from '@tanstack/react-query'
import { toast } from 'sonner'
import { TwoFactorApi } from '@/lib/api/twoFactor'

type Step = 1 | 2 | 3

interface SetupData {
  qr_code: string
  manual_key: string
  issuer: string
  expires_in: number
}

export default function TwoFactorSetupPage() {
  const router = useRouter()
  const [step, setStep] = useState<Step>(1)
  const [setupData, setSetupData] = useState<SetupData | null>(null)
  const [code, setCode] = useState('')
  const [recoveryCodes, setRecoveryCodes] = useState<string[]>([])
  const codeInputRef = useRef<HTMLInputElement>(null)

  const setupMutation = useMutation({
    mutationFn: () => TwoFactorApi.setup(),
    onSuccess: (res) => {
      const d = res.data?.data ?? res.data
      setSetupData(d)
    },
    onError: (e: unknown) =>
      toast.error(
        (e as { response?: { data?: { message?: string } } })?.response?.data?.message ??
          'Failed to start 2FA setup.'
      ),
  })

  const enableMutation = useMutation({
    mutationFn: () => TwoFactorApi.enable(code),
    onSuccess: (res) => {
      const d = res.data?.data ?? res.data
      const codes: string[] = d?.recovery_codes ?? []
      setRecoveryCodes(codes)
      setStep(3)
    },
    onError: (e: unknown) =>
      toast.error(
        (e as { response?: { data?: { message?: string } } })?.response?.data?.message ??
          'Invalid code. Please try again.'
      ),
  })

  // Trigger setup on mount
  useEffect(() => {
    setupMutation.mutate()
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  // Autofocus code input when arriving at step 2
  useEffect(() => {
    if (step === 2) {
      setTimeout(() => codeInputRef.current?.focus(), 50)
    }
  }, [step])

  const copyToClipboard = (text: string, label = 'Copied!') => {
    navigator.clipboard.writeText(text).then(() => toast.success(label))
  }

  const downloadRecoveryCodes = () => {
    const content = recoveryCodes.join('\n')
    const blob = new Blob([content], { type: 'text/plain' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = 'agio-recovery-codes.txt'
    a.click()
    URL.revokeObjectURL(url)
  }

  return (
    <div className="max-w-lg space-y-6">
      {/* Header */}
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Set up two-factor authentication</h1>
        <p className="text-sm text-muted mt-0.5">Follow the steps below to secure your account.</p>
      </div>

      {/* Step indicators */}
      <div className="flex items-center gap-2">
        {([1, 2, 3] as Step[]).map((s, i) => (
          <div key={s} className="flex items-center gap-2">
            <span
              className={`w-7 h-7 rounded-full flex items-center justify-center text-xs font-semibold transition-colors ${
                step === s
                  ? 'bg-ink text-white'
                  : step > s
                  ? 'bg-emerald text-white'
                  : 'bg-paper2 text-muted'
              }`}>
              {step > s ? (
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5">
                  <path d="M20 6L9 17l-5-5" />
                </svg>
              ) : (
                s
              )}
            </span>
            {i < 2 && <div className={`flex-1 h-0.5 w-8 rounded ${step > s ? 'bg-emerald' : 'bg-paper2'}`} />}
          </div>
        ))}
        <span className="ml-2 text-xs text-muted">
          {step === 1 ? 'Scan QR code' : step === 2 ? 'Confirm code' : 'Save recovery codes'}
        </span>
      </div>

      {/* Step 1 — QR scan */}
      {step === 1 && (
        <div className="bg-white border border-paper2 rounded-lg p-6 space-y-5">
          <div>
            <h2 className="font-display font-semibold mb-1">Scan with your authenticator app</h2>
            <p className="text-sm text-muted">
              Open Google Authenticator, Authy, or any compatible app and scan the QR code below.
            </p>
          </div>

          {setupMutation.isPending && (
            <div className="flex items-center justify-center h-48">
              <div className="animate-spin w-8 h-8 border-2 border-ink border-t-transparent rounded-full" />
            </div>
          )}

          {setupMutation.isError && (
            <div className="text-center space-y-3">
              <p className="text-sm text-brick">Failed to generate QR code.</p>
              <button
                onClick={() => setupMutation.mutate()}
                className="text-sm font-medium text-emerald hover:underline">
                Try again
              </button>
            </div>
          )}

          {setupData && (
            <>
              <div className="flex justify-center">
                {/* eslint-disable-next-line @next/next/no-img-element */}
                <img
                  src={setupData.qr_code}
                  alt="2FA QR code"
                  className="w-48 h-48 border border-paper2 rounded-lg p-2"
                />
              </div>

              <div>
                <p className="text-xs text-muted uppercase tracking-wide mb-1.5">Manual entry key</p>
                <div className="flex items-center gap-2 bg-paper border border-paper2 rounded-md px-3 py-2">
                  <code className="flex-1 text-sm font-mono tracking-widest text-ink break-all">
                    {setupData.manual_key}
                  </code>
                  <button
                    type="button"
                    onClick={() => copyToClipboard(setupData.manual_key, 'Key copied!')}
                    className="shrink-0 text-muted hover:text-ink transition-colors"
                    title="Copy key">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8">
                      <rect x="9" y="9" width="13" height="13" rx="2" />
                      <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1" />
                    </svg>
                  </button>
                </div>
              </div>

              <button
                onClick={() => setStep(2)}
                className="w-full bg-ink text-white font-medium text-sm py-3 rounded-md hover:bg-ink2 transition-colors">
                Next — Enter code
              </button>
            </>
          )}
        </div>
      )}

      {/* Step 2 — Confirm code */}
      {step === 2 && (
        <div className="bg-white border border-paper2 rounded-lg p-6 space-y-5">
          <div>
            <h2 className="font-display font-semibold mb-1">Enter the 6-digit code</h2>
            <p className="text-sm text-muted">
              Open your authenticator app and enter the current code for AGIO.
            </p>
          </div>

          <form
            onSubmit={(e) => {
              e.preventDefault()
              enableMutation.mutate()
            }}
            className="space-y-4">
            <div>
              <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Authentication code</label>
              <input
                ref={codeInputRef}
                type="text"
                inputMode="numeric"
                maxLength={6}
                value={code}
                onChange={(e) => setCode(e.target.value.replace(/\D/g, ''))}
                placeholder="000000"
                className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono tracking-widest text-center outline-none focus:border-gold"
              />
            </div>

            <div className="flex gap-3">
              <button
                type="button"
                onClick={() => setStep(1)}
                className="flex-1 border border-paper2 text-ink font-medium text-sm py-2.5 rounded-md hover:bg-paper transition-colors">
                Back
              </button>
              <button
                type="submit"
                disabled={enableMutation.isPending || code.length !== 6}
                className="flex-1 bg-ink text-white font-medium text-sm py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
                {enableMutation.isPending ? 'Verifying…' : 'Enable 2FA'}
              </button>
            </div>
          </form>
        </div>
      )}

      {/* Step 3 — Recovery codes */}
      {step === 3 && (
        <div className="bg-white border border-paper2 rounded-lg p-6 space-y-5">
          <div>
            <h2 className="font-display font-semibold mb-1">Save your recovery codes</h2>
            <div className="flex items-start gap-2 bg-amber-50 border border-amber-200 rounded-md p-3 mt-2">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#92400e" strokeWidth="2" className="mt-0.5 shrink-0">
                <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
                <line x1="12" y1="9" x2="12" y2="13"/>
                <line x1="12" y1="17" x2="12.01" y2="17"/>
              </svg>
              <p className="text-xs text-amber-800 leading-relaxed">
                <strong>Store these codes somewhere safe.</strong> They will not be shown again. Each code can be used once to access your account if you lose your authenticator device.
              </p>
            </div>
          </div>

          <div className="grid grid-cols-2 gap-2">
            {recoveryCodes.map((rc, i) => (
              <div key={i} className="bg-paper border border-paper2 rounded-md px-3 py-2 text-sm font-mono text-center tracking-wider">
                {rc}
              </div>
            ))}
          </div>

          <div className="flex gap-3">
            <button
              onClick={downloadRecoveryCodes}
              className="flex-1 border border-paper2 text-ink font-medium text-sm py-2.5 rounded-md hover:bg-paper transition-colors">
              Download as text
            </button>
            <button
              onClick={() => copyToClipboard(recoveryCodes.join('\n'), 'All codes copied!')}
              className="flex-1 border border-paper2 text-ink font-medium text-sm py-2.5 rounded-md hover:bg-paper transition-colors">
              Copy all
            </button>
          </div>

          <button
            onClick={() => router.push('/settings/security')}
            className="w-full bg-emerald text-white font-medium text-sm py-3 rounded-md hover:bg-emerald/90 transition-colors">
            Done — Go to security settings
          </button>
        </div>
      )}
    </div>
  )
}
