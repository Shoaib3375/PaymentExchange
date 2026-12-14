import { Fragment } from 'react'

const STEPS = ['Amount', 'Recipient', 'Confirm'] as const

/** Three-step progress list. The current step carries aria-current. */
export function Stepper({ step }: { step: 1 | 2 | 3 }) {
  return (
    <div>
      <ol aria-label="Progress" className="flex items-center gap-2">
        {STEPS.map((name, i) => {
          const n = i + 1
          const done = n < step
          const current = n === step
          return (
            <Fragment key={name}>
              <li aria-current={current ? 'step' : undefined} className="flex items-center gap-2">
                <span
                  aria-hidden="true"
                  className={`w-6 h-6 rounded-full text-[11px] font-mono font-bold flex items-center justify-center border ${
                    current ? 'bg-gold text-ink border-gold' : done ? 'bg-emerald/20 text-[#4CC38A] border-emerald/50' : 'text-[#8FA3AD] border-white/15'
                  }`}
                >
                  {done ? '✓' : n}
                </span>
                <span className={`text-xs font-mono uppercase tracking-wider ${current ? 'text-[#F3F6F4]' : 'text-[#8FA3AD]'}`}>
                  {name}
                  <span className="sr-only">{done ? ' (done)' : current ? ' (current)' : ''}</span>
                </span>
              </li>
              {i < STEPS.length - 1 && <li aria-hidden="true" className="flex-1 h-px bg-white/10" />}
            </Fragment>
          )
        })}
      </ol>
      <p className="mt-2 text-[11px] font-mono text-[#8FA3AD] sm:sr-only">Step {step} of 3</p>
    </div>
  )
}
