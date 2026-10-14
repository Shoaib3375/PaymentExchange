import type { MetadataRoute } from 'next'

export default function sitemap(): MetadataRoute.Sitemap {
  const baseUrl = process.env.NEXT_PUBLIC_APP_URL ?? 'https://paymentexchange.io'
  const now = new Date()

  return [
    { url: `${baseUrl}/`, lastModified: now, priority: 1.0 },
    { url: `${baseUrl}/exchange`, lastModified: now, priority: 0.9 },
    { url: `${baseUrl}/currencies`, lastModified: now, priority: 0.8 },
    { url: `${baseUrl}/pairs`, lastModified: now, priority: 0.8 },
    { url: `${baseUrl}/market`, lastModified: now, priority: 0.9 },
    { url: `${baseUrl}/market/pairs`, lastModified: now, priority: 0.8 },
    { url: `${baseUrl}/market/exchangers`, lastModified: now, priority: 0.8 },
    { url: `${baseUrl}/subscriptions`, lastModified: now, priority: 0.8 },
    { url: `${baseUrl}/terms`, lastModified: now, priority: 0.6 },
    { url: `${baseUrl}/privacy`, lastModified: now, priority: 0.6 },
  ]
}
