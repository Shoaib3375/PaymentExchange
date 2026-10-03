import withPWAInit from '@ducanh2912/next-pwa'

const withPWA = withPWAInit({
  dest: 'public',
  cacheOnFrontEndNav: true,
  aggressiveFrontEndNavCaching: true,
  reloadOnOnline: true,
  disable: process.env.NODE_ENV === 'development',
  fallbacks: {
    document: '/offline',
  },
  workboxOptions: {
    disableDevLogs: true,
    runtimeCaching: [
      {
        urlPattern: /^https?:\/\/.*\/api\/v1\//i,
        handler: 'NetworkFirst',
        options: {
          cacheName: 'api-v1-cache',
          networkTimeoutSeconds: 10,
          expiration: { maxEntries: 64, maxAgeSeconds: 60 },
          cacheableResponse: { statuses: [0, 200] },
        },
      },
      {
        urlPattern: /^https?:\/\/.*\/(storage|images|icons)\//i,
        handler: 'CacheFirst',
        options: {
          cacheName: 'asset-image-cache',
          expiration: { maxEntries: 256, maxAgeSeconds: 7 * 24 * 60 * 60 },
          cacheableResponse: { statuses: [0, 200] },
        },
      },
      {
        urlPattern: /^https:\/\/fonts\.(googleapis|gstatic)\.com\//i,
        handler: 'StaleWhileRevalidate',
        options: {
          cacheName: 'font-cache',
          expiration: { maxEntries: 16, maxAgeSeconds: 365 * 24 * 60 * 60 },
          cacheableResponse: { statuses: [0, 200] },
        },
      },
    ],
  },
})

/** @type {import('next').NextConfig} */
const nextConfig = {
  output: 'standalone',
  images: {
    remotePatterns: [{ protocol: 'https', hostname: '**' }],
  },
}

// Wrap with Sentry only when SENTRY_AUTH_TOKEN is available (CI/production builds).
// In local dev and Docker builds without the token, skip Sentry webpack plugin
// entirely to avoid ESM import errors.
let finalConfig = withPWA(nextConfig)

if (process.env.SENTRY_AUTH_TOKEN) {
  const { withSentryConfig } = await import('@sentry/nextjs')
  finalConfig = withSentryConfig(withPWA(nextConfig), {
    org:     process.env.SENTRY_ORG,
    project: process.env.SENTRY_PROJECT,
    silent: true,
    widenClientFileUpload: true,
    hideSourceMaps: true,
    disableLogger: true,
    automaticVercelMonitors: false,
  })
}

export default finalConfig
