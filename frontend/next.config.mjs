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
  // Docker Desktop on Windows does not forward file events from the bind mount,
  // so poll in dev to keep hot reload working.
  webpack(config, { dev }) {
    if (dev) config.watchOptions = { ...config.watchOptions, poll: 1000, aggregateTimeout: 300 }
    return config
  },
  // Proxy backend calls through Next so the browser only sees same-origin paths.
  // BACKEND_URL is server-only (never NEXT_PUBLIC_). It is baked into the routes
  // manifest at `next build` and read at start for `next dev`, so set it for both.
  // Array rewrites run after filesystem routes, so app/api/admin-file keeps working.
  async rewrites() {
    const backend = (process.env.BACKEND_URL || 'http://localhost:8000').replace(/\/$/, '')
    return [
      { source: '/api/:path*', destination: `${backend}/api/:path*` },
      { source: '/storage/:path*', destination: `${backend}/storage/:path*` },
    ]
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
