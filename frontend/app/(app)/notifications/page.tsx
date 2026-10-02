'use client'
import { useState, useMemo } from 'react'
import Link from 'next/link'
import { useNotifications, useMarkAllRead, useMarkRead } from '@/lib/hooks'
import type { UserNotification } from '@/lib/types'

// ── Icon helpers ──────────────────────────────────────────────────────────────
type IconType = 'completed' | 'failed' | 'payout' | 'deposit' | 'swap' | 'bell'

function detectType(n: UserNotification): IconType {
  const msg = (n.data?.message ?? '').toLowerCase()
  if (msg.includes('complet'))            return 'completed'
  if (msg.includes('fail') || msg.includes('rejected') || msg.includes('error')) return 'failed'
  if (msg.includes('payout') || msg.includes('sent') || msg.includes('paid out')) return 'payout'
  if (msg.includes('deposit') || msg.includes('received') || msg.includes('confirmed')) return 'deposit'
  if (msg.includes('swap') || msg.includes('order') || msg.includes('exchange')) return 'swap'
  return 'bell'
}

const ICON_RING: Record<IconType, string> = {
  completed: 'bg-emerald-50 text-emerald-600',
  failed:    'bg-red-50 text-red-500',
  payout:    'bg-purple-50 text-purple-600',
  deposit:   'bg-blue-50 text-blue-600',
  swap:      'bg-amber-50 text-amber-600',
  bell:      'bg-paper text-muted',
}

const ICON_RING_UNREAD: Record<IconType, string> = {
  completed: 'bg-emerald-100 text-emerald-700',
  failed:    'bg-red-100 text-red-600',
  payout:    'bg-purple-100 text-purple-700',
  deposit:   'bg-blue-100 text-blue-700',
  swap:      'bg-amber-100 text-amber-700',
  bell:      'bg-gold/15 text-goldDark',
}

function NotifIcon({ type, unread }: { type: IconType; unread: boolean }) {
  const cls = unread ? ICON_RING_UNREAD[type] : ICON_RING[type]
  return (
    <span className={`mt-0.5 w-8 h-8 shrink-0 rounded-full flex items-center justify-center ${cls}`}>
      {type === 'completed' && (
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.4">
          <path d="M20 6L9 17l-5-5"/>
        </svg>
      )}
      {type === 'failed' && (
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.4">
          <circle cx="12" cy="12" r="9"/><path d="M12 7v6M12 16.5v.5"/>
        </svg>
      )}
      {type === 'payout' && (
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
          <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
          <path d="M9 12l2 2 4-4"/>
        </svg>
      )}
      {type === 'deposit' && (
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
          <path d="M12 3v14M5 10l7 7 7-7"/>
          <path d="M4 20h16"/>
        </svg>
      )}
      {type === 'swap' && (
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
          <path d="M7 16V4m0 0L3 8m4-4l4 4M17 8v12m0 0l4-4m-4 4l-4-4"/>
        </svg>
      )}
      {type === 'bell' && (
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2">
          <path d="M6 8a6 6 0 0112 0c0 5 2 6 2 6H4s2-1 2-6z"/>
          <path d="M9.5 21a2.5 2.5 0 005 0"/>
        </svg>
      )}
    </span>
  )
}

// ── Date grouping ─────────────────────────────────────────────────────────────
function dateLabel(iso: string): string {
  const d = new Date(iso)
  const today = new Date()
  const yesterday = new Date()
  yesterday.setDate(today.getDate() - 1)
  if (d.toDateString() === today.toDateString())     return 'Today'
  if (d.toDateString() === yesterday.toDateString()) return 'Yesterday'
  return d.toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' })
}

function groupByDate(items: UserNotification[]): { label: string; items: UserNotification[] }[] {
  const map = new Map<string, UserNotification[]>()
  for (const n of items) {
    const lbl = dateLabel(n.created_at)
    if (!map.has(lbl)) map.set(lbl, [])
    map.get(lbl)!.push(n)
  }
  return Array.from(map.entries()).map(([label, items]) => ({ label, items }))
}

