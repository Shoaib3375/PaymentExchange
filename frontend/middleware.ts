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
  if (!token) {
    return NextResponse.redirect(new URL('/auth', req.url))
  }

  return NextResponse.next()
}

export const config = {
  matcher: ['/admin/:path*', '/dashboard/:path*', '/exchange/:path*', '/orders/:path*', '/wallets/:path*', '/kyc/:path*', '/profile/:path*', '/support/:path*', '/notifications/:path*', '/transactions/:path*', '/settings/:path*'],
}
