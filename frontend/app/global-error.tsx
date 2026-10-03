'use client'
/**
 * app/global-error.tsx — root-level error boundary (Next.js App Router)
 *
 * Catches errors in the root layout itself. Must include <html>/<body>
 * because it replaces the entire document when it fires.
 */
export default function GlobalError({
  error,
  reset,
}: {
  error: Error & { digest?: string }
  reset: () => void
}) {
  // Capture to Sentry when installed
  import('@sentry/nextjs')
    .then(({ captureException }) => captureException(error))
    .catch(() => { /* Sentry not installed yet */ })

  console.error('[GlobalError]', error)

  return (
    <html lang="en">
      <body style={{ margin: 0, background: '#12212B', color: '#F2F4EF', fontFamily: 'system-ui, sans-serif' }}>
        <div style={{ minHeight: '100vh', display: 'flex', alignItems: 'center', justifyContent: 'center', padding: '1rem' }}>
          <div style={{ maxWidth: 360, width: '100%', textAlign: 'center' }}>
            <div style={{ width: 64, height: 64, borderRadius: '50%', background: 'rgba(224,82,82,0.1)', border: '1px solid rgba(224,82,82,0.3)', display: 'flex', alignItems: 'center', justifyContent: 'center', margin: '0 auto 1.5rem' }}>
              <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#E05252" strokeWidth="1.8">
                <circle cx="12" cy="12" r="10"/>
                <path d="M12 8v4m0 4h.01"/>
              </svg>
            </div>

            <h1 style={{ fontSize: '1.25rem', fontWeight: 700, marginBottom: '0.5rem' }}>
              Application error
            </h1>
            <p style={{ fontSize: '0.875rem', color: 'rgba(242,244,239,0.5)', lineHeight: 1.6, marginBottom: '1.5rem' }}>
              The application encountered an unexpected error. Your funds are safe.
              {error.digest && (
                <span style={{ display: 'block', marginTop: '0.5rem', fontFamily: 'monospace', fontSize: '0.75rem', color: 'rgba(242,244,239,0.3)' }}>
                  ref: {error.digest}
                </span>
              )}
            </p>

            <button
              onClick={reset}
              style={{ padding: '0.625rem 1.5rem', background: '#FFB84D', color: '#12212B', border: 'none', borderRadius: '0.75rem', fontSize: '0.875rem', fontWeight: 600, cursor: 'pointer' }}
            >
              Reload application
            </button>
          </div>
        </div>
      </body>
    </html>
  )
}
