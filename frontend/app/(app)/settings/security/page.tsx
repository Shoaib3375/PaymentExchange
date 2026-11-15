'use client'
import { useQuery } from '@tanstack/react-query'
import Link from 'next/link'
import { TwoFactorApi } from '@/lib/api/twoFactor'
import { useAuthStore } from '@/lib/stores/authStore'

interface TwoFactorStatus {
  enabled: boolean
  enabled_at: string | null
  recovery_codes_remaining: number
}

export default function SecuritySettingsPage() {
  const user = useAuthStore(s => s.user)

  const { data, isLoading, isError } = useQuery({
    queryKey: ['2fa-status'],
    queryFn: () => TwoFactorApi.status(),
    select: res => (res.data?.data ?? res.data) as TwoFactorStatus,
    // Only fetch once the user is confirmed authenticated
    enabled: !!user,
    retry: 1,
  })

  return (
    <div className="max-w-2xl space-y-6">
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Security</h1>
        <p className="text-sm text-muted mt-0.5">Manage authentication and account protection settings.</p>
      </div>

      {/* ── 2FA card ──────────────────────────────────────────────────────── */}
      <div className="bg-white border border-paper2 rounded-lg">
        {/* Card header */}
        <div className="flex items-center justify-between gap-4 px-6 py-5 border-b border-paper2">
          <div className="flex items-center gap-3">
            <div className="w-9 h-9 rounded-lg bg-paper2 flex items-center justify-center shrink-0">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8">
                <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                <path d="M9 12l2 2 4-4"/>
              </svg>
            </div>
            <div>
              <p className="font-semibold text-sm">Two-Factor Authentication</p>
              <p className="text-xs text-muted mt-0.5">Google Authenticator, Authy or any TOTP app</p>
            </div>
          </div>

          {/* Status badge */}
          {isLoading ? (
            <div className="w-16 h-5 bg-paper2 rounded-full animate-pulse" />
          ) : (
            <span className={`text-[11px] font-semibold px-2.5 py-1 rounded-full ${
              data?.enabled
                ? 'bg-emerald/15 text-emerald'
                : 'bg-paper2 text-muted'
            }`}>
              {data?.enabled ? 'Enabled' : 'Disabled'}
            </span>
          )}
        </div>

        {/* Card body */}
        <div className="px-6 py-5 space-y-4">
          {isLoading && (
            <div className="space-y-2 animate-pulse">
              <div className="h-3 bg-paper2 rounded w-1/2" />
              <div className="h-3 bg-paper2 rounded w-1/3" />
            </div>
          )}

          {isError && (
            <p className="text-sm text-brick">Failed to load 2FA status. Please refresh the page.</p>
          )}

          {data?.enabled && (
            <div className="space-y-3">
              <div className="grid grid-cols-2 gap-4 text-sm">
                {data.enabled_at && (
                  <div>
                    <p className="text-xs text-muted uppercase tracking-wide mb-0.5">Enabled on</p>
                    <p className="font-medium">
                      {new Date(data.enabled_at).toLocaleDateString(undefined, {
                        year: 'numeric', month: 'short', day: 'numeric',
                      })}
                    </p>
                  </div>
                )}
                <div>
                  <p className="text-xs text-muted uppercase tracking-wide mb-0.5">Recovery codes</p>
                  <p className={`font-medium ${data.recovery_codes_remaining <= 2 ? 'text-brick' : ''}`}>
                    {data.recovery_codes_remaining} remaining
                  </p>
                </div>
              </div>

              {data.recovery_codes_remaining <= 2 && (
                <div className="flex items-center gap-2 text-xs text-brick bg-brick/5 border border-brick/15 rounded-md px-3 py-2">
                  <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                    <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/>
                    <line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>
                  </svg>
                  Running low — regenerate recovery codes before you run out.
                </div>
              )}

              <div className="flex flex-col sm:flex-row gap-2.5 pt-1">
                <Link
                  href="/settings/security/regenerate"
                  className="flex-1 text-center border border-paper2 text-ink font-medium text-sm py-2.5 rounded-md hover:bg-paper transition-colors"
                >
                  Regenerate recovery codes
                </Link>
                <Link
                  href="/settings/security/disable"
                  className="flex-1 text-center border border-brick/30 text-brick font-medium text-sm py-2.5 rounded-md hover:bg-brick/5 transition-colors"
                >
                  Disable 2FA
                </Link>
              </div>
            </div>
          )}

          {data && !data.enabled && (
            <div className="space-y-3">
              <p className="text-sm text-muted">
                Add an extra layer of security. When enabled, you&apos;ll need a code from your authenticator app every time you log in.
              </p>
              <Link
                href="/settings/security/setup"
                className="inline-flex items-center gap-2 bg-ink text-white font-medium text-sm px-5 py-2.5 rounded-md hover:bg-ink2 transition-colors"
              >
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                  <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                </svg>
                Enable Two-Factor Authentication
              </Link>
            </div>
          )}
        </div>
      </div>
    </div>
  )
}