// ── Row ───────────────────────────────────────────────────────────────────────
function NotifRow({ n, onRead }: { n: UserNotification; onRead: (id: string) => void }) {
  const type = detectType(n)
  const isUnread = !n.read_at

  return (
    <div className={`flex gap-4 p-5 transition-colors ${isUnread ? 'bg-gold/5 hover:bg-gold/10' : 'hover:bg-paper/50'}`}>
      <NotifIcon type={type} unread={isUnread} />

      <div className="flex-1 min-w-0">
        <p className={`text-sm leading-snug ${isUnread ? 'font-medium text-ink' : 'text-ink/80'}`}>
          {n.data?.message}
        </p>
        {n.data?.link ? (
          <Link
            href={n.data.link}
            onClick={() => { if (isUnread) onRead(n.id) }}
            className="inline-flex items-center gap-1 text-xs text-gold hover:underline mt-1.5"
          >
            View details
            <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M9 18l6-6-6-6"/></svg>
          </Link>
        ) : (
          <Link
            href="/exchange"
            onClick={() => { if (isUnread) onRead(n.id) }}
            className="inline-flex items-center gap-1 text-xs text-muted hover:text-gold hover:underline mt-1.5"
          >
            Go to exchange →
          </Link>
        )}
        <p className="text-xs text-muted mt-1 font-mono">
          {new Date(n.created_at).toLocaleString('en-US', { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' })}
        </p>
      </div>

      {isUnread && (
        <button
          onClick={() => onRead(n.id)}
          className="text-xs text-muted hover:text-ink shrink-0 self-start pt-0.5 transition-colors"
          title="Mark as read"
        >
          Mark read
        </button>
      )}
    </div>
  )
}

// ── Page ──────────────────────────────────────────────────────────────────────
type FilterTab = 'all' | 'unread'

export default function NotificationsPage() {
  const { data: notifications, isLoading } = useNotifications()
  const markAll = useMarkAllRead()
  const markOne = useMarkRead()

  const [filter, setFilter] = useState<FilterTab>('all')

  const all: UserNotification[] = notifications ?? []
  const unreadCount = all.filter(n => !n.read_at).length

  const visible = useMemo(() => {
    return filter === 'unread' ? all.filter(n => !n.read_at) : all
  }, [all, filter])

  const groups = useMemo(() => groupByDate(visible), [visible])

  const handleMarkOne = (id: string) => markOne.mutate(id)

  return (
    <div className="space-y-5">
      {/* Header */}
      <div className="flex items-start justify-between gap-4">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Notifications</h1>
          <p className="text-sm text-muted mt-0.5">
            {unreadCount > 0 ? `${unreadCount} unread` : 'All caught up'}
          </p>
        </div>
        {unreadCount > 0 && (
          <button
            onClick={() => markAll.mutate()}
            disabled={markAll.isPending}
            className="text-sm font-medium text-emerald hover:underline disabled:opacity-60 shrink-0 mt-1"
          >
            {markAll.isPending ? 'Marking…' : 'Mark all read'}
          </button>
        )}
      </div>

      {/* Filter tabs */}
      <div className="flex gap-1 bg-paper2 rounded-xl p-1 w-fit">
        {(['all', 'unread'] as FilterTab[]).map(f => (
          <button
            key={f}
            onClick={() => setFilter(f)}
            className={`flex items-center gap-1.5 px-4 py-2 rounded-lg text-sm font-medium transition-all ${filter === f ? 'bg-white text-ink shadow-sm' : 'text-muted hover:text-ink'}`}
          >
            {f === 'all' ? 'All' : 'Unread'}
            {f === 'unread' && unreadCount > 0 && (
              <span className="bg-gold/20 text-goldDark font-mono text-[10px] px-1.5 py-0.5 rounded-full">
                {unreadCount}
              </span>
            )}
          </button>
        ))}
      </div>

      {/* Body */}
      {isLoading ? (
        <div className="bg-white border border-paper2 rounded-lg divide-y divide-paper2">
          {Array.from({ length: 4 }).map((_, i) => (
            <div key={i} className="flex gap-4 p-5 animate-pulse">
              <div className="w-8 h-8 rounded-full bg-paper2 shrink-0" />
              <div className="flex-1 space-y-2">
                <div className="h-3.5 bg-paper2 rounded w-3/4" />
                <div className="h-3 bg-paper2 rounded w-1/3" />
              </div>
            </div>
          ))}
        </div>
      ) : visible.length === 0 ? (
        <div className="bg-white border border-paper2 rounded-lg p-12 text-center">
          <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" className="mx-auto mb-3 opacity-30">
            <path d="M6 8a6 6 0 0112 0c0 5 2 6 2 6H4s2-1 2-6z"/>
            <path d="M9.5 21a2.5 2.5 0 005 0"/>
          </svg>
          <p className="text-sm font-medium">
            {filter === 'unread' ? 'No unread notifications' : 'No notifications yet'}
          </p>
          <p className="text-xs text-muted mt-1 mb-4">
            {filter === 'unread'
              ? "You're all caught up."
              : 'Start an exchange to receive status updates here.'}
          </p>
          {filter === 'unread' ? (
            <button onClick={() => setFilter('all')} className="text-sm font-medium text-emerald hover:underline">
              View all notifications
            </button>
          ) : (
            <Link href="/exchange" className="text-sm font-medium text-emerald hover:underline">
              Start an exchange →
            </Link>
          )}
        </div>
      ) : (
        <div className="space-y-4">
          {groups.map(({ label, items }) => (
            <div key={label}>
              {/* Date group header */}
              <p className="text-xs font-medium text-muted uppercase tracking-wide px-1 mb-1.5">{label}</p>
              <div className="bg-white border border-paper2 rounded-lg divide-y divide-paper2 overflow-hidden">
                {items.map(n => (
                  <NotifRow key={n.id} n={n} onRead={handleMarkOne} />
                ))}
              </div>
            </div>
          ))}
        </div>
      )}
    </div>
  )
}
