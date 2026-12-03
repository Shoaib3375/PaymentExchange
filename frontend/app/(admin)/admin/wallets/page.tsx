'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import Link from 'next/link'
import { AdminWalletApi } from '@/lib/api/admin'
import StatusStamp from '@/components/shared/StatusStamp'
import { TableRowSkeleton } from '@/components/shared/Skeleton'
import type { AdminWallet } from '@/lib/types'
import { createPortal } from 'react-dom'

export default function AdminWalletsPage() {
  const qc = useQueryClient()
  const [search, setSearch] = useState('')
  const { data, isLoading } = useQuery({
    queryKey: ['admin-wallets'],
    queryFn: () => AdminWalletApi.list().then((r) => r.data.data ?? r.data),
  })

  const [adjustId, setAdjustId] = useState<string | null>(null)
  const [adjustData, setAdjustData] = useState<{name: string, currency: string} | null>(null)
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
      closeModal()
    },
    onError: () => toast.error('Adjust failed'),
  })

  const wallets: AdminWallet[] = Array.isArray(data) ? data : []
  const filtered = search.trim()
    ? wallets.filter(
        (w) =>
          w.user?.email?.toLowerCase().includes(search.toLowerCase()) ||
          w.user?.name?.toLowerCase().includes(search.toLowerCase()) ||
          w.currency?.toLowerCase().includes(search.toLowerCase()),
      )
    : wallets

  const closeModal = () => {
    setAdjustId(null)
    setAdjustData(null)
    setAdjAmount('')
    setAdjReason('')
    setAdjDir('credit')
  }

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Wallet Management</h1>
        <p className="text-sm text-muted mt-0.5">Freeze or unfreeze a user's wallet to pause their exchanges. Click Detail to view holds and transactions.</p>
      </div>

      <div className="flex gap-2 mt-4">
        <input
          type="text"
          value={search}
          onChange={(e) => setSearch(e.target.value)}
          placeholder="Search by email, name, or asset…"
          className="border border-paper2 rounded-md px-3 py-2 text-sm outline-none focus:border-gold w-72"
        />
      </div>

      <div className="bg-white border border-paper2 rounded-lg overflow-hidden mt-3">
        <div className="overflow-x-auto">
          <table className="w-full text-sm min-w-[750px]">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
                <th className="font-medium px-5 py-3">User</th>
                <th className="font-medium px-5 py-3">Currency</th>
                <th className="font-medium px-5 py-3">Balance</th>
                <th className="font-medium px-5 py-3">Status</th>
                <th className="font-medium px-5 py-3 text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading
                ? Array.from({ length: 5 }).map((_, i) => <TableRowSkeleton key={i} cols={5} />)
                : filtered.length === 0
                  ? <tr><td colSpan={5} className="px-5 py-10 text-center text-sm text-muted">No wallets found.</td></tr>
                  : filtered.map((w) => (
                    <tr key={w.id} className="hover:bg-paper/50">
                      <td className="px-5 py-3">
                        <p className="font-medium">{w.user?.name}</p>
                        <p className="text-xs text-muted font-mono">{w.user?.email}</p>
                      </td>
                      <td className="px-5 py-3 font-mono font-semibold">{w.currency}</td>
                      <td className="px-5 py-3 font-mono text-xs">{w.balance}</td>
                      <td className="px-5 py-3">
                        <StatusStamp status={w.frozen ? 'Frozen' : 'Active'} />
                      </td>
                      <td className="px-5 py-3 text-right whitespace-nowrap">
                        <Link href={`/admin/wallets/${w.id}`} className="text-xs font-medium text-muted hover:text-ink mr-3">Detail</Link>
                        {w.frozen
                          ? <button onClick={() => unfreeze.mutate(String(w.id))} className="text-xs font-medium text-emerald hover:underline mr-3">Unfreeze</button>
                          : <button onClick={() => freeze.mutate(String(w.id))} className="text-xs font-medium text-brick hover:underline mr-3">Freeze</button>
                        }
                        <button onClick={() => { setAdjustId(String(w.id)); setAdjustData({ name: w.user?.name ?? 'User', currency: w.currency }) }}
                          className="text-xs font-medium text-gold hover:underline">Adjust</button>
                      </td>
                    </tr>
                  ))
              }
            </tbody>
          </table>
        </div>
      </div>

      {adjustId && createPortal(
        <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4">
          <div className="bg-white rounded-lg w-full max-w-sm max-h-[90vh] overflow-y-auto">
            <div className="flex items-center justify-between px-5 py-4 border-b border-paper2">
              <h3 className="font-display font-semibold">Adjust balance ({adjustData?.currency})</h3>
              <button onClick={closeModal} className="w-8 h-8 rounded-md hover:bg-paper flex items-center justify-center">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M18 6L6 18M6 6l12 12"/></svg>
              </button>
            </div>
            <div className="p-5 space-y-4">
              <p className="text-sm">For: <strong>{adjustData?.name}</strong></p>
              <div className="flex gap-2">
                {(['credit', 'debit'] as const).map((d) => (
                  <button key={d} onClick={() => setAdjDir(d)}
                    className={`flex-1 text-sm py-2 rounded-md border transition-colors ${adjDir === d ? 'bg-ink text-white border-ink' : 'border-paper2 text-muted hover:bg-paper'}`}>
                    {d.charAt(0).toUpperCase() + d.slice(1)}
                  </button>
                ))}
              </div>
              <input type="text" inputMode="decimal" value={adjAmount} onChange={(e) => setAdjAmount(e.target.value)}
                placeholder="Amount" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono outline-none focus:border-gold" />
              <input type="text" value={adjReason} onChange={(e) => setAdjReason(e.target.value)}
                placeholder="Reason (required)" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
            </div>
            <div className="px-5 pb-5 flex gap-2">
              <button onClick={closeModal} className="flex-1 border border-ink/20 text-sm font-medium py-2.5 rounded-md hover:bg-paper transition-colors">Cancel</button>
              <button onClick={() => adjust.mutate(adjustId)} disabled={adjust.isPending || !adjAmount || !adjReason}
                className="flex-1 bg-ink text-white text-sm font-medium py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
                {adjust.isPending ? 'Applying…' : 'Apply'}
              </button>
            </div>
          </div>
        </div>,
        document.body
      )}
    </>
  )
}
