import { STATE_LABELS } from '@/lib/privateSend/copy'
import type { TransferState } from '@/lib/privateSend/types'

const TONE: Record<TransferState, 'ok' | 'active' | 'bad' | 'neutral'> = {
  completed: 'ok',
  awaiting_deposit: 'active',
  deposit_detected: 'active',
  processing: 'active',
  payout_pending: 'active',
  create_requested: 'active',
  provider_review: 'active',
  create_unknown: 'bad',
  create_failed: 'bad',
  failed: 'bad',
  expired: 'bad',
  abandoned: 'bad',
  refund_pending: 'neutral',
  refunded: 'neutral',
}

const CLS = {
  ok: 'bg-emerald/15 text-[#4CC38A] border-emerald/40',
  active: 'bg-gold/15 text-gold border-gold/30',
  bad: 'bg-brick/15 text-[#FF7B72] border-brick/50',
  neutral: 'bg-white/10 text-[#F3F6F4] border-white/20',
} as const
const CLS_LIGHT = {
  ok: 'bg-emerald/10 text-emerald border-emerald/30',
  active: 'bg-gold/15 text-goldDark border-gold/40',
  bad: 'bg-brick/10 text-brick border-brick/30',
  neutral: 'bg-paper2 text-ink border-paper2',
} as const

/** State name with a tone. Text always shows, colour is never the only signal. */
export function StatePill({ state, tone = 'dark' }: { state: TransferState; tone?: 'dark' | 'light' }) {
  const kind = TONE[state] ?? 'neutral'
  const cls = tone === 'dark' ? CLS[kind] : CLS_LIGHT[kind]
  return (
    <span className={`inline-block px-2.5 py-0.5 rounded-full border text-[10px] font-mono font-bold tracking-wider uppercase ${cls}`}>
      {STATE_LABELS[state] ?? state}
    </span>
  )
}
