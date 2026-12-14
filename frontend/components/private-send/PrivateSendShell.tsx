import Link from 'next/link'
import { BRAND_PARTS } from './theme'

/** Slim public frame: dark ink page, the same logo tile as the site header, one centered column. */
export function PrivateSendShell({ children }: { children: React.ReactNode }) {
  return (
    <div className="relative min-h-screen bg-ink text-[#F3F6F4] font-body">
      <a href="#main" className="sr-only focus:not-sr-only focus:absolute focus:left-3 focus:top-3 focus:z-50 focus:bg-gold focus:text-ink focus:px-3 focus:py-2 focus:rounded-lg">
        Skip to content
      </a>
      <div
        className="pointer-events-none absolute inset-0 opacity-[0.04]"
        aria-hidden="true"
        style={{ backgroundImage: 'linear-gradient(rgba(255,255,255,.1) 1px,transparent 1px),linear-gradient(90deg,rgba(255,255,255,.1) 1px,transparent 1px)', backgroundSize: '40px 40px' }}
      />
      <header className="relative z-10 bg-ink/95 border-b border-ink2">
        <div className="mx-auto max-w-5xl px-4 h-16 flex items-center justify-between">
          <Link href="/" className="flex items-center gap-2.5">
            <span className="w-8 h-8 rounded-lg bg-gold/10 border border-gold/30 flex items-center justify-center">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#C9A227" strokeWidth="2.2" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
                <path d="M7 8l-4 4 4 4M17 8l4 4-4 4M14 4l-4 16" />
              </svg>
            </span>
            <span className="font-display font-bold text-base tracking-tight text-paper">
              {BRAND_PARTS[0]}<span className="text-gold">{BRAND_PARTS[1]}</span>
            </span>
          </Link>
          <Link href="/" className="text-sm font-medium text-paper/70 hover:text-paper">Back to exchange</Link>
        </div>
      </header>
      <main id="main" className="relative z-10 mx-auto w-full max-w-[460px] px-4 py-8 sm:py-12">
        {children}
      </main>
    </div>
  )
}
