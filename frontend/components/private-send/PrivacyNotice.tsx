import { COMPLIANCE_NOTE, PRIVACY_NOTICE } from '@/lib/privateSend/copy'

/** The plain statement of what private routing does and does not do. Shown under every step. */
export function PrivacyNotice({ tone = 'dark' }: { tone?: 'dark' | 'light' }) {
  const color = tone === 'dark' ? 'text-[#8FA3AD] border-gold/40' : 'text-muted border-gold/60'
  return (
    <div className={`text-[11px] font-mono border-l-2 pl-3 space-y-1 ${color}`}>
      <p data-testid="ps-privacy-notice">{PRIVACY_NOTICE}</p>
      <p>{COMPLIANCE_NOTE}</p>
    </div>
  )
}
