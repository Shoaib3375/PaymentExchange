'use client'
import { LABEL_PAYIN, SEND_EXACT } from '@/lib/privateSend/copy'
import { formatCountdown, networkLabel } from '@/lib/privateSend/format'
import { useCountdown } from '@/lib/privateSend/hooks'
import type { PsPayIn } from '@/lib/privateSend/types'
import { AssetBadge, CopyButton } from './ui'

interface Props {
  payin: PsPayIn
  deadline?: string | null
}

/**
 * Where to send, how much and on which network. Rendered only when the server returned a pay-in. This is the
 * deposit address (pay-in), not the recipient address. No QR code is drawn: the app has no QR component.
 */
export function PayInInstructions({ payin, deadline }: Props) {
  const left = useCountdown(deadline)
  const network = `${networkLabel(payin.network)} (${payin.network})`
  return (
    <section aria-label="Deposit instructions" className="space-y-3 rounded-xl border-2 border-gold/50 bg-[#0B1319] p-4">
      <div className="flex items-center justify-between gap-2">
        <h2 className="font-display font-bold text-base text-[#F3F6F4]">{LABEL_PAYIN}</h2>
        <span className="shrink-0 whitespace-nowrap px-2 py-0.5 rounded-full bg-gold text-ink text-[10px] font-mono font-bold uppercase tracking-wider">Pay-in: send here</span>
      </div>
      <p className="flex items-center gap-2 rounded-lg bg-white/5 px-3 py-2">
        <AssetBadge asset={payin.asset} />
        <span className="font-mono font-bold text-lg">{payin.asset}</span>
        <span className="text-sm text-[#8FA3AD]">on</span>
        <span data-testid="ps-payin-network" className="font-mono font-bold text-lg">{network}</span>
      </p>
      <dl className="space-y-3 text-sm">
        <div>
          <dt className="text-[11px] font-mono uppercase tracking-wider text-[#8FA3AD]">Exact amount to send</dt>
          <dd className="mt-1 flex flex-wrap items-center justify-between gap-2">
            <span data-testid="ps-payin-amount" className="font-mono text-xl font-bold">{payin.amount} {payin.asset}</span>
            <CopyButton value={payin.amount} label="amount" />
          </dd>
        </div>
        <div>
          <dt className="text-[11px] font-mono uppercase tracking-wider text-[#8FA3AD]">Deposit address</dt>
          <dd className="mt-1 space-y-2">
            <span data-testid="ps-payin-address" className="block font-mono break-all select-all text-[#F3F6F4]">{payin.address}</span>
            <CopyButton value={payin.address} label="address" />
          </dd>
        </div>
        {payin.extra_id && (
          <div>
            <dt className="text-[11px] font-mono uppercase tracking-wider text-[#8FA3AD]">Memo or tag (required)</dt>
            <dd className="mt-1 flex flex-wrap items-center justify-between gap-2">
              <span data-testid="ps-payin-memo" className="font-mono break-all">{payin.extra_id}</span>
              <CopyButton value={payin.extra_id} label="memo" />
            </dd>
          </div>
        )}
        {deadline && (
          <div>
            <dt className="text-[11px] font-mono uppercase tracking-wider text-[#8FA3AD]">Send before</dt>
            <dd className="mt-1 font-mono">
              {new Date(deadline).toLocaleString()}
              {left > 0 && <span className="ml-2 text-[#8FA3AD]">({formatCountdown(left)} left)</span>}
            </dd>
          </div>
        )}
      </dl>
      <p className="text-sm">{SEND_EXACT}</p>
      <p className="text-sm font-medium text-gold">Send only {payin.asset} on {networkLabel(payin.network)}. Other assets or networks can be lost.</p>
    </section>
  )
}
