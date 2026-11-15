import { useQuery } from '@tanstack/react-query'
import { GuestOrderApi } from '../api'
import type { Order } from '../types'

const TERMINAL = ['completed', 'failed', 'cancelled', 'refunded']

/** Polls GET /guest/orders/{id} with the guest token: 5 s while awaiting deposit, 10 s otherwise, stops when terminal. */
export function useGuestOrder(orderId: string | null, token: string | null) {
  return useQuery<Order>({
    queryKey: ['guest-order', orderId],
    queryFn: () => GuestOrderApi.get(orderId!, token!).then((r) => r.data.data ?? r.data),
    enabled: !!orderId && !!token,
    retry: false,
    refetchInterval: (query) => {
      const o = query.state.data as Order | undefined
      if (!o) return 5_000
      if (TERMINAL.includes(o.status)) return false
      return o.status === 'awaiting_deposit' ? 5_000 : 10_000
    },
  })
}
