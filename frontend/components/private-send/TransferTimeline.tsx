import { STATE_LABELS } from '@/lib/privateSend/copy'
import type { PsTransferEvent, TransferState } from '@/lib/privateSend/types'

/** The normal path. Off-path states (unknown, failed, review, refund, expired) are shown as the current step only. */
const HAPPY_PATH: TransferState[] = ['awaiting_deposit', 'deposit_detected', 'processing', 'payout_pending', 'completed']

interface Props {
  state: TransferState
  events: PsTransferEvent[]
}

function reached(events: PsTransferEvent[], state: TransferState): string | null {
  return events.find((e) => e.state === state)?.at ?? null
}

/** Timeline for all 14 states. Every state has a label; only the happy path is drawn as steps. */
export function TransferTimeline({ state, events }: Props) {
  const onPath = HAPPY_PATH.includes(state)
  const currentIdx = HAPPY_PATH.indexOf(state)

  return (
    <ol aria-label="Transfer progress" className="space-y-2 text-sm">
      {HAPPY_PATH.map((s, i) => {
        const at = reached(events, s)
        const done = onPath ? i < currentIdx || (i === currentIdx && s === 'completed') : at !== null
        const current = onPath && i === currentIdx && s !== 'completed'
        return (
          <li key={s} data-state={s} data-status={done ? 'done' : current ? 'current' : 'todo'} className="flex items-center gap-2">
            <span className={`w-2 h-2 rounded-full ${done ? 'bg-emerald' : current ? 'bg-gold animate-pulse' : 'bg-white/20'}`} />
            <span className={done || current ? 'text-[#F3F6F4]' : 'text-[#8FA3AD]'}>{STATE_LABELS[s]}</span>
            {at && <span className="ml-auto text-[11px] font-mono text-[#8FA3AD]">{new Date(at).toLocaleTimeString()}</span>}
          </li>
        )
      })}
      {!onPath && (
        <li data-state={state} data-status="current" className="flex items-center gap-2">
          <span className="w-2 h-2 rounded-full bg-brick" />
          <span className="text-[#F3F6F4]">{STATE_LABELS[state] ?? state}</span>
        </li>
      )}
    </ol>
  )
}
