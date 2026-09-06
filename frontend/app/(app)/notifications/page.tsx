'use client'
import Link from 'next/link'
import { useNotifications, useMarkAllRead, useMarkRead } from '@/lib/hooks'
import type { UserNotification } from '@/lib/types'

export default function NotificationsPage() {
  const { data: notifications, isLoading } = useNotifications()
  const markAll = useMarkAllRead()
  const markOne = useMarkRead()
  const unread = notifications?.filter((n: UserNotification) => !n.read_at).length ?? 0

  return (
    <>
      <div className="flex items-center justify-between">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Notifications</h1>
          <p className="text-sm text-muted mt-0.5">{unread} unread</p>
        </div>
        {unread > 0 && (
          <button onClick={() => markAll.mutate()} disabled={markAll.isPending}
            className="text-sm font-medium text-emerald hover:underline disabled:opacity-60">
            Mark all read
          </button>
        )}
      </div>

      <div className="bg-white border border-paper2 rounded-lg divide-y divide-paper2">
        {isLoading ? (
          <p className="p-8 text-center text-sm text-muted">Loading…</p>
        ) : notifications?.length === 0 ? (
          <p className="p-8 text-center text-sm text-muted">No notifications.</p>
        ) : notifications?.map((n: UserNotification) => (
          <div key={n.id} className={`flex gap-4 p-5 ${!n.read_at ? 'bg-gold/5' : ''}`}>
            <span className={`mt-0.5 w-8 h-8 shrink-0 rounded-full flex items-center justify-center ${!n.read_at ? 'bg-gold/15 text-goldDark' : 'bg-paper text-muted'}`}>
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2"><path d="M6 8a6 6 0 0112 0c0 5 2 6 2 6H4s2-1 2-6z"/><path d="M9.5 21a2.5 2.5 0 005 0"/></svg>
            </span>
            <div className="flex-1">
              <p className="text-sm">{n.data?.message}</p>
              {n.data?.link && (
                <Link
                  href={n.data.link}
                  onClick={() => { if (!n.read_at) markOne.mutate(n.id) }}
                  className="inline-flex items-center gap-1 text-xs text-gold hover:underline mt-1"
                >
                  View details
                  <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M9 18l6-6-6-6"/></svg>
                </Link>
              )}
              <p className="text-xs text-muted mt-1 font-mono">{new Date(n.created_at).toLocaleString()}</p>
            </div>
            {!n.read_at && (
              <button onClick={() => markOne.mutate(n.id)} className="text-xs text-muted hover:text-ink shrink-0">Mark read</button>
            )}
          </div>
        ))}
      </div>
    </>
  )
}
