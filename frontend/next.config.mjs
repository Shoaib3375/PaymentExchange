import withPWAInit from '@ducanh2912/next-pwa'

const withPWA = withPWAInit({
  dest: 'public',
  cacheOnFrontEndNav: true,
  aggressiveFrontEndNavCaching: true,
  reloadOnOnline: true,
  // Disable SW in development — hot reload and SW conflict badly
  disable: process.env.NODE_ENV === 'development',
  fallbacks: {
    // Show /offline when a navigation request fails (network down)
    document: '/offline',
  },
  workboxOptions: {
    disableDevLogs: true,
    // Runtime caching on top of the auto-generated precache manifest
    runtimeCaching: [
      {
        // API calls — network first with 10s timeout, then stale cache
        urlPattern: /^https?:\/\/.*\/api\/v1\//i,
        handler: 'NetworkFirst',
        options: {
          cacheName: 'api-v1-cache',
          networkTimeoutSeconds: 10,
          expiration: {
            maxEntries: 64,
            maxAgeSeconds: 60, // 1 min — we want fresh data
          },
          cacheableResponse: { statuses: [0, 200] },
        },
      },
      {
        // Currency / asset images — cache first, long TTL
        urlPattern: /^https?:\/\/.*\/(storage|images|icons)\//i,
        handler: 'CacheFirst',
        options: {
          cacheName: 'asset-image-cache',
          expiration: {
            maxEntries: 256,
            maxAgeSeconds: 7 * 24 * 60 * 60, // 7 days
          },
          cacheableResponse: { statuses: [0, 200] },
        },
      },
      {
        // Google Fonts / external font stylesheets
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

export default withPWA(nextConfig)
