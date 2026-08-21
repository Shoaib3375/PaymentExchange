'use client'
import { useAuthStore } from '@/lib/stores/authStore'
import { useQuery } from '@tanstack/react-query'
import { CurrencyApi, ProfileApi } from '@/lib/api'
import { getToken } from '@/lib/api/http'
import type { Currency } from '@/lib/types'
import AuthenticatedExchangeWizard from '@/components/shared/AuthenticatedExchangeWizard'
import { useEffect, useState } from 'react'

interface AuthCheckProps {
  children: React.ReactNode
  onAuthenticated?: () => React.ReactNode
}

export default function AuthCheck({ children, onAuthenticated }: AuthCheckProps) {
  const { user, setUser } = useAuthStore()
  const [mounted, setMounted] = useState(false)
  
  // Check if token exists on mount
  useEffect(() => {
    setMounted(true)
  }, [])
  
  // Only fetch profile if token exists
  const hasToken = mounted && !!getToken()
  
  const { data: currenciesRaw } = useQuery<Currency[]>({
    queryKey: ['currencies'],
    queryFn: () => CurrencyApi.list().then((r) => { const d = r.data.data ?? r.data; return Array.isArray(d) ? d : [] }),
    staleTime: 5 * 60_000,
  })

  // Fetch profile only if token exists, and handle 401 gracefully
  const profileQuery = useQuery({
    queryKey: ['me'],
    queryFn: () => ProfileApi.show().then((r) => {
      const userData = r.data?.user ?? r.data?.data ?? r.data
      setUser(userData)
      return userData
    }),
    retry: false,
    enabled: hasToken, // Only fetch if token exists
  })

  const currencies: Currency[] = Array.isArray(currenciesRaw) ? currenciesRaw : []

  // Show loading state while checking authentication
  if (!mounted) {
    return (
      <div className="w-full aspect-square rounded-xl bg-ink/20 animate-pulse" />
    )
  }

  // Show loading state while fetching profile if token exists
  if (hasToken && profileQuery.isPending) {
    return (
      <div className="w-full aspect-square rounded-xl bg-ink/20 animate-pulse" />
    )
  }

  // Show authenticated exchange if user is logged in
  if (user) {
    return (
      <div className="pt-14 pb-16 lg:pt-20 lg:pb-24">
        <AuthenticatedExchangeWizard currencies={currencies} />
      </div>
    )
  }

  // Show guest wizard if not authenticated
  return <>{children}</>
}
