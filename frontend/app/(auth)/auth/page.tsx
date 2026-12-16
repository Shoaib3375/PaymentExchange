'use client'
import { useState } from 'react'
import { useRouter } from 'next/navigation'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import Link from 'next/link'
import { AuthApi } from '@/lib/api'
import { setToken } from '@/lib/api/http'
import { TwoFactorApi } from '@/lib/api/twoFactor'
import { useMarketTicker } from '@/lib/hooks'
import { formatTickerRate, tickerChange } from '@/lib/ticker'

type View = 'login' | 'register' | '2fa' | 'forgot-email' | 'forgot-otp' | 'forgot-reset' | 'forgot-done' | 'verify-email'

function scoreStrength(pw: string) {
  let s = 0
  if (pw.length >= 8) s++
  if (/[A-Z]/.test(pw)) s++
  if (/[0-9]/.test(pw)) s++
  if (/[^A-Za-z0-9]/.test(pw)) s++
  return s
}
const STRENGTH_COLORS = ['#E4E8DF', '#B14634', '#C9A227', '#1F7A5C', '#1F7A5C']
const STRENGTH_LABELS = ['Password strength', 'Weak', 'Fair', 'Good', 'Strong']

export default function AuthPage() {
  const router = useRouter()
  const qc = useQueryClient()
  const { data: tickerData } = useMarketTicker()
  const [view, setView] = useState<View>('login')
  const [loginMethod, setLoginMethod] = useState<'email' | 'phone'>('email')
  const [loginId, setLoginId] = useState('')
  const [loginPw, setLoginPw] = useState('')
  const [regName, setRegName] = useState('')
  const [regUsername, setRegUsername] = useState('')
  const [regEmail, setRegEmail] = useState('')
  const [regPhone, setRegPhone] = useState('')
  const [regPw, setRegPw] = useState('')
  const [regPwConfirm, setRegPwConfirm] = useState('')
  const [regCountry, setRegCountry] = useState('')
  const [regReferral, setRegReferral] = useState('')
  const [resetEmail, setResetEmail] = useState('')
  const [newPw, setNewPw] = useState('')
  const [newPwConfirm, setNewPwConfirm] = useState('')
  const [resetToken, setResetToken] = useState('')
  const [showPw, setShowPw] = useState(false)
  const pwScore = scoreStrength(regPw)

  // 2FA challenge state
  const [challengeToken, setChallengeToken] = useState('')
  const [twoFaCode, setTwoFaCode] = useState('')
  const [useRecovery, setUseRecovery] = useState(false)
  const [recoveryCode, setRecoveryCode] = useState('')

  const login = useMutation({
    mutationFn: () => AuthApi.login({ login: loginId, password: loginPw }),
    onSuccess: (res: any) => {
      if (res.data?.requires_2fa === true) {
        setChallengeToken(res.data.challenge_token ?? '')
        setView('2fa')
        return
      }
      const token = res.data?.token
      if (token) setToken(token)
      qc.removeQueries({ queryKey: ['me'] }) // drop the cached guest 401 so /me runs fresh
      const u = res.data?.user
      const isAdmin = u?.is_admin || u?.roles?.some?.((r: any) => ['super-admin', 'admin'].includes(r.name))
      router.push(isAdmin ? '/admin/dashboard' : '/dashboard')
    },
    onError: (e: unknown) => toast.error((e as { response?: { data?: { message?: string } } })?.response?.data?.message ?? 'Login failed'),
  })

  const verify2fa = useMutation({
    mutationFn: () =>
      useRecovery
        ? TwoFactorApi.recovery(challengeToken, recoveryCode)
        : TwoFactorApi.verify(challengeToken, twoFaCode),
    onSuccess: (res: any) => {
      const token = res.data?.token
      if (token) setToken(token)
      qc.removeQueries({ queryKey: ['me'] }) // drop the cached guest 401 so /me runs fresh
      const u = res.data?.user
      const isAdmin = u?.is_admin || u?.roles?.some((r: any) => ['super-admin', 'admin'].includes(r.name))
      router.push(isAdmin ? '/admin/dashboard' : '/dashboard')
    },
    onError: (e: unknown) =>
      toast.error((e as { response?: { data?: { message?: string } } })?.response?.data?.message ?? 'Invalid code'),
  })

  const register = useMutation({
    mutationFn: () => AuthApi.register({ name: regName, username: regUsername, email: regEmail, phone: regPhone, password: regPw, password_confirmation: regPwConfirm, country: regCountry, referral_code: regReferral || undefined }),
    onSuccess: (res: any) => {
      const token = res.data?.token
      if (token) setToken(token)
      setView('verify-email')
    },
    onError: (e: unknown) => toast.error((e as { response?: { data?: { message?: string } } })?.response?.data?.message ?? 'Registration failed'),
  })

  const forgotPw = useMutation({
    mutationFn: () => AuthApi.forgotPassword({ email: resetEmail }),
    onSuccess: () => setView('forgot-otp'),
    onError: () => toast.error('Failed to send reset email'),
  })

  const resetPw = useMutation({
    mutationFn: () => AuthApi.resetPassword({ token: resetToken, email: resetEmail, password: newPw, password_confirmation: newPwConfirm }),
    onSuccess: () => setView('forgot-done'),
    onError: () => toast.error('Password reset failed'),
  })

  const BrandPanel = () => (
    <div className="lg:col-span-2 bg-ink text-paper flex flex-col justify-between p-8 sm:p-12 relative overflow-hidden order-2 lg:order-1">
      <Link href="/" className="flex items-center gap-2 relative z-10">
        <span className="w-8 h-8 rounded-sm bg-ink2 flex items-center justify-center">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#C9A227" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"><path d="M7 8l-4 4 4 4M17 8l4 4-4 4M14 4l-4 16"/></svg>
        </span>
        <span className="font-display font-bold text-lg tracking-tight">AGIO</span>
      </Link>
      <div className="relative z-10 py-10 lg:py-0">
        <span className="stamp text-gold">Licensed money service business</span>
        <h1 className="font-display text-3xl sm:text-4xl font-semibold tracking-tight leading-tight mt-4 max-w-sm">Exchange at the rate on the board — every time.</h1>
        <p className="text-paper/60 mt-4 max-w-sm leading-relaxed">12 fiat and crypto currencies, fees shown before you confirm, and a ledger you can actually audit.</p>
        <div className="flex items-center gap-6 mt-8 text-xs font-mono text-paper/50">
          {['Bank-grade security', '2-minute setup'].map((t) => (
            <span key={t} className="flex items-center gap-1.5">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#1F7A5C" strokeWidth="2.2"><path d="M20 6L9 17l-5-5"/></svg>
              {t}
            </span>
          ))}
        </div>
      </div>
      {tickerData && tickerData.length > 0 && (
        <div className="relative z-10 bg-ink2 overflow-hidden rounded-lg -mx-2 sm:mx-0">
          <div className="ticker-track py-2.5">
            {[0, 1].map((i) => (
              <div key={i} className="flex items-center">
                {tickerData.map((t) => (
                  <span key={t.pair} className="tick">{t.pair} <b className={tickerChange(t.change_24h)?.color}>{formatTickerRate(t.rate)}</b></span>
                ))}
              </div>
            ))}
          </div>
        </div>
      )}
    </div>
  )

  return (
    <div className="min-h-screen grid grid-cols-1 lg:grid-cols-5">
      <BrandPanel />
      <div className="lg:col-span-3 flex items-center justify-center p-6 sm:p-12 order-1 lg:order-2">
        <div className="w-full max-w-sm">

          {/* Tabs */}
          {(view === 'login' || view === 'register') && (
            <div className="flex items-center gap-6 mb-8">
              {(['login', 'register'] as const).map((t) => (
                <button key={t} onClick={() => setView(t)}
                  className={`auth-tab ${view === t ? 'active' : ''}`}>
                  <span className="text-sm font-medium pb-2 block">{t === 'login' ? 'Log in' : 'Create account'}</span>
                  <span className={`block h-0.5 rounded-full transition-colors ${view === t ? 'bg-gold' : 'bg-transparent'}`} />
                </button>
              ))}
            </div>
          )}

          {/* LOGIN */}
          {view === 'login' && (
            <div>
              <h2 className="font-display text-xl font-semibold mb-1">Welcome back</h2>
              <p className="text-sm text-muted mb-6">Log in to manage your wallets and exchanges.</p>
              <div className="inline-flex bg-paper border border-paper2 rounded-md p-1 mb-5 text-sm">
                {(['email', 'phone'] as const).map((m) => (
                  <button key={m} onClick={() => setLoginMethod(m)}
                    className={`method-toggle px-4 py-1.5 rounded-[5px] font-medium ${loginMethod === m ? 'active' : ''}`}>
                    {m === 'email' ? 'Email' : 'Phone'}
                  </button>
                ))}
              </div>
              <form onSubmit={(e) => { e.preventDefault(); login.mutate() }} className="space-y-4">
                <div>
                  <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">{loginMethod === 'email' ? 'Email address' : 'Phone number'}</label>
                  <input type={loginMethod === 'email' ? 'email' : 'tel'} value={loginId} onChange={(e) => setLoginId(e.target.value)}
                    placeholder={loginMethod === 'email' ? 'you@example.com' : '+880 1XXX XXXXXX'}
                    className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
                </div>
                <div>
                  <div className="flex items-center justify-between mb-1.5">
                    <label className="text-xs text-muted uppercase tracking-wide">Password</label>
                    <button type="button" onClick={() => setView('forgot-email')} className="text-xs font-medium text-emerald hover:underline">Forgot password?</button>
                  </div>
                  <div className="relative">
                    <input type={showPw ? 'text' : 'password'} value={loginPw} onChange={(e) => setLoginPw(e.target.value)}
                      placeholder="••••••••" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold pr-10" />
                    <button type="button" onClick={() => setShowPw((s) => !s)} className="absolute right-3 top-1/2 -translate-y-1/2 text-muted">
                      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                  </div>
                </div>
                <button type="submit" disabled={login.isPending}
                  className="w-full bg-ink text-white font-medium text-sm py-3 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
                  {login.isPending ? 'Logging in…' : 'Log in'}
                </button>
              </form>
              <p className="text-center text-sm text-muted mt-6">Don&apos;t have an account? <button onClick={() => setView('register')} className="text-emerald font-medium hover:underline">Create one</button></p>
              <p className="text-center text-xs text-muted mt-3">Prefer not to sign up? <Link href="/#hero" className="text-gold hover:underline">Exchange as a guest</Link> instead.</p>
            </div>
          )}

          {/* REGISTER */}
          {view === 'register' && (
            <div>
              <h2 className="font-display text-xl font-semibold mb-1">Create your account</h2>
              <p className="text-sm text-muted mb-6">Takes about two minutes.</p>
              <form onSubmit={(e) => { e.preventDefault(); if (regPw !== regPwConfirm) { toast.error('Passwords do not match'); return; } register.mutate() }} className="space-y-4">
                <div>
                  <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Full name</label>
                  <input type="text" value={regName} onChange={(e) => setRegName(e.target.value)} placeholder="Your full name" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
                </div>
                <div>
                  <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Username</label>
                  <input type="text" value={regUsername} onChange={(e) => setRegUsername(e.target.value)} placeholder="Choose a username" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono outline-none focus:border-gold" />
                </div>
                <div>
                  <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Email address</label>
                  <input type="email" value={regEmail} onChange={(e) => setRegEmail(e.target.value)} placeholder="you@example.com" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
                </div>
                <div>
                  <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Phone number</label>
                  <input type="tel" value={regPhone} onChange={(e) => setRegPhone(e.target.value)} placeholder="+880 1XXX XXXXXX" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono outline-none focus:border-gold" />
                </div>
                <div>
                  <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Country</label>
                  <input type="text" value={regCountry} onChange={(e) => setRegCountry(e.target.value)} placeholder="e.g. Bangladesh" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
                </div>
                <div className="grid grid-cols-2 gap-3">
                  <div>
                    <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Password</label>
                    <input type="password" value={regPw} onChange={(e) => setRegPw(e.target.value)} placeholder="••••••••" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
                  </div>
                  <div>
                    <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Confirm</label>
                    <input type="password" value={regPwConfirm} onChange={(e) => setRegPwConfirm(e.target.value)} placeholder="••••••••" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
                  </div>
                </div>
                <div>
                  <div className="strength-bar"><div className="strength-fill" style={{ width: `${[0,25,55,80,100][pwScore]}%`, backgroundColor: STRENGTH_COLORS[pwScore] }} /></div>
                  <p className="text-[11px] text-muted mt-1">{STRENGTH_LABELS[pwScore]}</p>
                </div>
                <div>
                  <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Referral code <span className="normal-case text-muted/70">(optional)</span></label>
                  <input type="text" value={regReferral} onChange={(e) => setRegReferral(e.target.value)} placeholder="e.g. AGIO-FRIEND24" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono outline-none focus:border-gold" />
                </div>
                <button type="submit" disabled={register.isPending}
                  className="w-full bg-emerald text-white font-medium text-sm py-3 rounded-md hover:bg-emerald/90 transition-colors disabled:opacity-60">
                  {register.isPending ? 'Creating account…' : 'Create account'}
                </button>
                <p className="text-[11px] text-muted text-center leading-relaxed">
                  By creating an account, you agree to our{' '}
                  <Link href="/terms" target="_blank" className="text-emerald hover:underline font-medium">Terms &amp; Conditions</Link>
                  {' '}and{' '}
                  <Link href="/privacy" target="_blank" className="text-emerald hover:underline font-medium">Privacy Policy</Link>.
                </p>
              </form>
              <p className="text-center text-sm text-muted mt-6">Already have an account? <button onClick={() => setView('login')} className="text-emerald font-medium hover:underline">Log in</button></p>
            </div>
          )}

          {/* FORGOT EMAIL */}
          {view === 'forgot-email' && (
            <div>
              <button onClick={() => setView('login')} className="flex items-center gap-1.5 text-xs text-muted hover:text-ink mb-5">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M15 18l-6-6 6-6"/></svg> Back to login
              </button>
              <h2 className="font-display text-xl font-semibold mb-1">Reset your password</h2>
              <p className="text-sm text-muted mb-6">We&apos;ll send a reset link to your email.</p>
              <div className="space-y-4">
                <div>
                  <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Email address</label>
                  <input type="email" value={resetEmail} onChange={(e) => setResetEmail(e.target.value)} placeholder="you@example.com" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
                </div>
                <button onClick={() => forgotPw.mutate()} disabled={forgotPw.isPending}
                  className="w-full bg-ink text-white font-medium text-sm py-3 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
                  {forgotPw.isPending ? 'Sending…' : 'Send reset link'}
                </button>
              </div>
            </div>
          )}

          {/* FORGOT OTP */}
          {view === 'forgot-otp' && (
            <div>
              <button onClick={() => setView('forgot-email')} className="flex items-center gap-1.5 text-xs text-muted hover:text-ink mb-5">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M15 18l-6-6 6-6"/></svg> Back
              </button>
              <h2 className="font-display text-xl font-semibold mb-1">Enter the code</h2>
              <p className="text-sm text-muted mb-6">We sent a reset token to {resetEmail}.</p>
              <div className="space-y-4">
                <div>
                  <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Reset token</label>
                  <input type="text" value={resetToken} onChange={(e) => setResetToken(e.target.value)} placeholder="Paste token from email" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono outline-none focus:border-gold" />
                </div>
                <button onClick={() => setView('forgot-reset')} className="w-full bg-ink text-white font-medium text-sm py-3 rounded-md hover:bg-ink2 transition-colors">Continue</button>
              </div>
            </div>
          )}

          {/* FORGOT RESET */}
          {view === 'forgot-reset' && (
            <div>
              <h2 className="font-display text-xl font-semibold mb-1">Set a new password</h2>
              <p className="text-sm text-muted mb-6">Choose something you haven&apos;t used before.</p>
              <div className="space-y-4">
                <div>
                  <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">New password</label>
                  <input type="password" value={newPw} onChange={(e) => setNewPw(e.target.value)} placeholder="••••••••" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
                  <div className="strength-bar mt-2"><div className="strength-fill" style={{ width: `${[0,25,55,80,100][scoreStrength(newPw)]}%`, backgroundColor: STRENGTH_COLORS[scoreStrength(newPw)] }} /></div>
                </div>
                <div>
                  <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Confirm new password</label>
                  <input type="password" value={newPwConfirm} onChange={(e) => setNewPwConfirm(e.target.value)} placeholder="••••••••" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
                </div>
                <button onClick={() => { if (newPw !== newPwConfirm) { toast.error('Passwords do not match'); return; } resetPw.mutate() }} disabled={resetPw.isPending}
                  className="w-full bg-emerald text-white font-medium text-sm py-3 rounded-md hover:bg-emerald/90 transition-colors disabled:opacity-60">
                  {resetPw.isPending ? 'Resetting…' : 'Reset password'}
                </button>
              </div>
            </div>
          )}

          {/* FORGOT DONE */}
          {view === 'forgot-done' && (
            <div className="text-center py-6">
              <span className="w-12 h-12 rounded-full bg-emerald/15 text-emerald flex items-center justify-center mx-auto mb-4">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2"><path d="M20 6L9 17l-5-5"/></svg>
              </span>
              <h2 className="font-display text-xl font-semibold mb-1">Password updated</h2>
              <p className="text-sm text-muted mb-6">You can now log in with your new password.</p>
              <button onClick={() => setView('login')} className="w-full bg-ink text-white font-medium text-sm py-3 rounded-md hover:bg-ink2 transition-colors">Back to login</button>
            </div>
          )}

          {/* 2FA CHALLENGE */}
          {view === '2fa' && (
            <div className="text-center space-y-6">
              {/* Icon */}
              <div className="w-14 h-14 rounded-xl bg-paper2 flex items-center justify-center mx-auto">
                <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8">
                  <rect x="5" y="2" width="14" height="20" rx="2"/>
                  <path d="M12 18h.01M9 7h6M9 11h6"/>
                </svg>
              </div>

              <div>
                <h2 className="font-display text-xl font-semibold mb-1">
                  {useRecovery ? 'Use Recovery Code' : 'Verify Your Identity'}
                </h2>
                <p className="text-sm text-muted">
                  {useRecovery
                    ? 'Enter one of your saved recovery codes'
                    : 'Enter the 6-digit code from your authenticator app'}
                </p>
              </div>

              <form
                onSubmit={(e) => { e.preventDefault(); verify2fa.mutate() }}
                className="space-y-5"
              >
                {!useRecovery ? (
                  <div>
                    <p className="text-xs text-muted mb-3">Enter your one-time code*</p>
                    {/* Individual digit boxes */}
                    <div className="flex gap-2.5 justify-center">
                      {Array.from({ length: 6 }).map((_, i) => (
                        <input
                          key={i}
                          id={`otp-${i}`}
                          type="text"
                          inputMode="numeric"
                          maxLength={1}
                          autoFocus={i === 0}
                          value={twoFaCode[i] ?? ''}
                          onKeyDown={(e) => {
                            if (e.key === 'Backspace') {
                              e.preventDefault()
                              if (twoFaCode[i]) {
                                setTwoFaCode(twoFaCode.slice(0, i) + '' + twoFaCode.slice(i + 1))
                              } else if (i > 0) {
                                document.getElementById(`otp-${i - 1}`)?.focus()
                                setTwoFaCode(twoFaCode.slice(0, i - 1) + '' + twoFaCode.slice(i))
                              }
                            }
                            if (e.key === 'ArrowLeft' && i > 0) document.getElementById(`otp-${i - 1}`)?.focus()
                            if (e.key === 'ArrowRight' && i < 5) document.getElementById(`otp-${i + 1}`)?.focus()
                          }}
                          onChange={(e) => {
                            const ch = e.target.value.replace(/\D/g, '').slice(-1)
                            if (!ch) return
                            const next = twoFaCode.slice(0, i) + ch + twoFaCode.slice(i + 1)
                            setTwoFaCode(next)
                            if (i < 5) setTimeout(() => document.getElementById(`otp-${i + 1}`)?.focus(), 0)
                          }}
                          onPaste={(e) => {
                            const pasted = e.clipboardData.getData('text').replace(/\D/g, '').slice(0, 6)
                            if (pasted) {
                              setTwoFaCode(pasted)
                              document.getElementById(`otp-${Math.min(pasted.length, 5)}`)?.focus()
                            }
                            e.preventDefault()
                          }}
                          className="w-11 text-center text-xl font-mono font-bold border-2 border-paper2 rounded-md outline-none focus:border-gold transition-colors bg-white"
                          style={{ height: '3.25rem' }}
                        />
                      ))}
                    </div>
                  </div>
                ) : (
                  <div>
                    <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Recovery code</label>
                    <input
                      type="text"
                      autoFocus
                      value={recoveryCode}
                      onChange={(e) => setRecoveryCode(e.target.value)}
                      placeholder="XXXX-XXXX-XXXX"
                      className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono text-center outline-none focus:border-gold"
                    />
                  </div>
                )}

                <button
                  type="submit"
                  disabled={verify2fa.isPending || (!useRecovery && twoFaCode.replace(/\s/g, '').length !== 6) || (useRecovery && !recoveryCode)}
                  className="w-full bg-ink text-white font-medium text-sm py-3 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60 flex items-center justify-center gap-2"
                >
                  {verify2fa.isPending && <span className="w-4 h-4 rounded-full border-2 border-white border-t-transparent animate-spin" />}
                  Continue
                </button>
              </form>

              <div className="flex flex-col items-center gap-2">
                <button
                  type="button"
                  onClick={() => { setUseRecovery(v => !v); setTwoFaCode(''); setRecoveryCode('') }}
                  className="text-xs font-medium text-emerald hover:underline"
                >
                  {useRecovery ? 'Use authenticator app instead' : 'Use recovery code instead'}
                </button>
                <button
                  onClick={() => { setView('login'); setChallengeToken(''); setTwoFaCode(''); setRecoveryCode(''); setUseRecovery(false) }}
                  className="text-xs text-muted hover:text-ink transition-colors"
                >
                  ← Back to login
                </button>
              </div>
            </div>
          )}

          {/* VERIFY EMAIL */}
          {view === 'verify-email' && (
            <div className="text-center py-6">
              <span className="w-12 h-12 rounded-full bg-gold/15 text-goldDark flex items-center justify-center mx-auto mb-4">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/></svg>
              </span>
              <h2 className="font-display text-xl font-semibold mb-1">Check your email</h2>
              <p className="text-sm text-muted mb-1">We sent a verification link to</p>
              <p className="text-sm font-mono text-ink mb-6">{regEmail}</p>
              <p className="text-xs text-muted mb-6 max-w-xs mx-auto leading-relaxed">Click the link to activate your account. You can start KYC as soon as you&apos;re verified.</p>
              <button onClick={() => setView('login')} className="w-full border border-ink/20 text-sm font-medium py-3 rounded-md hover:bg-ink hover:text-white transition-colors">Back to login</button>
            </div>
          )}

        </div>
      </div>
    </div>
  )
}
