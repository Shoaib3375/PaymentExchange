'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminSupportApi } from '@/lib/api/admin'
import StatusStamp from '@/components/shared/StatusStamp'
import { TableRowSkeleton } from '@/components/shared/Skeleton'
import type { SupportTicket, TicketMessage } from '@/lib/types'

function TicketDetail({ id, onBack }: { id: string; onBack: () => void }) {
  const qc = useQueryClient()
  const { data: ticket, isLoading } = useQuery({
    queryKey: ['admin-ticket', id],
    queryFn: () => AdminSupportApi.show(id).then((r) => r.data.data ?? r.data),
  })
  const [body, setBody] = useState('')

  const reply = useMutation({
    mutationFn: () => AdminSupportApi.reply(id, { body }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-ticket', id] }); toast.success('Reply sent'); setBody('') },
    onError: () => toast.error('Failed to send reply'),
  })
  const close = useMutation({
    mutationFn: () => AdminSupportApi.close(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-ticket', id] }); qc.invalidateQueries({ queryKey: ['admin-support'] }); toast.success('Ticket closed') },
    onError: () => toast.error('Failed to close ticket'),
  })

  if (isLoading) return <p className="text-sm text-muted">Loading…</p>

  return (
    <>
      <button onClick={onBack} className="flex items-center gap-1.5 text-xs text-muted hover:text-ink mb-4">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M15 18l-6-6 6-6"/></svg>
        Back to tickets
      </button>
      <div className="flex items-center justify-between mb-4">
        <h2 className="font-display font-semibold">{ticket?.subject}</h2>
        <div className="flex items-center gap-3">
          <StatusStamp status={ticket?.status ?? ''} />
          {ticket?.status === 'Open' && (
            <button onClick={() => close.mutate()} disabled={close.isPending}
              className="text-xs font-medium text-brick hover:underline disabled:opacity-60">
              Close ticket
            </button>
          )}
        </div>
      </div>
      <div className="bg-white border border-paper2 rounded-lg divide-y divide-paper2 mb-4">
        {ticket?.messages?.map((m: TicketMessage) => (
          <div key={m.id} className={`p-4 ${m.from === 'admin' ? 'bg-paper' : ''}`}>
            <p className="text-xs font-mono text-muted mb-1">
              {m.from === 'admin' ? '🛡 Support' : '👤 User'} · {new Date(m.created_at).toLocaleString()}
            </p>
            <p className="text-sm">{m.body}</p>
          </div>
        ))}
      </div>
      {ticket?.status === 'Open' && (
        <div className="flex gap-3">
          <textarea value={body} onChange={(e) => setBody(e.target.value)} rows={3}
            placeholder="Type your reply…"
            className="flex-1 border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold resize-none" />
          <button onClick={() => reply.mutate()} disabled={reply.isPending || !body.trim()}
            className="self-end bg-ink text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
            {reply.isPending ? '…' : 'Reply'}
          </button>
        </div>
      )}
    </>
  )
}

export default function AdminSupportPage() {
  const { data, isLoading } = useQuery({
    queryKey: ['admin-support'],
    queryFn: () => AdminSupportApi.list().then((r) => r.data),
  })
  const [selectedId, setSelectedId] = useState<string | null>(null)
  const tickets: SupportTicket[] = data?.data ?? data ?? []

  if (selectedId) return <TicketDetail id={selectedId} onBack={() => setSelectedId(null)} />

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Support Tickets</h1>
        <p className="text-sm text-muted mt-0.5">{tickets.filter((t) => t.status === 'Open').length} open</p>
      </div>
      <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2">
                <th className="font-medium px-5 py-3">Ref</th>
                <th className="font-medium px-5 py-3">Subject</th>
                <th className="font-medium px-5 py-3">Status</th>
                <th className="font-medium px-5 py-3">Date</th>
                <th className="font-medium px-5 py-3">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading ? Array.from({ length: 4 }).map((_, i) => <TableRowSkeleton key={i} cols={5} />) :
              tickets.length === 0 ? <tr><td colSpan={5} className="px-5 py-10 text-center text-sm text-muted">No tickets.</td></tr> :
              tickets.map((t) => (
                <tr key={t.id} className="hover:bg-paper/50">
                  <td className="px-5 py-3 font-mono text-xs text-muted">{t.reference}</td>
                  <td className="px-5 py-3 font-medium">{t.subject}</td>
                  <td className="px-5 py-3"><StatusStamp status={t.status} /></td>
                  <td className="px-5 py-3 text-muted font-mono text-xs">{new Date(t.created_at).toLocaleDateString()}</td>
                  <td className="px-5 py-3">
                    <button onClick={() => setSelectedId(String(t.id))} className="text-xs font-medium text-emerald hover:underline">View</button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </>
  )
}
