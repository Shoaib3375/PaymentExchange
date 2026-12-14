'use client'
import Link from 'next/link'
import { HistoryList } from '@/components/private-send/HistoryList'
import { PrivacyNotice } from '@/components/private-send/PrivacyNotice'

export default function PrivateSendHistoryPage() {
  return (
    <div className="space-y-4 max-w-3xl">
      <div className="flex items-center justify-between gap-3">
        <h1 className="text-xl font-semibold text-ink">Private send history</h1>
        <Link href="/private-send" className="inline-flex items-center min-h-[44px] px-4 rounded-lg bg-gold text-ink text-sm font-semibold hover:opacity-90">New private send</Link>
      </div>
      <HistoryList />
      <PrivacyNotice tone="light" />
    </div>
  )
}
