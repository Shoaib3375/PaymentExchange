'use client'
import { useState, useRef } from 'react'
import { useSubscriptionServices, useSubscriptionOrders, useSubscriptionPaymentMethods, usePublicSettings, useCreateSubscriptionOrder } from '@/lib/hooks'
import StatusStamp from '@/components/shared/StatusStamp'
import { CardSkeleton } from '@/components/shared/Skeleton'
import type { SubscriptionService, SubscriptionPlan, SubscriptionOrder, SubscriptionPaymentMethod, SubscriptionPaymentMethodData } from '@/lib/types'

const CATS = [
  { key: 'all', label: 'All' },
  { key: 'ai', label: 'AI Tools' },
  { key: 'streaming', label: 'Streaming' },
  { key: 'music', label: 'Music' },
  { key: 'software', label: 'Software' },
  { key: 'cloud', label: 'Cloud & Storage' },
  { key: 'social', label: 'Social' },
]

function bdt(usd: number, rate: number) {
  return Math.round(usd * rate).toLocaleString()
}

function StepDots({ step }: { step: number }) {
  return (
    <div className="flex items-center px-5 pt-4">
      {[1, 2, 3, 4].map((n, i) => (
        <div key={n} className="contents">
          <span className={`w-6 h-6 rounded-full flex items-center justify-center font-mono text-[11px] ${n < step ? 'bg-emerald text-white' : n === step ? 'bg-ink text-paper' : 'bg-paper2 text-muted'}`}>
            {n < step ? '✓' : n}
          </span>
          {i < 3 && <span className={`flex-1 h-px ${n < step ? 'bg-emerald' : 'bg-paper2'}`} />}
        </div>
      ))}
    </div>
  )
}

