'use client'

import { PrivateSendWizard } from '@/components/private-send/PrivateSendWizard'
import { PAGE_TITLE } from '@/lib/privateSend/copy'

export default function PrivateSendPage() {
  return (
    <main className="mx-auto max-w-xl px-4 py-10 space-y-6">
      <h1 className="text-2xl font-semibold">{PAGE_TITLE}</h1>
      <div className="bg-[#13222C]/90 border border-gold/20 rounded-2xl p-6 shadow-2xl">
        <PrivateSendWizard />
      </div>
    </main>
  )
}
