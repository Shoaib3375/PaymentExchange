'use client'
import { useState } from 'react'
import { useRouter } from 'next/navigation'
import { useMutation } from '@tanstack/react-query'
import { toast } from 'sonner'
import Link from 'next/link'
import { TwoFactorApi } from '@/lib/api/twoFactor'

export default function RegenerateRecoveryCodesPage() {
  const router = useRouter()
  const [password, setPassword] = useState('')
  const [code, setCode] = useState('')
  const [newCodes, setNewCodes] = useState<string[]>([])

  const regenerate = useMutation({
    mutationFn: () => TwoFactorApi.regenerateRecoveryCodes(password, code),
    onSuccess: (res) => {
      const d = res.data?.data ?? res.data
      setNewCodes(d?.recovery_codes ?? [])
      toast.success('Recovery codes regenerated.')
    },
    onError: (e: unknown) =>
      toast.error(
        (e as { response?: { data?: { message?: string } } })?.response?.data?.message ??
          'Failed to regenerate codes.'
      ),
  })

  const copyToClipboard = (text: string) => {
    navigator.clipboard.writeText(text).then(() => toast.success('All codes copied!'))
  }

  const download = () => {
    const blob = new Blob([newCodes.join('\n')], { type: 'text/plain' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = 'agio-recovery-codes.txt'
    a.click()
    URL.revokeObjectURL(url)
  }

  if (newCodes.length > 0) {
    return (
      <div className="max-w-md space-y-6">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">New recovery codes</h1>
          <p className="text-sm text-muted mt-0.5">Your old codes are now invalid. Store these somewhere safe.</p>
        </div>

        <div className="bg-amber-50 border border-amber-200 rounded-lg px-4 py-3">
          <p className="text-sm text-amber-800">
            <strong>These codes will not be shown again.</strong> Download or copy them now.
          </p>
        </div>

        <div className="bg-white border border-paper2 rounded-lg p-6 space-y-4">
          <div className="grid grid-cols-2 gap-2">
            {newCodes.map((rc, i) => (
              <div key={i} className="bg-paper border border-paper2 rounded-md px-3 py-2 text-sm font-mono text-center tracking-wider">
                {rc}
              </div>
            ))}
          </div>

          <div className="flex gap-3">
            <button
              onClick={download}
              className="flex-1 border border-paper2 text-ink font-medium text-sm py-2.5 rounded-md hover:bg-paper transition-colors">
              Download as text
            </button>
            <button
              onClick={() => copyToClipboard(newCodes.join('\n'))}
              className="flex-1 border border-paper2 text-ink font-medium text-sm py-2.5 rounded-md hover:bg-paper transition-colors">
              Copy all
            </button>
          </div>

          <button
            onClick={() => router.push('/settings/security')}
            className="w-full bg-emerald text-white font-medium text-sm py-3 rounded-md hover:bg-emerald/90 transition-colors">
            Done
          </button>
        </div>
      </div>
    )
  }

  return (
    <div className="max-w-md space-y-6">
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Regenerate recovery codes</h1>
        <p className="text-sm text-muted mt-0.5">
          Your existing recovery codes will be invalidated. Confirm your identity to continue.
        </p>
      </div>

      <div className="bg-amber-50 border border-amber-200 rounded-lg px-4 py-3">
        <p className="text-sm text-amber-800">
          <strong>Warning:</strong> All existing recovery codes will be permanently invalidated.
        </p>
      </div>

      <div className="bg-white border border-paper2 rounded-lg p-6">
        <form
          onSubmit={(e) => { e.preventDefault(); regenerate.mutate() }}
          className="space-y-4">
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
          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Authenticator code</label>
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

          <div className="flex gap-3 pt-2">
            <Link
              href="/settings/security"
              className="flex-1 text-center border border-paper2 text-ink font-medium text-sm py-2.5 rounded-md hover:bg-paper transition-colors">
              Cancel
            </Link>
            <button
              type="submit"
              disabled={regenerate.isPending || !password || code.length !== 6}
              className="flex-1 bg-ink text-white font-medium text-sm py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
              {regenerate.isPending ? 'Regenerating…' : 'Regenerate codes'}
            </button>
          </div>
        </form>
      </div>
    </div>
  )
}
