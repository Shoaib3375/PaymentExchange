'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminBroadcastApi } from '@/lib/api/admin'
import type { Broadcast } from '@/lib/types'

export default function AdminNotificationsPage() {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery({
    queryKey: ['admin-broadcasts'],
    queryFn: () => AdminBroadcastApi.list().then((r) => r.data.data ?? r.data),
  })
  const [title, setTitle] = useState('')
  const [message, setMessage] = useState('')
  const [showForm, setShowForm] = useState(false)

  const create = useMutation({
    mutationFn: () => AdminBroadcastApi.create({ title, message }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-broadcasts'] })
      toast.success('Broadcast sent')
      setShowForm(false); setTitle(''); setMessage('')
    },
    onError: () => toast.error('Failed to send broadcast'),
  })

  const broadcasts: Broadcast[] = data ?? []

  return (
    <>
      <div className="flex items-center justify-between">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Broadcasts</h1>
          <p className="text-sm text-muted mt-0.5">Send platform-wide notifications to all users</p>
        </div>
        <button onClick={() => setShowForm((s) => !s)}
          className="bg-ink text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors">
          New broadcast
        </button>
      </div>

      {showForm && (
        <div className="bg-white border border-paper2 rounded-lg p-6 max-w-lg space-y-4">
          <h3 className="font-display font-semibold">New broadcast</h3>
          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Title</label>
            <input type="text" value={title} onChange={(e) => setTitle(e.target.value)}
              placeholder="e.g. Scheduled maintenance"
              className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
          </div>
          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Message</label>
            <textarea value={message} onChange={(e) => setMessage(e.target.value)} rows={3}
              placeholder="Message body…"
              className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold resize-none" />
          </div>
          <div className="flex gap-2">
            <button onClick={() => setShowForm(false)}
              className="flex-1 border border-paper2 text-sm py-2.5 rounded-md hover:bg-paper transition-colors">
              Cancel
            </button>
            <button onClick={() => create.mutate()} disabled={create.isPending || !title || !message}
              className="flex-1 bg-ink text-white text-sm py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
              {create.isPending ? 'Sending…' : 'Send broadcast'}
            </button>
          </div>
        </div>
      )}

      <div className="space-y-3">
        {isLoading ? (
          <p className="text-sm text-muted">Loading…</p>
        ) : broadcasts.length === 0 ? (
          <div className="bg-white border border-paper2 rounded-lg p-10 text-center">
            <p className="text-sm text-muted">No broadcasts sent yet.</p>
          </div>
        ) : broadcasts.map((b) => (
          <div key={b.id} className="bg-white border border-paper2 rounded-lg p-5">
            <div className="flex items-start justify-between gap-4">
              <div>
                <p className="font-display font-semibold">{b.title}</p>
                <p className="text-sm text-muted mt-1">{b.message}</p>
              </div>
              <p className="text-xs text-muted font-mono shrink-0">
                {new Date(b.created_at).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })}
              </p>
            </div>
          </div>
        ))}
      </div>
    </>
  )
}
