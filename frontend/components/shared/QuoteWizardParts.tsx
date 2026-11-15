'use client'
import { useState } from 'react'
import { validateAddress } from '@/lib/address'

// Presentational pieces of QuoteExchangeWizard. Kept separate so they can be
// rendered (and tested) at narrow widths without the wizard's data hooks.

/** Limited display precision; the full value belongs in a title tooltip. */
export function fmtAmount(value: string | number | null | undefined, max = 6): string {
  const n = typeof value === 'number' ? value : parseFloat(value ?? '')
  if (!isFinite(n)) return '—'
  const digits = n !== 0 && Math.abs(n) < 0.01 ? Math.max(max, 8) : n >= 1000 ? Math.min(max, 2) : max
  return n.toLocaleString('en-US', { maximumFractionDigits: digits })
}

export function fmtUsd(value: string | number | null | undefined): string {
  const n = typeof value === 'number' ? value : parseFloat(value ?? '')
  if (!isFinite(n)) return ''
  return n.toLocaleString('en-US', { maximumFractionDigits: 0 })
}

/** Network badge shown next to a ticker, e.g. "Ethereum" or "ERC20". */
export function NetBadge({ label }: { label: string | null | undefined }) {
  if (!label) return null
  return (
    <span
      title={`Network: ${label}`}
      style={{
        display: 'inline-block', fontSize: 10.5, fontWeight: 700, lineHeight: 1.3, padding: '1px 6px', borderRadius: 6,
        border: '1px solid var(--sd-line)', color: 'var(--sd-muted)', background: 'var(--sd-bg)', whiteSpace: 'nowrap', flexShrink: 0,
      }}
    >
      {label}
    </span>
  )
}

export function ProviderLogo({ logoUrl, label, color, size = 36 }: { logoUrl: string | null; label: string; color: string; size?: number }) {
  const [failed, setFailed] = useState(false)
  const box = { width: size, height: size, borderRadius: 12, flexShrink: 0 } as const
  if (logoUrl && !failed) {
    return (
      <span style={{ ...box, background: '#fff', display: 'grid', placeItems: 'center', overflow: 'hidden' }}>
        <img src={logoUrl} alt="" style={{ width: '100%', height: '100%', objectFit: 'contain' }} onError={() => setFailed(true)} />
      </span>
    )
  }
  return (
    <span style={{ ...box, background: color, display: 'grid', placeItems: 'center', color: '#fff', fontWeight: 800, fontSize: 15 }}>
      {label.slice(0, 1).toUpperCase()}
    </span>
  )
}

export interface ProviderRowProps {
  label: string
  color: string
  logoUrl: string | null
  isSelected: boolean
  isBest: boolean
  rateType: string
  etaMinutes: number | null
  receiveAmount: string
  rate: string
  sellTicker: string
  buyTicker: string
  diffPct: number
  /** When set the row is disabled and this message is shown (guest cap) */
  capMessage?: string | null
  onSelect: () => void
}

