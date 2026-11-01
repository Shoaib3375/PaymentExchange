/**
 * GET /api/admin-file?url=<encoded-backend-url>
 *
 * Server-side proxy for admin-protected files.
 * Extracts the path after /api/v1/ from the supplied URL, then fetches it
 * from the internal backend using the auth token from the request cookie.
 * This sidesteps CORS entirely — the fetch runs on the Next.js server.
 */
import { type NextRequest, NextResponse } from 'next/server'

export async function GET(req: NextRequest) {
  // Read env inside the handler — not at module level — so Next.js dev
  // picks up the correct value after hot-reload / container start.
  const INTERNAL_BASE = (
    process.env.API_BASE_URL_INTERNAL ??
    process.env.NEXT_PUBLIC_API_BASE_URL ??
    'http://localhost:8000/api/v1'
  ).replace(/\/$/, '')

  const rawUrl = req.nextUrl.searchParams.get('url')
  if (!rawUrl) {
    return new NextResponse('Missing url param', { status: 400 })
  }

  // Extract everything after /api/v1/ from whatever URL the backend generated.
  // This handles http://localhost/api/v1/..., http://localhost:8000/api/v1/..., etc.
  const match = rawUrl.match(/\/api\/v1\/(.+)$/)
  if (!match) {
    return new NextResponse('Invalid url — no /api/v1/ segment found', { status: 400 })
  }

  const subPath = match[1] // e.g. "admin/files/local/base64string"

  // Only allow admin file serving through this proxy
  if (!subPath.startsWith('admin/files/')) {
    return new NextResponse('Forbidden path', { status: 403 })
  }

  const internalUrl = `${INTERNAL_BASE}/${subPath}`
  console.log(`[admin-file proxy] ${rawUrl} → ${internalUrl}`)

  // Auth token from cookie (set by http.ts on login)
  const token = req.cookies.get('auth_token')?.value

  const headers: Record<string, string> = {}
  if (token) {
    headers['Authorization'] = `Bearer ${token}`
  }

  try {
    const upstream = await fetch(internalUrl, {
      headers,
      cache: 'no-store',
    })

    if (!upstream.ok) {
      console.error(`[admin-file proxy] upstream ${upstream.status} for ${internalUrl}`)
      return new NextResponse(`Upstream error: ${upstream.status}`, { status: upstream.status })
    }

    const contentType = upstream.headers.get('Content-Type') ?? 'application/octet-stream'
    const body = await upstream.arrayBuffer()

    return new NextResponse(body, {
      status: 200,
      headers: {
        'Content-Type': contentType,
        'Cache-Control': 'private, max-age=3600',
        'Content-Disposition': upstream.headers.get('Content-Disposition') ?? 'inline',
      },
    })
  } catch (err) {
    console.error('[admin-file proxy] fetch error', err)
    return new NextResponse(`Proxy error: ${String(err)}`, { status: 502 })
  }
}
