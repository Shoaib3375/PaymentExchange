import type { MetadataRoute } from 'next'

export default function robots(): MetadataRoute.Robots {
  return {
    rules: [{ userAgent: '*', allow: '/', disallow: ['/dashboard', '/wallets', '/exchange', '/transactions', '/payment-methods', '/kyc', '/notifications', '/profile', '/settings', '/support', '/admin/'] }],
    sitemap: 'https://agio.example.com/sitemap.xml',
  }
}
