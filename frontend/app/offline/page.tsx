'use client'
/**
 * /offline — shown by the service worker when a navigation request fails
 * (e.g. user opens the app with no network).
 *
 * This page is statically generated and precached at build time so it is
 * always available even when there is no network connection.
 */
export default function OfflinePage() {
  return (
    <div className="min-h-screen bg-ink flex items-center justify-center px-4">
      <div className="max-w-sm w-full text-center space-y-8">
        {/* Icon */}
        <div className="w-20 h-20 rounded-full bg-paper/5 border border-paper/10 flex items-center justify-center mx-auto">
          <svg
            width="36" height="36" viewBox="0 0 24 24"
            fill="none" stroke="#5B6B70" strokeWidth="1.5"
            aria-hidden="true"
          >
            {/* No-wifi icon */}
            <line x1="1" y1="1" x2="23" y2="23"/>
            <path d="M16.72 11.06A10.94 10.94 0 0119 12.55"/>
            <path d="M5 12.55a10.94 10.94 0 015.17-2.39"/>
            <path d="M10.71 5.05A16 16 0 0122.56 9"/>
            <path d="M1.42 9a15.91 15.91 0 014.7-2.88"/>
            <path d="M8.53 16.11a6 6 0 016.95 0"/>
            <circle cx="12" cy="20" r="1"/>
          </svg>
        </div>

        {/* Copy */}
        <div className="space-y-2">
          <h1 className="font-display text-2xl font-bold text-paper tracking-tight">
            You&apos;re offline
          </h1>
          <p className="text-paper/50 text-sm leading-relaxed">
            AGIO can&apos;t reach the server right now. Check your connection and try again.
          </p>
        </div>

        {/* Cached pages notice */}
        <div className="bg-ink2 rounded-xl p-4 text-left space-y-2">
          <p className="text-xs font-semibold text-paper/60 uppercase tracking-wide">
            Available while offline
          </p>
          <ul className="space-y-1.5 text-sm text-paper/50">
            {[
              'Previously viewed orders',
              'Exchange wizard (view only)',
              'Transaction history',
            ].map((item) => (
              <li key={item} className="flex items-center gap-2">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="#1F7A5C" strokeWidth="2.5">
                  <path d="M20 6L9 17l-5-5"/>
                </svg>
                {item}
              </li>
            ))}
          </ul>
        </div>

        {/* Retry button — works once network is back */}
        <button
          onClick={() => window.location.reload()}
          className="w-full py-3 rounded-xl bg-gold text-ink font-semibold text-sm hover:opacity-90 transition-opacity"
        >
          Try again
        </button>

        <p className="text-xs text-paper/20 font-mono">
          Live exchanges require an active connection
        </p>
      </div>
    </div>
  )
}
