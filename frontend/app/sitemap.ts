import type { MetadataRoute } from 'next'

export default function sitemap(): MetadataRoute.Sitemap {
  return [
    { url: 'https://agio.example.com/', lastModified: new Date(), priority: 1 },
    { url: 'https://agio.example.com/subscriptions', lastModified: new Date(), priority: 0.9 },
  ]
}