function PayModal({ service, onClose, usdToBdtRate }: { service: SubscriptionService; onClose: () => void; usdToBdtRate: number }) {
  const plans = service.active_plans ?? service.plans ?? []
  const { data: paymentMethodsRaw } = useSubscriptionPaymentMethods()
  const paymentMethods = Array.isArray(paymentMethodsRaw) ? paymentMethodsRaw : []
  const USD_TO_BDT = usdToBdtRate
  
  const [step, setStep] = useState(1)
  const [planIdx, setPlanIdx] = useState(0)
  const [email, setEmail] = useState('')
  const [agreed, setAgreed] = useState(false)
  const [method, setMethod] = useState<SubscriptionPaymentMethod>('bkash')
  const [proof, setProof] = useState<File | null>(null)
  const [submittedRef, setSubmittedRef] = useState('')
  const proofRef = useRef<HTMLInputElement>(null)
  const create = useCreateSubscriptionOrder()

  const plan: SubscriptionPlan = plans[planIdx]
  const selectedPaymentMethod = paymentMethods.find((m: SubscriptionPaymentMethodData) => m.type === method)

  async function handleSubmit() {
    const res = await create.mutateAsync({
      service_name: service.name,
      service_provider: service.provider,
      service_category: service.category,
      plan_label: plan.label,
      amount_usd: Number(plan.price_usd),
      amount_bdt: Math.round(Number(plan.price_usd) * USD_TO_BDT),
      account_email: email,
      payment_method: method,
      proof: proof ?? undefined,
    })
    setSubmittedRef(res.data?.order?.reference ?? '')
    setStep(4)
  }

  if (!plan) return null

  return (
    <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4" onClick={(e) => e.target === e.currentTarget && onClose()}>
      <div className="bg-white rounded-lg w-full max-w-lg max-h-[92vh] overflow-y-auto">
        <div className="flex items-center justify-between px-5 py-4 border-b border-paper2">
          <div className="flex items-center gap-3">
            <span className="w-9 h-9 rounded-lg flex items-center justify-center font-display font-semibold text-white text-sm" style={{ background: service.color }}>{service.badge}</span>
            <div>
              <p className="font-display font-semibold">{service.name}</p>
              <p className="text-xs text-muted">by {service.provider}</p>
            </div>
          </div>
          <button onClick={onClose} className="w-8 h-8 rounded-md hover:bg-paper flex items-center justify-center">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M18 6L6 18M6 6l12 12"/></svg>
          </button>
        </div>

        <StepDots step={step} />

        <div className="p-5">
          {step === 1 && (
            <div>
              <p className="text-sm font-medium mb-3">Choose a plan</p>
              <div className="space-y-2">
                {plans.map((p, i) => (
                  <div key={p.id} onClick={() => setPlanIdx(i)}
                    className={`border rounded-md p-3 flex items-center justify-between cursor-pointer transition-all ${planIdx === i ? 'border-ink shadow-[0_0_0_1px_#12212B]' : 'border-paper2 hover:border-ink/40'}`}>
                    <div>
                      <div className="flex items-center gap-2">
                        <p className="text-sm font-medium">{p.label}</p>
                        {p.is_popular && <span className="text-[10px] bg-gold text-ink font-mono font-semibold px-1.5 py-0.5 rounded">Popular</span>}
                      </div>
                      <p className="text-xs text-muted font-mono">≈ ৳{bdt(Number(p.price_usd), USD_TO_BDT)}</p>
                    </div>
                    <p className="font-mono text-sm font-semibold">${Number(p.price_usd).toFixed(2)}</p>
                  </div>
                ))}
              </div>
              <button onClick={() => setStep(2)} className="w-full mt-4 bg-ink text-white text-sm font-medium py-2.5 rounded-md hover:bg-ink2 transition-colors">Continue</button>
            </div>
          )}

          {step === 2 && (
            <div>
              <p className="text-sm font-medium mb-1">Account to top up</p>
              <p className="text-xs text-muted mb-3">The email or username your {service.name} account uses.</p>
              <input type="text" value={email} onChange={(e) => setEmail(e.target.value)}
                placeholder="you@example.com"
                className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold mb-3" />
              <label className="flex items-start gap-2 text-xs text-muted cursor-pointer">
                <input type="checkbox" checked={agreed} onChange={(e) => setAgreed(e.target.checked)} className="accent-ink w-4 h-4 mt-0.5 shrink-0" />
                I understand AGIO will complete this payment on the provider's site using the account details above.
              </label>
              <div className="flex gap-2 mt-5">
                <button onClick={() => setStep(1)} className="border border-ink/20 text-sm font-medium px-4 py-2.5 rounded-md hover:bg-paper transition-colors">Back</button>
                <button onClick={() => setStep(3)} disabled={!email.trim() || !agreed}
                  className="flex-1 bg-ink text-white text-sm font-medium py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-50 disabled:cursor-not-allowed">Continue</button>
              </div>
            </div>
          )}

          {step === 3 && (
            <div>
              <p className="text-sm font-medium mb-3">Pay in BDT via</p>
              <div className="grid grid-cols-3 gap-2 mb-4">
                {paymentMethods.map((m: SubscriptionPaymentMethodData) => (
                  <div key={m.type} onClick={() => setMethod(m.type)}
                    className={`border rounded-md p-3 text-center cursor-pointer transition-all ${method === m.type ? 'border-ink shadow-[0_0_0_1px_#12212B]' : 'border-paper2 hover:border-ink/40'}`}>
                    <p className="text-sm font-semibold">{m.name}</p>
                    <p className="text-[11px] text-muted mt-0.5">{m.type === 'bank' ? 'Transfer' : 'Send Money'}</p>
                  </div>
                ))}
              </div>
              {selectedPaymentMethod && (
                <>
                  <div className="bg-paper rounded-md p-3 flex items-center justify-between mb-3">
                    <div>
                      <p className="text-[10px] text-muted uppercase tracking-wide">Send to</p>
                      <p className="text-sm font-mono">{selectedPaymentMethod.account}</p>
                    </div>
                    <button onClick={() => navigator.clipboard.writeText(selectedPaymentMethod.account)}
                      className="text-[11px] font-medium border border-paper2 px-2.5 py-1 rounded hover:bg-white transition-colors">Copy</button>
                  </div>
                </>
              )}
              <div className="bg-paper rounded-md p-3 mb-3">
                <p className="text-[10px] text-muted uppercase tracking-wide">Amount to send</p>
                <p className="text-sm font-mono font-semibold">৳{bdt(Number(plan.price_usd), USD_TO_BDT)} <span className="text-muted font-normal">(${Number(plan.price_usd).toFixed(2)})</span></p>
              </div>
              <div onClick={() => proofRef.current?.click()}
                onDragOver={(e) => e.preventDefault()}
                onDrop={(e) => { e.preventDefault(); setProof(e.dataTransfer.files[0] ?? null) }}
                className="border-2 border-dashed border-paper2 rounded-md p-4 text-center cursor-pointer hover:border-gold/50 transition-colors">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="1.6" className="mx-auto mb-1.5"><path d="M12 16V4M12 4l-4 4M12 4l4 4"/><path d="M4 16v3a2 2 0 002 2h12a2 2 0 002-2v-3"/></svg>
                {proof
                  ? <p className="text-xs text-emerald font-medium">{proof.name}</p>
                  : <p className="text-xs text-muted">Upload payment screenshot <span className="text-muted/60">(optional)</span></p>
                }
                <input ref={proofRef} type="file" accept="image/*,.pdf" className="hidden" onChange={(e) => setProof(e.target.files?.[0] ?? null)} />
              </div>
              <div className="flex gap-2 mt-5">
                <button onClick={() => setStep(2)} className="border border-ink/20 text-sm font-medium px-4 py-2.5 rounded-md hover:bg-paper transition-colors">Back</button>
                <button onClick={handleSubmit} disabled={create.isPending}
                  className="flex-1 bg-emerald text-white text-sm font-medium py-2.5 rounded-md hover:bg-emerald/90 transition-colors disabled:opacity-50 disabled:cursor-not-allowed">
                  {create.isPending ? 'Submitting…' : "I've sent the payment"}
                </button>
              </div>
            </div>
          )}

          {step === 4 && (
            <div className="text-center py-2">
              <span className="w-12 h-12 rounded-full bg-emerald/15 text-emerald flex items-center justify-center mx-auto mb-4">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.2"><path d="M20 6L9 17l-5-5"/></svg>
              </span>
              <p className="font-display font-semibold text-lg">Payment submitted</p>
              <p className="text-sm text-muted mt-1">Reference <span className="font-mono text-gold">{submittedRef}</span></p>
              <p className="text-xs text-muted mt-4 max-w-xs mx-auto leading-relaxed">
                We'll verify your BDT payment and activate <span className="text-ink font-medium">{service.name}</span> on the account you provided — usually within 30 minutes.
              </p>
              <button onClick={onClose} className="w-full mt-6 bg-ink text-white text-sm font-medium py-2.5 rounded-md hover:bg-ink2 transition-colors">Done</button>
            </div>
          )}
        </div>
      </div>
    </div>
  )
}

