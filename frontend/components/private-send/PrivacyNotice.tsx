import { PRIVACY_NOTICE } from '@/lib/privateSend/copy'

/** The honest statement of what Private Send does. It is shown on every step. */
export function PrivacyNotice() {
  return (
    <p data-testid="ps-privacy-notice" className="text-[11px] text-[#8FA3AD] font-mono border-l-2 border-gold/40 pl-3">
      {PRIVACY_NOTICE}
    </p>
  )
}
