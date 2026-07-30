'use client'
import { useState } from 'react'
import { useSupportTickets, useCreateTicket, useSupportTicket, useAddTicketMessage } from '@/lib/hooks'
import StatusStamp from '@/components/shared/StatusStamp'
import type { SupportTicket, TicketMessage } from '@/lib/types'

function TicketDetail({ id, onBack }: { id: string; onBack: () => void }) {
  const { data: ticket, isLoading } = useSupportTicket(id)
  const addMessage = useAddTicketMessage(id)
  const [body, setBody] = useState('')

  const send = () => {
    if (!body.trim()) return
    addMessage.mutate({ body }, { onSuccess: () => setBody('') })
  }

  if (isLoading) return <p className="text-sm text-muted">Loading…</p>

  return (
    <>
      <button onClick={onBack} className="flex items-center gap-1.5 text-xs text-muted hover:text-ink mb-4">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M15 18l-6-6 6-6"/></svg>
        Back to tickets
      </button>
      <div className="flex items-center justify-between mb-4">
        <h2 className="font-display font-semibold">{ticket?.subject}</h2>
        <StatusStamp status={ticket?.status ?? ''} />
      </div>
      <div className="bg-white border border-paper2 rounded-lg divide-y divide-paper2 mb-4">
        {ticket?.messages?.map((m: TicketMessage) => (
          <div key={m.id} className={`p-4 ${m.from === 'admin' ? 'bg-paper' : ''}`}>
            <p className="text-xs font-mono text-muted mb-1">{m.from === 'admin' ? 'Support' : 'You'} · {new Date(m.created_at).toLocaleString()}</p>
            <p className="text-sm">{m.body}</p>
          </div>
        ))}
      </div>
      {ticket?.status === 'Open' && (
        <div className="flex gap-3">
          <textarea value={body} onChange={(e) => setBody(e.target.value)} rows={3} placeholder="Type your message…"
            className="flex-1 border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold resize-none" />
          <button onClick={send} disabled={addMessage.isPending}
            className="self-end bg-ink text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
            {addMessage.isPending ? '…' : 'Send'}
          </button>
        </div>
      )}
    </>
  )
}

export default function SupportPage() {
  const { data: tickets, isLoading } = useSupportTickets()
  const createTicket = useCreateTicket()
  const [selectedId, setSelectedId] = useState<string | null>(null)
  const [showForm, setShowForm] = useState(false)
  const [subject, setSubject] = useState('')
  const [body, setBody] = useState('')

  if (selectedId) return <TicketDetail id={selectedId} onBack={() => setSelectedId(null)} />

  return (
    <>
      <div className="flex items-center justify-between">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Support Tickets</h1>
          <p className="text-sm text-muted mt-0.5">Get help from our team</p>
        </div>
        <button onClick={() => setShowForm((s) => !s)} className="bg-ink text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors">
          New ticket
        </button>
      </div>

      {showForm && (
        <div className="bg-white border border-paper2 rounded-lg p-6 max-w-lg space-y-4">
          <h2 className="font-display font-semibold">New support ticket</h2>
          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Subject</label>
            <input type="text" value={subject} onChange={(e) => setSubject(e.target.value)} placeholder="Briefly describe your issue"
              className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
          </div>
          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Message</label>
            <textarea value={body} onChange={(e) => setBody(e.target.value)} rows={4} placeholder="Describe your issue in detail…"
              className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold resize-none" />
          </div>
          <button onClick={() => createTicket.mutate({ subject, body }, { onSuccess: () => { setShowForm(false); setSubject(''); setBody('') } })}
            disabled={createTicket.isPending}
            className="w-full bg-emerald text-white font-medium text-sm py-3 rounded-md hover:bg-emerald/90 transition-colors disabled:opacity-60">
            {createTicket.isPending ? 'Submitting…' : 'Submit ticket'}
          </button>
        </div>
      )}

      <div className="bg-white border border-paper2 rounded-lg divide-y divide-paper2">
        {isLoading ? <p className="p-8 text-center text-sm text-muted">Loading…</p> :
        tickets?.length === 0 ? <p className="p-8 text-center text-sm text-muted">No tickets yet.</p> :
        tickets?.map((t: SupportTicket) => (
          <button key={t.id} onClick={() => setSelectedId(String(t.id))}
            className="w-full flex items-center justify-between p-5 hover:bg-paper/50 transition-colors text-left">
            <div>
              <p className="font-medium text-sm">{t.subject}</p>
              <p className="text-xs text-muted font-mono mt-0.5">{t.reference} · {new Date(t.created_at).toLocaleDateString()}</p>
            </div>
            <StatusStamp status={t.status} />
          </button>
        ))}
      </div>
    </>
  )
}
