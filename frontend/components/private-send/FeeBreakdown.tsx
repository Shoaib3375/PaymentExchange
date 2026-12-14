import { FEE_BLOCKED, FEE_WARNING } from '@/lib/privateSend/copy'
import { networkLabel, trimDecimal } from '@/lib/privateSend/format'
import type { PsFee, PsQuote } from '@/lib/privateSend/types'

interface Props {
  quote: Pick<PsQuote, 'asset' | 'network' | 'receive_amount' | 'deposit_amount' | 'provider_warning'> & { fee: PsFee }
}

const LEVEL = {
  ok: { text: 'Fee OK', cls: 'bg-emerald/15 text-[#4CC38A] border-emerald/40' },
  warning: { text: 'High fee', cls: 'bg-gold/15 text-gold border-gold/40' },
  block: { text: 'Fee too high', cls: 'bg-brick/15 text-[#FF7B72] border-brick/50' },
} as const

/** Non-interactive summary of what the recipient gets, what the sender needs to send and the fee. */
export function FeeBreakdown({ quote }: Props) {
  const { fee } = quote
  const level = LEVEL[fee.level]
  return (
    <section aria-label="Fee breakdown" className="rounded-xl bg-[#0B1319]/80 border border-gold/10 p-3 space-y-2">
      <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1.5 text-sm">
        <dt className="text-[#8FA3AD]">Recipient gets</dt>
        <dd data-testid="ps-receive" className="text-right font-semibold font-tab">{trimDecimal(quote.receive_amount)} {quote.asset}</dd>
        <dt className="text-[#8FA3AD]">You send</dt>
        <dd data-testid="ps-deposit" className="text-right font-semibold font-tab">{trimDecimal(quote.deposit_amount)} {quote.asset}</dd>
        <dt className="text-[#8FA3AD]">Fee</dt>
        <dd data-testid="ps-fee" className="text-right font-semibold font-tab">
          {trimDecimal(fee.amount)} {quote.asset} ({trimDecimal(fee.percent)}%){' '}
          <span data-testid="ps-fee-level" className={`ml-1 inline-block px-2 py-0.5 rounded-full border text-[10px] font-bold uppercase tracking-wider ${level.cls}`}>{level.text}</span>
        </dd>
        <dt className="text-[#8FA3AD]">Network</dt>
        <dd className="text-right font-semibold font-tab">{networkLabel(quote.network)} ({quote.network})</dd>
      </dl>
      <p className="text-[11px] font-mono text-[#8FA3AD]">
        Warning at {trimDecimal(fee.warn_threshold_percent)}%, blocked at {trimDecimal(fee.block_threshold_percent)}%.
      </p>
      {quote.provider_warning && <p role="note" className="text-xs text-gold">{quote.provider_warning}</p>}
      {fee.level === 'warning' && <p role="note" className="text-sm text-gold">{FEE_WARNING}</p>}
      {fee.level === 'block' && (
        <p role="alert" data-testid="ps-fee-blocked" className="rounded-lg border border-brick/50 bg-brick/10 p-2 text-sm">{FEE_BLOCKED}</p>
      )}
    </section>
  )
}
