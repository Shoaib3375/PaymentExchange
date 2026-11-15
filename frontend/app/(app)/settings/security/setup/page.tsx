'use client'
import { useState, useEffect, useRef } from 'react'
import { useRouter } from 'next/navigation'
import { useMutation } from '@tanstack/react-query'
import { toast } from 'sonner'
import Link from 'next/link'
import { TwoFactorApi } from '@/lib/api/twoFactor'

type Step = 'scan' | 'verify' | 'codes'

interface SetupData {
  qr_code: string
  manual_key: string
  issuer: string
  expires_in: number
}

// ── Individual OTP digit boxes ────────────────────────────────────────────────
function OtpInput({ value, onChange, autoFocus }: { value: string; onChange: (v: string) => void; autoFocus?: boolean }) {
  const inputs = useRef<(HTMLInputElement | null)[]>([])

  const focus = (i: number) => inputs.current[i]?.focus()

  useEffect(() => {
    if (autoFocus) setTimeout(() => focus(0), 50)
  }, [autoFocus])

  const handleKeyDown = (i: number, e: React.KeyboardEvent<HTMLInputElement>) => {
    if (e.key === 'Backspace') {
      e.preventDefault()
      if (value[i]) {
        onChange(value.slice(0, i) + '' + value.slice(i + 1))
      } else if (i > 0) {
        focus(i - 1)
        onChange(value.slice(0, i - 1) + '' + value.slice(i))
      }
    }
    if (e.key === 'ArrowLeft' && i > 0) focus(i - 1)
    if (e.key === 'ArrowRight' && i < 5) focus(i + 1)
  }

  const handleChange = (i: number, e: React.ChangeEvent<HTMLInputElement>) => {
    const ch = e.target.value.replace(/\D/g, '').slice(-1)
    if (!ch) return
    const next = value.slice(0, i) + ch + value.slice(i + 1)
    onChange(next)
    if (i < 5) setTimeout(() => focus(i + 1), 0)
  }

  const handlePaste = (e: React.ClipboardEvent) => {
    const pasted = e.clipboardData.getData('text').replace(/\D/g, '').slice(0, 6)
    if (pasted) {
      onChange(pasted)
      focus(Math.min(pasted.length, 5))
    }
    e.preventDefault()
  }

  return (
    <div className="flex gap-2.5 justify-center" onPaste={handlePaste}>
      {Array.from({ length: 6 }).map((_, i) => (
        <input
          key={i}
          ref={el => { inputs.current[i] = el }}
          type="text"
          inputMode="numeric"
          maxLength={1}
          value={value[i] ?? ''}
          onKeyDown={e => handleKeyDown(i, e)}
          onChange={e => handleChange(i, e)}
          onClick={() => focus(i)}
          className="w-11 h-13 text-center text-xl font-mono font-bold border-2 border-paper2 rounded-md outline-none focus:border-gold transition-colors bg-white"
          style={{ height: '3.25rem' }}
        />
      ))}
    </div>
  )
}

// ── Step indicators ───────────────────────────────────────────────────────────
const STEPS: { id: Step; label: string }[] = [
  { id: 'scan', label: 'Scan' },
  { id: 'verify', label: 'Verify' },
  { id: 'codes', label: 'Save codes' },
]

function StepBar({ current }: { current: Step }) {
  const idx = STEPS.findIndex(s => s.id === current)
  return (
    <div className="flex items-center gap-2 mb-6">
      {STEPS.map((s, i) => {
        const done = i < idx
        const active = i === idx
        return (
          <div key={s.id} className="flex items-center flex-1 last:flex-none">
            <div className="flex items-center gap-2">
              <span className={`w-7 h-7 rounded-full flex items-center justify-center text-xs font-semibold transition-colors shrink-0 ${
                done ? 'bg-emerald text-white' : active ? 'bg-ink text-white' : 'bg-paper2 text-muted'
              }`}>
                {done
                  ? <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="3"><path d="M20 6L9 17l-5-5"/></svg>
                  : i + 1}
              </span>
              <span className={`text-xs font-medium hidden sm:inline ${active ? 'text-ink' : 'text-muted'}`}>
                {s.label}
              </span>
            </div>
            {i < STEPS.length - 1 && (
              <div className={`flex-1 h-px mx-3 ${done ? 'bg-emerald/40' : 'bg-paper2'}`} />
            )}
          </div>
        )
      })}
    </div>
  )
}

