import { HOW_IT_WORKS } from '@/lib/privateSend/copy'

/** Three short lines under the widget. */
export function HowItWorks() {
  return (
    <ol aria-label="How it works" className="mt-6 grid gap-3 sm:grid-cols-3 text-xs text-[#8FA3AD]">
      {HOW_IT_WORKS.map(([title, body], i) => (
        <li key={title} className="flex gap-2 sm:block">
          <span className="font-mono text-gold font-bold sm:block">{i + 1}</span>
          <span>
            <span className="block text-[#F3F6F4] font-medium">{title}</span>
            <span className="hidden sm:block mt-0.5">{body}</span>
          </span>
        </li>
      ))}
    </ol>
  )
}
