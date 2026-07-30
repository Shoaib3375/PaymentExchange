'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminWalletApi } from '@/lib/api/admin'
import StatusStamp from '@/components/shared/StatusStamp'
import { TableRowSkeleton } from '@/components/shared/Skeleton'
import type { AdminWallet } from '@/lib/types'

export default function AdminWalletsPage() {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery({
    queryKey: ['admin-wallets'],
    queryFn: () => AdminWalletApi.list().then((r) => r.data),
  })

  const [adjustId, setAdjustId] = useState<string | null>(null)
  const [adjAmount, setAdjAmount] = useState('')
  const [adjDir, setAdjDir] = useState<'credit' | 'debit'>('credit')
  const [adjReason, setAdjReason] = useState('')

  const freeze = useMutation({
    mutationFn: (id: string) => AdminWalletApi.freeze(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-wallets'] }); toast.success('Wallet frozen') },
    onError: () => toast.error('Failed to freeze wallet'),
  })
  const unfreeze = useMutation({
    mutationFn: (id: string) => AdminWalletApi.unfreeze(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-wallets'] }); toast.success('Wallet unfrozen') },
    onError: () => toast.error('Failed to unfreeze wallet'),
  })
  const adjust = useMutation({
    mutationFn: (id: string) => AdminWalletApi.adjust(id, { amount: adjAmount, direction: adjDir, reason: adjReason }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-wallets'] })
      toast.success('Balance adjusted')
      setAdjustId(null)
      setAdjAmount('')
      setAdjReason('')
    },
    onError: () => toast.error('Adjust failed'),
  })

  const wallets: AdminWallet[] = data?.data ?? data ?? []

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Wallets</h1>
        <p className="text-sm text-muted mt-0.5">{data?.meta?.total ?? wallets.length} total wallets</p>
      </div>

      {adjustId && (
        <div className="bg-white border border-paper2 rounded-lg p-5 max-w-sm space-y-3">
          <h3 className="font-display font-semibold">Adjust balance</h3>
          <div className="flex gap-2">
            {(['credit', 'debit'] as const).map((d) => (
              <button key={d} onClick={() => setAdjDir(d)}
                className={`flex-1 text-sm py-2 rounded-md border transition-colors ${adjDir === d ? 'bg-ink text-white border-ink' : 'border-paper2 text-muted hover:bg-paper'}`}>
                {d}
              </button>
            ))}
          </div>
          <input type="text" inputMode="decimal" value={adjAmount} onChange={(e) => setAdjAmount(e.target.value)}
            placeholder="Amount" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono outline-none focus:border-gold" />
          <input type="text" value={adjReason} onChange={(e) => setAdjReason(e.target.value)}
            placeholder="Reason (required)" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
          <div className="flex gap-2">
            <button onClick={() => setAdjustId(null)} className="flex-1 border border-paper2 text-sm py-2 rounded-md hover:bg-paper transition-colors">Cancel</button>
            <button onClick={() => adjust.mutate(adjustId)} disabled={adjust.isPending || !adjAmount || !adjReason}
              className="flex-1 bg-ink text-white text-sm py-2 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
              {adjust.isPending ? 'Applying…' : 'Apply'}
            </button>
          </div>
        </div>
      )}

      <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
                <th className="font-medium px-5 py-3">User</th>
                <th className="font-medium px-5 py-3">Currency</th>
                <th className="font-medium px-5 py-3">Balance</th>
                <th className="font-medium px-5 py-3">Status</th>
                <th className="font-medium px-5 py-3">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading
                ? Array.from({ length: 5 }).map((_, i) => <TableRowSkeleton key={i} cols={5} />)
                : wallets.length === 0
                  ? <tr><td colSpan={5} className="px-5 py-10 text-center text-sm text-muted">No wallets found.</td></tr>
                  : wallets.map((w) => (
                    <tr key={w.id} className="hover:bg-paper/50">
                      <td className="px-5 py-3">
                        <p className="font-medium">{w.user?.name}</p>
                        <p className="text-xs text-muted font-mono">{w.user?.email}</p>
                      </td>
                      <td className="px-5 py-3 font-mono font-semibold">{w.currency}</td>
                      <td className="px-5 py-3 font-mono font-tab">{parseFloat(w.balance).toLocaleString('en-US', { minimumFractionDigits: 2 })}</td>
                      <td className="px-5 py-3"><StatusStamp status={w.frozen ? 'Frozen' : 'Active'} /></td>
                      <td className="px-5 py-3">
                        <div className="flex gap-3">
                          {w.frozen
                            ? <button onClick={() => unfreeze.mutate(String(w.id))} className="text-xs font-medium text-emerald hover:underline">Unfreeze</button>
                            : <button onClick={() => freeze.mutate(String(w.id))} className="text-xs font-medium text-brick hover:underline">Freeze</button>
                          }
                          <button onClick={() => { setAdjustId(String(w.id)); setAdjAmount(''); setAdjReason('') }}
                            className="text-xs font-medium text-gold hover:underline">Adjust</button>
                        </div>
                      </td>
                    </tr>
                  ))
              }
            </tbody>
          </table>
        </div>
      </div>
    </>
  )
}
