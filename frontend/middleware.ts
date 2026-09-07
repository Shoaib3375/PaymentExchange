import { NextRequest, NextResponse } from 'next/server'

const PUBLIC_PATHS = ['/auth', '/']

export function middleware(req: NextRequest) {
  const { pathname } = req.nextUrl
  const token = req.cookies.get('auth_token')?.value

  // Allow public paths through
  if (PUBLIC_PATHS.some((p) => pathname === p || (p !== '/' && pathname.startsWith(p + '/')))) {
    return NextResponse.next()
  }

  // No token → redirect to login
  // Use the forwarded host (real public host) not the internal localhost:3000
  if (!token) {
    const host = req.headers.get('x-forwarded-host') || req.headers.get('host') || req.nextUrl.host
    const proto = req.headers.get('x-forwarded-proto') || 'http'
    const baseUrl = `${proto}://${host}`
    return NextResponse.redirect(new URL('/auth', baseUrl))
  }

  return NextResponse.next()
}

export const config = {
  matcher: ['/admin/:path*', '/dashboard/:path*', '/exchange/:path*', '/orders/:path*', '/wallets/:path*', '/kyc/:path*', '/profile/:path*', '/support/:path*', '/notifications/:path*', '/transactions/:path*', '/settings/:path*'],
}
