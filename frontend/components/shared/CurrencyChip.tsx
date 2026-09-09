'use client'
import type { Currency } from '@/lib/types'
import { getCurrencyImage } from '@/lib/utils'

interface Props {
  currency: Currency
}

export default function CurrencyChip({ currency: c }: Props) {
  return (
    <div className="curr-chip bg-white border border-paper2 rounded-lg p-4 flex items-center gap-3.5">
      <div className="w-10 h-10 rounded-full bg-paper2 flex items-center justify-center shrink-0 font-display font-bold text-sm overflow-hidden flex-shrink-0">
        {c.image_path ? (
          <img
            src={getCurrencyImage(c) ?? ''}
            alt={c.code}
            className="w-full h-full object-cover"
            onError={(e) => {
              e.currentTarget.style.display = 'none'
              e.currentTarget.parentElement!.textContent = c.symbol
            }}
          />
        ) : (
          c.symbol
        )}
      </div>
      <div className="min-w-0">
        <div className="flex items-center gap-1.5">
          <p className="font-mono font-semibold text-sm">{c.code}</p>
          <span
            className={`text-[10px] font-medium px-1.5 py-0.5 rounded ${
              c.type === 'crypto'
                ? 'bg-gold/10 text-goldDark'
                : c.type === 'stablecoin'
                  ? 'bg-emerald/10 text-emerald'
                  : 'bg-ink/8 text-muted'
            }`}
          >
            {c.type}
          </span>
        </div>
        <p className="text-xs text-muted truncate mt-0.5">{c.name}</p>
        {c.show_rate && (
          <p className="text-[11px] font-mono text-ink/60 mt-0.5">
            {Number(c.rate_to_base).toFixed(4)}
          </p>
        )}
      </div>
    </div>
  )
}