export default function SubscriptionsPage() {
  const [cat, setCat] = useState('all')
  const [search, setSearch] = useState('')
  const [selected, setSelected] = useState<SubscriptionService | null>(null)
  const [tab, setTab] = useState<'browse' | 'orders'>('browse')

  const { data: servicesRaw, isLoading: servicesLoading } = useSubscriptionServices()
  const { data: orders, isLoading: ordersLoading } = useSubscriptionOrders()
  const { data: settingsRaw, isLoading: settingsLoading } = usePublicSettings()
  
  // Safely extract the rate, handling various response formats
  let USD_TO_BDT = 121.4
  if (settingsRaw) {
    // If response is an object with usd_to_bdt_rate directly
    if (typeof settingsRaw === 'object' && 'usd_to_bdt_rate' in settingsRaw) {
      USD_TO_BDT = Number(settingsRaw.usd_to_bdt_rate) || 121.4
    }
    // If settingsRaw is already the rate value
    else if (typeof settingsRaw === 'number') {
      USD_TO_BDT = settingsRaw
    }
  }

  const services: SubscriptionService[] = Array.isArray(servicesRaw) ? servicesRaw : []

  const filtered = services.filter((s) =>
    (cat === 'all' || s.category === cat) &&
    (!search || s.name.toLowerCase().includes(search.toLowerCase()) || s.provider.toLowerCase().includes(search.toLowerCase()))
  )

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Subscription & Bill Payments</h1>
        <p className="text-sm text-muted mt-0.5 max-w-2xl">Pay for international subscriptions in BDT — no foreign card needed. We settle the charge in USD on your behalf.</p>
      </div>

      <div className="bg-ink rounded-lg p-5 grid grid-cols-1 sm:grid-cols-3 gap-4 text-paper">
        {[
          { n: 1, title: 'Pick a service & plan', sub: 'See the exact BDT amount before you pay.' },
          { n: 2, title: 'Pay via bKash, Nagad, or bank', sub: 'Local rails only — no international card required.' },
          { n: 3, title: 'We charge it in USD', sub: 'Activated on your account, usually within 30 minutes.' },
        ].map(({ n, title, sub }) => (
          <div key={n} className="flex items-start gap-3">
            <span className="w-6 h-6 rounded-full bg-emerald text-white flex items-center justify-center font-mono text-[11px] shrink-0">{n}</span>
            <div><p className="text-sm font-medium">{title}</p><p className="text-xs text-paper/50 mt-0.5">{sub}</p></div>
          </div>
        ))}
      </div>

      <div className="flex gap-1 bg-white border border-paper2 rounded-md p-1 self-start w-fit">
        <button onClick={() => setTab('browse')} className={`px-4 py-1.5 rounded text-sm font-medium transition-colors ${tab === 'browse' ? 'bg-ink text-white' : 'text-muted hover:text-ink'}`}>Browse Services</button>
        <button onClick={() => setTab('orders')} className={`px-4 py-1.5 rounded text-sm font-medium transition-colors ${tab === 'orders' ? 'bg-ink text-white' : 'text-muted hover:text-ink'}`}>My Orders</button>
      </div>

      {tab === 'browse' ? (
        <>
          <div className="flex flex-col sm:flex-row gap-3">
            <div className="flex flex-wrap gap-2 flex-1">
              {CATS.map((c) => (
                <button key={c.key} onClick={() => setCat(c.key)}
                  className={`px-3.5 py-1.5 rounded-full border text-sm font-medium transition-colors ${cat === c.key ? 'bg-ink text-paper border-ink' : 'border-ink/15 hover:bg-paper2'}`}>
                  {c.label}
                </button>
              ))}
            </div>
            <div className="flex items-center gap-2 bg-white border border-paper2 rounded-md px-3 h-9 focus-within:border-gold shrink-0">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="1.8"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
              <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search…" className="bg-transparent outline-none text-sm w-40 placeholder:text-muted" />
            </div>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
            {servicesLoading
              ? Array.from({ length: 6 }).map((_, i) => <CardSkeleton key={i} />)
              : filtered.length === 0
                ? <p className="text-sm text-muted col-span-full text-center py-10">No services available.</p>
                : filtered.map((s) => {
                    const plans = s.active_plans ?? s.plans ?? []
                    const cheapest = plans[0]
                    return (
                      <div key={s.id} className="bg-white border border-paper2 rounded-lg p-5 flex flex-col hover:border-gold transition-colors">
                        <div className="flex items-center gap-3 mb-3">
                          <span className="w-11 h-11 rounded-lg flex items-center justify-center font-display font-semibold text-white text-sm shrink-0" style={{ background: s.color }}>{s.badge}</span>
                          <div className="min-w-0">
                            <p className="font-display font-semibold leading-tight truncate">{s.name}</p>
                            <p className="text-xs text-muted">by {s.provider}</p>
                          </div>
                        </div>
                        <span className="inline-flex items-center px-2 py-0.5 font-mono text-[11px] uppercase tracking-wide border border-muted/30 rounded text-muted w-fit mb-3 capitalize">{s.category}</span>
                        {s.description && <p className="text-xs text-muted mb-3 line-clamp-2">{s.description}</p>}
                        {cheapest ? (
                          <>
                            <p className="text-xs text-muted uppercase tracking-wide mb-1">From</p>
                            <p className="font-mono text-xl font-medium">${Number(cheapest.price_usd).toFixed(2)}<span className="text-sm text-muted"> /mo</span></p>
                            {settingsLoading ? (
                              <div className="h-4 bg-paper2 rounded animate-pulse mb-4 w-24"></div>
                            ) : (
                              <p className="text-xs text-muted font-mono mb-4">≈ ৳{bdt(Number(cheapest.price_usd), USD_TO_BDT)}</p>
                            )}
                          </>
                        ) : (
                          <p className="text-xs text-muted mb-4">No plans available</p>
                        )}
                        <button onClick={() => setSelected(s)} disabled={!plans.length}
                          className="mt-auto w-full bg-ink text-white text-sm font-medium py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-40 disabled:cursor-not-allowed">
                          Pay Now
                        </button>
                      </div>
                    )
                  })
            }
          </div>

          <p className="text-xs text-muted max-w-2xl leading-relaxed">
            AGIO is an independent payment facilitator. All product names, logos, and brand names are trademarks of their respective owners and are used here for identification purposes only.
          </p>
        </>
      ) : (
        <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
          {ordersLoading ? (
            <div className="p-8 text-center text-sm text-muted">Loading orders…</div>
          ) : !orders?.length ? (
            <div className="p-8 text-center">
              <p className="text-sm text-muted">No subscription orders yet.</p>
              <button onClick={() => setTab('browse')} className="mt-3 text-sm font-medium text-emerald hover:underline">Browse services →</button>
            </div>
          ) : (
            <table className="w-full text-sm">
              <thead className="bg-paper border-b border-paper2">
                <tr>
                  {['Reference', 'Service', 'Plan', 'Amount', 'Method', 'Status', 'Date'].map((h) => (
                    <th key={h} className="text-left px-4 py-3 text-xs text-muted uppercase tracking-wide font-medium">{h}</th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-paper2">
                {orders.map((o: SubscriptionOrder) => (
                  <tr key={o.id} className="hover:bg-paper/50">
                    <td className="px-4 py-3 font-mono text-xs text-gold">{o.reference}</td>
                    <td className="px-4 py-3"><p className="font-medium">{o.service_name}</p><p className="text-xs text-muted">{o.service_provider}</p></td>
                    <td className="px-4 py-3 text-muted">{o.plan_label}</td>
                    <td className="px-4 py-3 font-mono">${Number(o.amount_usd).toFixed(2)}<br /><span className="text-xs text-muted">৳{Number(o.amount_bdt).toLocaleString()}</span></td>
                    <td className="px-4 py-3 capitalize">{o.payment_method}</td>
                    <td className="px-4 py-3"><StatusStamp status={o.status} /></td>
                    <td className="px-4 py-3 text-muted text-xs">{new Date(o.created_at).toLocaleDateString()}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </div>
      )}

      {selected && <PayModal service={selected} usdToBdtRate={USD_TO_BDT} onClose={() => setSelected(null)} />}
    </>
  )
}