// ── Copyable field ────────────────────────────────────────────────────────────
function CopyField({ value, label }: { value: string; label: string }) {
  const [copied, setCopied] = useState(false)
  const copy = () => {
    navigator.clipboard.writeText(value).then(() => {
      setCopied(true)
      setTimeout(() => setCopied(false), 2000)
    })
  }
  return (
    <div>
      <p className="text-xs text-muted uppercase tracking-wide mb-1.5">{label}</p>
      <div className="flex items-center gap-2 bg-paper border border-paper2 rounded-md px-3 py-2.5">
        <code className="flex-1 text-sm font-mono tracking-widest text-ink break-all">{value}</code>
        <button type="button" onClick={copy} className="shrink-0 text-muted hover:text-gold transition-colors" title="Copy">
          {copied
            ? <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" className="text-emerald"><path d="M20 6L9 17l-5-5"/></svg>
            : <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
          }
        </button>
      </div>
    </div>
  )
}

// ── Page ──────────────────────────────────────────────────────────────────────
export default function TwoFactorSetupPage() {
  const router = useRouter()
  const [step, setStep] = useState<Step>('scan')
  const [setupData, setSetupData] = useState<SetupData | null>(null)
  const [code, setCode] = useState('')
  const [recoveryCodes, setRecoveryCodes] = useState<string[]>([])
  const [savedChecked, setSavedChecked] = useState(false)

  const setupMutation = useMutation({
    mutationFn: () => TwoFactorApi.setup(),
    onSuccess: res => setSetupData(res.data?.data ?? res.data),
    onError: (e: any) => toast.error(e?.response?.data?.message ?? 'Failed to start 2FA setup.'),
  })

  const enableMutation = useMutation({
    mutationFn: () => TwoFactorApi.enable(code.replace(/\s/g, '')),
    onSuccess: res => {
      const d = res.data?.data ?? res.data
      setRecoveryCodes(d?.recovery_codes ?? [])
      setStep('codes')
    },
    onError: (e: any) => {
      toast.error(e?.response?.data?.message ?? 'Invalid code — try again.')
      setCode('')
    },
  })

  useEffect(() => { setupMutation.mutate() }, []) // eslint-disable-line

  const downloadCodes = () => {
    const blob = new Blob([recoveryCodes.join('\n')], { type: 'text/plain' })
    const a = document.createElement('a')
    a.href = URL.createObjectURL(blob)
    a.download = 'paymentexchange-recovery-codes.txt'
    a.click()
  }

  const copyCodes = () =>
    navigator.clipboard.writeText(recoveryCodes.join('\n')).then(() => toast.success('All codes copied!'))

  return (
    <div className="max-w-2xl space-y-6">
      {/* Header */}
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Set up two-factor authentication</h1>
        <p className="text-sm text-muted mt-0.5">Follow the steps below to protect your account with an authenticator app.</p>
      </div>

      <StepBar current={step} />

      {/* ── SCAN ───────────────────────────────────────────────────────────── */}
      {step === 'scan' && (
        <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
          <div className="grid md:grid-cols-[1fr_1.2fr]">
            {/* Left — QR */}
            <div className="bg-paper flex flex-col items-center justify-center p-8 gap-4 border-b md:border-b-0 md:border-r border-paper2">
              {setupMutation.isPending && (
                <div className="w-10 h-10 rounded-full border-2 border-ink border-t-transparent animate-spin" />
              )}
              {setupMutation.isError && (
                <div className="text-center space-y-2">
                  <p className="text-sm text-brick">Failed to generate QR code.</p>
                  <button onClick={() => setupMutation.mutate()} className="text-sm font-medium text-emerald hover:underline">
                    Try again
                  </button>
                </div>
              )}
              {setupData && (
                <>
                  {/* QR with corner-bracket frame */}
                  <div className="relative p-1.5">
                    <span className="absolute top-0 left-0 w-4 h-4 border-t-2 border-l-2 border-gold rounded-tl" />
                    <span className="absolute top-0 right-0 w-4 h-4 border-t-2 border-r-2 border-gold rounded-tr" />
                    <span className="absolute bottom-0 left-0 w-4 h-4 border-b-2 border-l-2 border-gold rounded-bl" />
                    <span className="absolute bottom-0 right-0 w-4 h-4 border-b-2 border-r-2 border-gold rounded-br" />
                    {/* eslint-disable-next-line @next/next/no-img-element */}
                    <img
                      src={setupData.qr_code}
                      alt="2FA QR code"
                      className="w-44 h-44 bg-white rounded p-1.5 block"
                    />
                    {/* Scanline */}
                    <span className="absolute left-1.5 right-1.5 h-0.5 bg-gradient-to-r from-transparent via-gold to-transparent opacity-70 animate-scanline pointer-events-none" />
                  </div>
                  <p className="text-xs text-muted text-center">Scan with Google Authenticator, Authy, or any TOTP app</p>
                </>
              )}
            </div>

            {/* Right — instructions + key + next */}
            <div className="p-8 flex flex-col justify-between gap-6">
              <div className="space-y-4">
                <div>
                  <h2 className="font-display font-semibold text-lg mb-1">2FA Setup</h2>
                  <p className="text-sm text-muted">Scan the QR code with your authenticator app, then verify to enable.</p>
                </div>

                <ol className="space-y-2 text-sm text-muted">
                  <li className="flex items-start gap-2.5">
                    <span className="shrink-0 w-5 h-5 rounded-full bg-paper2 text-xs font-semibold flex items-center justify-center mt-0.5">1</span>
                    Install <strong className="text-ink">Google Authenticator</strong>, Authy, or any RFC 6238 app
                  </li>
                  <li className="flex items-start gap-2.5">
                    <span className="shrink-0 w-5 h-5 rounded-full bg-paper2 text-xs font-semibold flex items-center justify-center mt-0.5">2</span>
                    Scan the QR code — or enter the key below manually
                  </li>
                  <li className="flex items-start gap-2.5">
                    <span className="shrink-0 w-5 h-5 rounded-full bg-paper2 text-xs font-semibold flex items-center justify-center mt-0.5">3</span>
                    Enter the 6-digit code to confirm and activate
                  </li>
                </ol>

                {setupData && <CopyField value={setupData.manual_key} label="Setup Key (manual entry)" />}
              </div>

              <div className="flex gap-3">
                <Link
                  href="/settings/security"
                  className="flex-1 text-center border border-paper2 text-ink font-medium text-sm py-2.5 rounded-md hover:bg-paper transition-colors"
                >
                  Cancel
                </Link>
                <button
                  disabled={!setupData}
                  onClick={() => setStep('verify')}
                  className="flex-1 bg-ink text-white font-medium text-sm py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-40"
                >
                  Next — Verify
                </button>
              </div>
            </div>
          </div>
        </div>
      )}

      {/* ── VERIFY ─────────────────────────────────────────────────────────── */}
      {step === 'verify' && (
        <div className="bg-white border border-paper2 rounded-lg p-8 max-w-md mx-auto text-center space-y-6">
          {/* Icon */}
          <div className="w-14 h-14 rounded-xl bg-paper2 flex items-center justify-center mx-auto">
            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8">
              <rect x="5" y="2" width="14" height="20" rx="2"/>
              <path d="M12 18h.01M9 7h6M9 11h6"/>
            </svg>
          </div>

          <div>
            <h2 className="font-display font-semibold text-xl mb-1">Verify Your Identity</h2>
            <p className="text-sm text-muted">Enter the 6-digit code from your authenticator app</p>
          </div>

          <form
            onSubmit={e => { e.preventDefault(); enableMutation.mutate() }}
            className="space-y-6"
          >
            <div>
              <p className="text-xs text-muted mb-3">Enter your one-time code</p>
              <OtpInput value={code} onChange={setCode} autoFocus />
            </div>

            <div className="flex gap-3">
              <button
                type="button"
                onClick={() => { setStep('scan'); setCode('') }}
                className="flex-1 border border-paper2 text-ink font-medium text-sm py-2.5 rounded-md hover:bg-paper transition-colors"
              >
                Back
              </button>
              <button
                type="submit"
                disabled={enableMutation.isPending || code.replace(/\s/g, '').length !== 6}
                className="flex-1 bg-ink text-white font-medium text-sm py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60 flex items-center justify-center gap-2"
              >
                {enableMutation.isPending && <span className="w-4 h-4 rounded-full border-2 border-white border-t-transparent animate-spin" />}
                Continue
              </button>
            </div>
          </form>

          <button
            type="button"
            onClick={() => setStep('scan')}
            className="text-xs text-muted hover:text-gold transition-colors"
          >
            Can&apos;t scan the barcode?
          </button>
        </div>
      )}

      {/* ── RECOVERY CODES ─────────────────────────────────────────────────── */}
      {step === 'codes' && (
        <div className="bg-white border border-paper2 rounded-lg p-6 space-y-5">
          {/* Success */}
          <div className="flex items-center gap-3 bg-emerald/10 border border-emerald/20 rounded-md p-3">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" className="text-emerald shrink-0">
              <path d="M20 6L9 17l-5-5"/>
            </svg>
            <p className="text-sm font-medium text-emerald">Two-factor authentication is now enabled!</p>
          </div>

          <div>
            <h2 className="font-display font-semibold mb-1">Save your recovery codes</h2>
            <div className="flex items-start gap-2 bg-amber-50 border border-amber-200 rounded-md p-3 mt-2">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#92400e" strokeWidth="2" className="mt-0.5 shrink-0">
                <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
                <line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>
              </svg>
              <p className="text-xs text-amber-800 leading-relaxed">
                <strong>These codes will not be shown again.</strong> Each can be used once if you lose your authenticator. Store them somewhere safe.
              </p>
            </div>
          </div>

          {/* Codes grid */}
          <div className="grid grid-cols-2 gap-2">
            {recoveryCodes.map((rc, i) => (
              <div key={i} className="bg-paper border border-paper2 rounded-md px-3 py-2 text-sm font-mono text-center tracking-wider">
                {rc}
              </div>
            ))}
          </div>

          <div className="flex gap-3">
            <button
              onClick={downloadCodes}
              className="flex-1 flex items-center justify-center gap-1.5 border border-paper2 text-ink font-medium text-sm py-2.5 rounded-md hover:bg-paper transition-colors"
            >
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
              Download
            </button>
            <button
              onClick={copyCodes}
              className="flex-1 flex items-center justify-center gap-1.5 border border-paper2 text-ink font-medium text-sm py-2.5 rounded-md hover:bg-paper transition-colors"
            >
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
              Copy all
            </button>
          </div>

          <label className="flex items-center gap-3 cursor-pointer select-none">
            <input
              type="checkbox"
              checked={savedChecked}
              onChange={e => setSavedChecked(e.target.checked)}
              className="w-4 h-4 rounded border-paper2 accent-emerald"
            />
            <span className="text-sm text-muted">I have saved my recovery codes in a secure place</span>
          </label>

          <button
            disabled={!savedChecked}
            onClick={() => router.push('/settings/security')}
            className="w-full bg-ink text-white font-medium text-sm py-3 rounded-md hover:bg-ink2 transition-colors disabled:opacity-40"
          >
            Done — Back to security settings
          </button>
        </div>
      )}

      <style jsx global>{`
        @keyframes scanline {
          0%,100% { top: 6px; }
          50%     { top: calc(100% - 6px); }
        }
        .animate-scanline {
          position: absolute;
          animation: scanline 2.5s ease-in-out infinite;
        }
      `}</style>
    </div>
  )
}
