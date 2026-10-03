'use client'
/**
 * app/error.tsx — segment-level error boundary (Next.js App Router)
 *
 * Catches runtime errors thrown by any page/layout inside the (app) or
 * (marketing) groups. Renders a recovery UI instead of a blank screen.
 * When @sentry/nextjs is installed this will also capture to Sentry.
 */
import { useEffect } from 'react'
import Link from 'next/link'

export default function Error({
  error,
  reset,
}: {
  error: Error & { digest?: string }
  reset: () => void
}) {
  useEffect(() => {
    // Capture to Sentry when installed — dynamic import avoids hard dep
    import('@sentry/nextjs')
      .then(({ captureException }) => captureException(error))
      .catch(() => { /* Sentry not installed yet — silent */ })

    console.error('[AppError]', error)
  }, [error])

  return (
    <div className="min-h-[60vh] flex items-center justify-center px-4">
      <div className="max-w-sm w-full text-center space-y-6">
        {/* Icon */}
        <div className="w-16 h-16 rounded-full bg-red-50 border border-red-100 flex items-center justify-center mx-auto">
          <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#E05252" strokeWidth="1.8">
            <circle cx="12" cy="12" r="10"/>
            <path d="M12 8v4m0 4h.01"/>
          </svg>
        </div>

        <div className="space-y-1.5">
          <h2 className="font-display text-lg font-semibold text-ink">Something went wrong</h2>
          <p className="text-sm text-muted leading-relaxed">
            This page couldn&apos;t be loaded. Your funds and orders are not affected.
          </p>
          {error.digest && (
            <p className="text-xs text-muted/60 font-mono">ref: {error.digest}</p>
          )}
        </div>

        <div className="flex gap-3 justify-center">
          <button
            onClick={reset}
            className="px-4 py-2.5 bg-ink text-white text-sm font-medium rounded-xl hover:bg-ink/90 transition-colors"
          >
            Try again
          </button>
          <Link
            href="/dashboard"
            className="px-4 py-2.5 border border-paper2 text-sm font-medium rounded-xl hover:bg-paper transition-colors"
          >
            Go to dashboard
          </Link>
        </div>
      </div>
    </div>
  )
}
