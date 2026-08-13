'use client'
import { usePaymentMethods } from '@/lib/hooks'
import StatusStamp from '@/components/shared/StatusStamp'
import { CardSkeleton } from '@/components/shared/Skeleton'
import type { PaymentMethod } from '@/lib/types'

export default function PaymentMethodsPage() {
  const { data: methods, isLoading } = usePaymentMethods()
  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Payment Methods</h1>
        <p className="text-sm text-muted mt-0.5">Available deposit and withdrawal channels</p>
      </div>
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
        {isLoading ? Array.from({ length: 4 }).map((_, i) => <CardSkeleton key={i} />) : (
          methods?.length === 0 ? <p className="text-sm text-muted">No payment methods available.</p> :
          methods?.map((m: PaymentMethod) => (
            <div key={m.id} className="bg-white border border-paper2 rounded-lg p-5">
              <div className="flex items-center justify-between mb-3">
                <h3 className="font-display font-semibold">{m.name}</h3>
                <StatusStamp status={m.status} />
              </div>
              <p className="text-xs text-muted uppercase tracking-wide mb-1">Currency</p>
              <p className="text-sm font-mono mb-3">{typeof m.currency === 'string' ? m.currency : m.currency?.code}</p>
              <p className="text-xs text-muted uppercase tracking-wide mb-1">Account Details</p>
              <p className="text-xs font-mono mb-3 break-all">{Object.entries(m.account_details ?? {}).map(([k, v]) => `${k}: ${v}`).join(', ')}</p>
              <p className="text-xs text-muted leading-relaxed">{m.instructions}</p>
            </div>
          ))
        )}
      </div>
    </>
  )
}
