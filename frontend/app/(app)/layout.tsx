'use client'
import { useState, useEffect } from 'react'
import { useRouter } from 'next/navigation'
import UserSidebar from '@/components/shared/UserSidebar'
import UserTopbar from '@/components/shared/UserTopbar'
import { useProfile } from '@/lib/hooks'
import { getToken, clearToken } from '@/lib/api/http'

export default function AppLayout({ children }: { children: React.ReactNode }) {
  const [sidebarOpen, setSidebarOpen] = useState(false)
  // Avoid an SSR/CSR hydration mismatch: useProfile's query is gated on a
  // browser-only token, so `isLoading` is false on the server but true on the
  // client's first render. Render the same placeholder on both until mounted.
  const [mounted, setMounted] = useState(false)
  const router = useRouter()
  const { isError, isLoading, error } = useProfile()

  useEffect(() => {
    setMounted(true)
  }, [])

  useEffect(() => {
    if (!getToken()) {
      router.replace('/auth')
    } else if (isError && (error as any)?.response?.status === 401) {
      clearToken()
      router.replace('/auth')
    }
  }, [isError, error, router])

  if (!mounted || isLoading) {
    return (
      <div className="min-h-screen flex items-center justify-center bg-paper">
        <div className="w-8 h-8 rounded-sm bg-ink flex items-center justify-center animate-pulse">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#C9A227" strokeWidth="2">
            <path d="M7 8l-4 4 4 4M17 8l4 4-4 4M14 4l-4 16"/>
          </svg>
        </div>
      </div>
    )
  }

  return (
    <div>
      <UserTopbar onMenuClick={() => setSidebarOpen((o) => !o)} />
      <div className="flex">
        <UserSidebar />
        {sidebarOpen && (
          <div
            className="fixed inset-0 bg-black/40 z-10 lg:hidden"
            onClick={() => setSidebarOpen(false)}
          />
        )}
        <main className="flex-1 min-w-0 px-4 sm:px-6 lg:px-8 py-6 space-y-6">
          {children}
        </main>
      </div>
    </div>
  )
}
