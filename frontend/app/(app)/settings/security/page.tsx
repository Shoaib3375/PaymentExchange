'use client'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import Link from 'next/link'
import { toast } from 'sonner'
import { TwoFactorApi } from '@/lib/api/twoFactor'

interface TwoFactorStatus {
  enabled: boolean
  enabled_at: string | null
  recovery_codes_remaining: number
}

export default function SecuritySettingsPage() {
  const queryClient = useQueryClient()

  const { data, isLoading, isError } = useQuery({
    queryKey: ['2fa-status'],
    queryFn: () => TwoFactorApi.status(),
    select: (res) => (res.data?.data ?? res.data) as TwoFactorStatus,
  })

  const regenerate = useMutation({
    mutationFn: ({ password, code }: { password: string; code: string }) =>
      TwoFactorApi.regenerateRecoveryCodes(password, code),
    onSuccess: () => {
      toast.success('Recovery codes regenerated.')
      queryClient.invalidateQueries({ queryKey: ['2fa-status'] })
    },
    onError: (e: unknown) =>
      toast.error(
        (e as { response?: { data?: { message?: string } } })?.response?.data?.message ??
          'Failed to regenerate codes.'
      ),
  })

  return (
    <div className="max-w-2xl space-y-6">
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Two-Factor Authentication</h1>
        <p className="text-sm text-muted mt-0.5">Protect your account with a one-time code from your authenticator app.</p>
      </div>

      {isLoading && (
        <div className="bg-white border border-paper2 rounded-lg p-6">
          <div className="animate-pulse space-y-3">
            <div className="h-4 bg-paper2 rounded w-1/3" />
            <div className="h-3 bg-paper2 rounded w-1/2" />
          </div>
        </div>
      )}

      {isError && (
        <div className="bg-white border border-paper2 rounded-lg p-6">
          <p className="text-sm text-brick">Failed to load 2FA status. Please refresh the page.</p>
        </div>
      )}

      {data && (
        <div className="bg-white border border-paper2 rounded-lg p-6 space-y-5">
          {/* Status header */}
          <div className="flex items-center justify-between gap-4">
            <div>
              <h2 className="font-display font-semibold">Authenticator app</h2>
              <p className="text-sm text-muted mt-0.5">
                Use Google Authenticator, Microsoft Authenticator, Authy, or any RFC 6238-compatible app.
              </p>
            </div>
            <span className={`stamp shrink-0 ${data.enabled ? 'text-emerald' : 'text-muted'}`}>
              {data.enabled ? 'Enabled' : 'Disabled'}
            </span>
          </div>

          {/* Enabled detail */}
          {data.enabled && (
            <>
              <div className="border-t border-paper2 pt-4 space-y-2">
                {data.enabled_at && (
                  <p className="text-sm text-muted">
                    Enabled on{' '}
                    <span className="text-ink font-medium">
                      {new Date(data.enabled_at).toLocaleDateString(undefined, {
                        year: 'numeric',
                        month: 'long',
                        day: 'numeric',
                      })}
                    </span>
                  </p>
                )}
                <p className="text-sm text-muted">
                  Recovery codes remaining:{' '}
                  <span className={`font-medium ${data.recovery_codes_remaining <= 2 ? 'text-brick' : 'text-ink'}`}>
                    {data.recovery_codes_remaining}
                  </span>
                </p>
                {data.recovery_codes_remaining <= 2 && (
                  <p className="text-xs text-brick">
                    You&apos;re running low on recovery codes. Regenerate them before you run out.
                  </p>
                )}
              </div>

              <div className="flex flex-col sm:flex-row gap-3 border-t border-paper2 pt-4">
                <Link
                  href="/settings/security/disable"
                  className="flex-1 text-center border border-brick/30 text-brick font-medium text-sm py-2.5 rounded-md hover:bg-brick/5 transition-colors">
                  Disable 2FA
                </Link>
                <Link
                  href="/settings/security/regenerate"
                  className="flex-1 text-center border border-paper2 text-ink font-medium text-sm py-2.5 rounded-md hover:bg-paper transition-colors">
                  Regenerate recovery codes
                </Link>
              </div>
            </>
          )}

          {/* Disabled CTA */}
          {!data.enabled && (
            <div className="border-t border-paper2 pt-4">
              <Link
                href="/settings/security/setup"
                className="inline-block bg-emerald text-white font-medium text-sm px-6 py-2.5 rounded-md hover:bg-emerald/90 transition-colors">
                Enable 2FA
              </Link>
            </div>
          )}
        </div>
      )}
    </div>
  )
}
