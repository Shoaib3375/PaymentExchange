'use client'
import { usePaymentMethods } from '@/lib/hooks'
import StatusStamp from '@/components/shared/StatusStamp'
import { CardSkeleton } from '@/components/shared/Skeleton'
import type { PaymentProvider } from '@/lib/types'

export default function PaymentProvidersPage() {
  const { data: providers, isLoading } = usePaymentMethods()
  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Payment Providers</h1>
        <p className="text-sm text-muted mt-0.5">Available payment services with their conversion rates</p>
      </div>
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
        {isLoading ? Array.from({ length: 4 }).map((_, i) => <CardSkeleton key={i} />) : (
          providers?.length === 0 ? <p className="text-sm text-muted">No payment providers available.</p> :
          providers?.map((p: PaymentProvider) => (
            <div key={p.code} className="bg-white border border-paper2 rounded-lg p-5">
              <div className="flex items-center justify-between mb-3">
                <h3 className="font-display font-semibold">{p.name}</h3>
                <StatusStamp status={p.status ? 'active' : 'disabled'} />
              </div>
              <p className="text-xs text-muted uppercase tracking-wide mb-1">Provider Code</p>
              <p className="text-sm font-mono mb-3">{p.code}</p>
              <p className="text-xs text-muted uppercase tracking-wide mb-1">Conversion Rate</p>
              <p className="text-sm font-mono mb-3">1 USD = {p.rate_to_base} BDT</p>
              <p className="text-xs text-muted uppercase tracking-wide mb-1">Wallet ID</p>
              <p className="text-xs font-mono mb-3 break-all">{p.wallet_id}</p>
              <p className="text-xs text-muted leading-relaxed">{p.instructions}</p>
            </div>
          ))
        )}
      </div>
    </>
  )
}
