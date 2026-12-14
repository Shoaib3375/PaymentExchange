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
    <ol aria-label="Transfer progress" className="text-sm">
      {HAPPY_PATH.map((s, i) => {
        const at = reached(events, s)
        const done = onPath ? i < currentIdx || (i === currentIdx && s === 'completed') : at !== null
        const current = onPath && i === currentIdx && s !== 'completed'
        const status = done ? 'done' : current ? 'current' : 'todo'
        return (
          <li key={s} data-state={s} data-status={status} aria-current={current ? 'step' : undefined} className="relative flex items-start gap-3 pb-3 last:pb-0">
            {i < HAPPY_PATH.length - 1 && <span aria-hidden="true" className={`absolute left-[5px] top-4 bottom-0 w-px ${done ? 'bg-emerald/60' : 'bg-white/15'}`} />}
            <span aria-hidden="true" className={`relative mt-1 w-[11px] h-[11px] rounded-full shrink-0 ${done ? 'bg-emerald' : current ? 'bg-gold motion-safe:animate-pulse' : 'bg-white/20'}`} />
            <span className={done || current ? 'text-[#F3F6F4]' : 'text-[#8FA3AD]'}>
              {STATE_LABELS[s]}
              <span className="sr-only"> ({status === 'todo' ? 'upcoming' : status === 'done' ? 'done' : 'current'})</span>
            </span>
            {at && <span className="ml-auto text-[11px] font-mono text-[#8FA3AD]">{new Date(at).toLocaleTimeString()}</span>}
          </li>
        )
      })}
      {!onPath && (
        <li data-state={state} data-status="current" aria-current="step" className="flex items-center gap-3 pt-3">
          <span aria-hidden="true" className="w-[11px] h-[11px] rounded-full bg-brick shrink-0" />
          <span className="text-[#F3F6F4]">
            {STATE_LABELS[state] ?? state}
            <span className="sr-only"> (current)</span>
          </span>
        </li>
      )}
    </ol>
  )
}