export function ProviderRow(p: ProviderRowProps) {
  const disabled = !!p.capMessage
  const receiveFull = `${p.receiveAmount} ${p.buyTicker}`
  const rateText = `1 ${p.sellTicker} ≈ ${p.rate} ${p.buyTicker}`
  const ellipsis = { overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' } as const
  return (
    <button
      type="button" role="radio" aria-checked={p.isSelected} disabled={disabled}
      onClick={p.onSelect}
      data-testid="provider-row"
      style={{
        display: 'flex', alignItems: 'center', gap: 10, width: '100%', minWidth: 0, textAlign: 'left', boxSizing: 'border-box',
        background: p.isSelected ? 'var(--sd-gold-soft)' : 'var(--sd-field)',
        border: `1.5px solid ${p.isSelected ? 'var(--sd-gold)' : 'transparent'}`,
        borderRadius: 14, padding: '11px 12px', cursor: disabled ? 'not-allowed' : 'pointer',
        opacity: disabled ? 0.7 : 1, transition: 'border-color .12s, background .12s', color: 'var(--sd-text)',
      }}
    >
      <span style={{ width: 18, height: 18, borderRadius: '50%', border: `2px solid ${p.isSelected ? 'var(--sd-gold)' : 'var(--sd-faint)'}`, flexShrink: 0, display: 'grid', placeItems: 'center' }}>
        {p.isSelected && <span style={{ width: 8, height: 8, borderRadius: '50%', background: 'var(--sd-gold)' }} />}
      </span>
      <ProviderLogo logoUrl={p.logoUrl} label={p.label} color={p.color} />

      <span style={{ flex: '1 1 0', minWidth: 0 }}>
        <span style={{ display: 'flex', flexWrap: 'wrap', alignItems: 'center', columnGap: 6, rowGap: 2, minWidth: 0 }}>
          <b title={p.label} style={{ fontSize: 15, color: 'var(--sd-text)', minWidth: 0, maxWidth: '100%', ...ellipsis }}>{p.label}</b>
          {p.isBest && (
            <span style={{ fontSize: 10.5, fontWeight: 800, background: 'var(--sd-gold)', color: 'var(--sd-gold-ink)', padding: '1px 6px', borderRadius: 6, flexShrink: 0, whiteSpace: 'nowrap' }}>Best</span>
          )}
        </span>
        <small style={{ display: 'block', color: 'var(--sd-faint)', fontSize: 12, marginTop: 2, ...ellipsis }}>
          {p.rateType === 'fixed' ? 'Fixed' : 'Floating'}{p.etaMinutes != null ? ` · ~${p.etaMinutes} min` : ''}
        </small>
        {p.capMessage && (
          <small style={{ display: 'block', color: 'var(--sd-gold)', fontSize: 12, fontWeight: 700, marginTop: 3, lineHeight: 1.3 }}>
            {p.capMessage}
          </small>
        )}
      </span>

      <span style={{ flex: '0 0 auto', minWidth: 0, maxWidth: '60%', textAlign: 'right' }}>
        <b title={receiveFull} style={{ display: 'block', fontVariantNumeric: 'tabular-nums', fontSize: 15, color: 'var(--sd-text)', ...ellipsis }}>
          {fmtAmount(p.receiveAmount)} {p.buyTicker}
        </b>
        <small title={rateText} style={{ display: 'block', fontSize: 12, color: 'var(--sd-faint)', fontVariantNumeric: 'tabular-nums', ...ellipsis }}>
          1 {p.sellTicker} ≈ {p.rate}
        </small>
        {!p.isBest && p.diffPct < 0 && (
          <small style={{ display: 'block', fontSize: 11.5, color: 'var(--sd-err)', fontWeight: 700, fontVariantNumeric: 'tabular-nums' }}>
            {p.diffPct.toFixed(2)}% vs best
          </small>
        )}
      </span>
    </button>
  )
}

// ── Guest confirm fields ──────────────────────────────────────────────────────
const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/

export interface GuestFieldValues {
  destination: string
  memo: string
  refund: string
  email: string
}

export function guestFieldErrors(
  v: GuestFieldValues, buyAsset: string, sellAsset: string, buyNetwork?: string | null, sellNetwork?: string | null
): Partial<Record<keyof GuestFieldValues, string>> {
  const e: Partial<Record<keyof GuestFieldValues, string>> = {}
  if (!v.destination.trim()) e.destination = 'Enter the wallet address that should receive your coins.'
  else {
    const m = validateAddress(buyAsset, v.destination, buyNetwork)
    if (m) e.destination = m
  }
  if (v.refund.trim()) {
    const m = validateAddress(sellAsset, v.refund, sellNetwork)
    if (m) e.refund = m
  }
  if (v.email.trim() && !EMAIL_RE.test(v.email.trim())) e.email = 'Enter a valid email address or leave it empty.'
  return e
}

const inputStyle = (invalid: boolean) => ({
  width: '100%', boxSizing: 'border-box', background: 'var(--sd-field)',
  border: `1px solid ${invalid ? 'var(--sd-err)' : 'var(--sd-line)'}`, borderRadius: 12, padding: '12px 14px',
  color: 'var(--sd-text)', font: '600 15px Manrope,sans-serif', minWidth: 0,
}) as const

function Field(props: {
  id: string; label: string; optional?: boolean; value: string; onChange: (v: string) => void
  placeholder: string; error?: string; hint?: string; type?: string; mono?: boolean; autoComplete?: string
}) {
  const [touched, setTouched] = useState(false)
  const showError = touched && !!props.error
  const descId = `${props.id}-desc`
  return (
    <div style={{ margin: '12px 6px 0' }}>
      <label htmlFor={props.id} style={{ fontSize: 13, color: 'var(--sd-muted)', fontWeight: 600, display: 'block', marginBottom: 6 }}>
        {props.label}{props.optional && <span style={{ color: 'var(--sd-faint)', fontWeight: 500 }}> (optional)</span>}
      </label>
      <input
        id={props.id} type={props.type ?? 'text'} value={props.value} placeholder={props.placeholder}
        onChange={e => props.onChange(e.target.value)} onBlur={() => setTouched(true)}
        autoComplete={props.autoComplete ?? 'off'} spellCheck={false}
        aria-invalid={showError || undefined} aria-describedby={descId}
        style={{ ...inputStyle(showError), fontFamily: props.mono ? 'monospace' : undefined, fontSize: props.mono ? 14 : 15 }}
      />
      <p id={descId} role={showError ? 'alert' : undefined}
        style={{ margin: '5px 2px 0', fontSize: 12.5, lineHeight: 1.35, color: showError ? 'var(--sd-err)' : 'var(--sd-faint)', minHeight: 17 }}>
        {showError ? props.error : props.hint ?? ''}
      </p>
    </div>
  )
}

export function GuestConfirmFields(props: {
  values: GuestFieldValues
  onChange: (patch: Partial<GuestFieldValues>) => void
  buyTicker: string
  buyNetworkLabel?: string | null
  sellTicker: string
  errors: Partial<Record<keyof GuestFieldValues, string>>
}) {
  const { values: v, onChange, errors } = props
  const net = props.buyNetworkLabel ? ` (${props.buyNetworkLabel})` : ''
  return (
    <div>
      <div style={{ margin: '10px 6px 0', padding: '10px 12px', borderRadius: 12, background: 'rgba(76,195,138,.08)', border: '1px solid rgba(76,195,138,.28)', color: 'var(--sd-text)', fontSize: 13, lineHeight: 1.4 }}>
        <b style={{ color: 'var(--sd-ok)' }}>No account or KYC needed.</b>{' '}
        Enter a wallet address and we create your order. Amounts above the guest limit need verification.
      </div>
      <Field id="guest-destination" label={`Your ${props.buyTicker} address${net}`} placeholder={`Paste your ${props.buyTicker} address`}
        value={v.destination} onChange={x => onChange({ destination: x })} error={errors.destination} mono />
      <Field id="guest-memo" label="Memo / Tag" optional placeholder="Only if your wallet or exchange requires it"
        value={v.memo} onChange={x => onChange({ memo: x })} />
      <Field id="guest-refund" label={`Refund address (${props.sellTicker})`} optional placeholder="Where to return funds if the swap fails"
        value={v.refund} onChange={x => onChange({ refund: x })} error={errors.refund} mono
        hint="Recommended. Used only by providers that support refunds." />
      <Field id="guest-email" label="Email" optional type="email" autoComplete="email" placeholder="you@example.com"
        value={v.email} onChange={x => onChange({ email: x })} error={errors.email}
        hint="Stored with the order for support. We do not send status emails yet." />
    </div>
  )
}
