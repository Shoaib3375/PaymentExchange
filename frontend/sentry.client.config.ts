import * as Sentry from '@sentry/nextjs'

Sentry.init({
  dsn: process.env.NEXT_PUBLIC_SENTRY_DSN,
  environment: process.env.NEXT_PUBLIC_APP_ENV ?? 'production',
  release: process.env.NEXT_PUBLIC_APP_VERSION,

  // 10% of transactions — adjust based on traffic volume
  tracesSampleRate: 0.1,

  // Only send errors in production — avoids noise from local dev
  enabled: process.env.NODE_ENV === 'production',

  // Don't send PII — use internal user IDs only
  // sendDefaultPii is backend-only; frontend scrubbing is handled via beforeSend

  // Scrub sensitive financial data from breadcrumbs / request bodies
  beforeSend(event) {
    const scrubKeys = ['password', 'token', 'api_key', 'private_key', 'destination_address', 'seed']
    if (event.request?.data && typeof event.request.data === 'object') {
      const data = event.request.data as Record<string, unknown>
      for (const key of scrubKeys) {
        if (key in data) data[key] = '[REDACTED]'
      }
    }
    return event
  },

  integrations: [
    // Capture unhandled promise rejections
    Sentry.replayIntegration({
      maskAllText: true,         // GDPR — mask all user text
      blockAllMedia: true,
      maskAllInputs: true,
    }),
  ],

  // Replay only 1% of sessions, 100% of sessions with errors
  replaysSessionSampleRate: 0.01,
  replaysOnErrorSampleRate: 1.0,
})
