'use client'
import { useState } from 'react'
import { useRouter } from 'next/navigation'
import { useMutation } from '@tanstack/react-query'
import { toast } from 'sonner'
import Link from 'next/link'
import { TwoFactorApi } from '@/lib/api/twoFactor'

export default function DisableTwoFactorPage() {
  const router = useRouter()
  const [mode, setMode] = useState<'totp' | 'recovery_code'>('totp')
  const [password, setPassword] = useState('')
  const [code, setCode] = useState('')
  const [recoveryCode, setRecoveryCode] = useState('')

  const disable = useMutation({
    mutationFn: () =>
      TwoFactorApi.disable(
        password,
        mode === 'totp' ? code : recoveryCode,
        mode
      ),
    onSuccess: () => {
      toast.success('Two-factor authentication disabled.')
      router.push('/settings/security')
    },
    onError: (e: unknown) =>
      toast.error(
        (e as { response?: { data?: { message?: string } } })?.response?.data?.message ??
          'Failed to disable 2FA. Please check your credentials.'
      ),
  })

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault()
    disable.mutate()
  }

  return (
    <div className="max-w-md space-y-6">
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Disable Two-Factor Authentication</h1>
        <p className="text-sm text-muted mt-0.5">
          Confirm your identity to remove the extra security layer from your account.
        </p>
      </div>

      <div className="bg-amber-50 border border-amber-200 rounded-lg px-4 py-3">
        <p className="text-sm text-amber-800">
          <strong>Warning:</strong> Disabling 2FA will make your account less secure.
        </p>
      </div>

      <div className="bg-white border border-paper2 rounded-lg p-6">
        <form onSubmit={handleSubmit} className="space-y-4">
          {/* Password — always required */}
          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Account password</label>
            <input
              type="password"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              placeholder="••••••••"
              autoComplete="current-password"
              className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold"
            />
          </div>

          {/* TOTP code */}
          {mode === 'totp' && (
            <div>
              <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">
                Authenticator code
              </label>
              <input
                type="text"
                inputMode="numeric"
                maxLength={6}
                value={code}
                onChange={(e) => setCode(e.target.value.replace(/\D/g, ''))}
                placeholder="000000"
                className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono tracking-widest text-center outline-none focus:border-gold"
              />
            </div>
          )}

          {/* Recovery code */}
          {mode === 'recovery_code' && (
            <div>
              <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Recovery code</label>
              <input
                type="text"
                value={recoveryCode}
                onChange={(e) => setRecoveryCode(e.target.value)}
                placeholder="XXXX-XXXX-XXXX"
                className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono outline-none focus:border-gold"
              />
            </div>
          )}

          {/* Toggle mode */}
          <button
            type="button"
            onClick={() => {
              setMode((m) => (m === 'totp' ? 'recovery_code' : 'totp'))
              setCode('')
              setRecoveryCode('')
            }}
            className="text-xs font-medium text-emerald hover:underline">
            {mode === 'totp' ? 'Use recovery code instead' : 'Use authenticator app instead'}
          </button>

          <div className="flex gap-3 pt-2">
            <Link
              href="/settings/security"
              className="flex-1 text-center border border-paper2 text-ink font-medium text-sm py-2.5 rounded-md hover:bg-paper transition-colors">
              Cancel
            </Link>
            <button
              type="submit"
              disabled={disable.isPending || !password || (mode === 'totp' ? code.length !== 6 : !recoveryCode)}
              className="flex-1 bg-brick text-white font-medium text-sm py-2.5 rounded-md hover:bg-brick/90 transition-colors disabled:opacity-60">
              {disable.isPending ? 'Disabling…' : 'Disable 2FA'}
            </button>
          </div>
        </form>
      </div>
    </div>
  )
}
