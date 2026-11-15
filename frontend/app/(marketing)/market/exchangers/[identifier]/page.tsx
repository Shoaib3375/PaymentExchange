import Link from 'next/link'
import { notFound } from 'next/navigation'
import type { Metadata } from 'next'
import type { ProviderProfile } from '@/lib/types'
import ProviderReviewsSection from '@/components/market/ProviderReviewsSection'

interface PageProps {
  params: { identifier: string }
}

async function getProviderProfile(identifier: string): Promise<ProviderProfile | null> {
  const base = process.env.API_BASE_URL_INTERNAL ?? process.env.NEXT_PUBLIC_API_BASE_URL ?? 'http://app:8000/api/v1'
  try {
    const res = await fetch(`${base}/market/exchangers/${identifier}`, {
      next: { revalidate: 60 },
    })
    if (!res.ok) return null
    const json = await res.json()
    return json.data ?? json
  } catch {
    return null
  }
}

export async function generateMetadata({ params }: PageProps): Promise<Metadata> {
  const profile = await getProviderProfile(params.identifier)
  const name = profile?.name ?? params.identifier
  return {
    title: `${name} — Provider Profile, Speed, AML/KYC & Reviews | PaymentExchange`,
    description: `Read verified user reviews, average processing time, and AML/KYC compliance policy for ${name} on PaymentExchange.`,
  }
}

export default async function ProviderDetailPage({ params }: PageProps) {
  const profile = await getProviderProfile(params.identifier)
  if (!profile) notFound()

  return (
    <div className="space-y-6">
      {/* Breadcrumb */}
      <nav className="flex items-center gap-2 text-xs text-muted">
        <Link href="/" className="hover:text-[#F3F6F4] transition-colors">
          Home
        </Link>
        <span>/</span>
        <Link href="/market" className="hover:text-[#F3F6F4] transition-colors">
          Market
        </Link>
        <span>/</span>
        <Link href="/market/exchangers" className="hover:text-[#F3F6F4] transition-colors">
          Exchangers
        </Link>
        <span>/</span>
        <span className="text-[#F3F6F4] font-medium">{profile.name}</span>
      </nav>

      {/* Profile Overview Card */}
      <div className="bg-[#13222C]/75 backdrop-blur-md border border-gold/15 rounded-2xl p-6 shadow-xl flex flex-col sm:flex-row sm:items-center justify-between gap-6">
        <div className="flex items-center gap-4">
          {profile.logo_url ? (
            <img
              src={profile.logo_url}
              alt=""
              className="w-16 h-16 rounded-2xl object-contain p-2 bg-white/5 border border-white/10 shadow-sm"
            />
          ) : (
            <div className="w-16 h-16 rounded-2xl bg-gold/10 text-gold border border-gold/20 flex items-center justify-center font-bold font-mono text-xl">
              {profile.name.slice(0, 2)}
            </div>
          )}
          <div>
            <div className="flex items-center gap-2.5">
              <h1 className="font-display font-bold text-2xl text-[#F3F6F4]">{profile.name}</h1>
              <span className="text-xs font-semibold px-2.5 py-0.5 rounded-full bg-emerald/10 text-emerald border border-emerald/20 uppercase tracking-wider">
                {profile.status}
              </span>
            </div>
            <p className="text-xs text-[#8FA3AD] mt-1">
              {profile.jurisdiction} · Founded {profile.founded_year} · {profile.headquarters}
            </p>
          </div>
        </div>

        <div className="flex items-center gap-3">
          <Link
            href={`/exchange?provider=${encodeURIComponent(profile.identifier)}`}
            className="px-6 py-2.5 rounded-full font-bold bg-gold text-ink text-sm shadow-[0_0_15px_rgba(201,162,39,0.3)] hover:shadow-[0_0_20px_rgba(201,162,39,0.5)] hover:scale-105 transition-all"
          >
            Swap with {profile.name} →
          </Link>
        </div>
      </div>

      {/* Speed & Average Time Breakdown */}
      <div className="bg-[#13222C]/75 backdrop-blur-md border border-gold/15 rounded-2xl p-6 shadow-xl space-y-4">
        <div className="flex items-center justify-between">
          <h2 className="font-display font-bold text-base text-[#F3F6F4] flex items-center gap-2">
            <span className="w-2.5 h-2.5 rounded-full bg-emerald shadow-[0_0_8px_rgba(16,185,129,0.8)]" />
            Average Processing Time & SLA Performance
          </h2>
          <span className="text-xs font-mono font-bold text-emerald bg-emerald/10 px-3 py-1 rounded-full border border-emerald/20">
            {profile.speed.on_time_success_rate}% on-time completion
          </span>
        </div>

        <div className="grid grid-cols-1 sm:grid-cols-3 gap-4 pt-2">
          <div className="p-4 bg-white/[0.03] rounded-xl border border-white/5">
            <p className="text-xs text-[#8FA3AD]">Average Swap Duration</p>
            <p className="text-2xl font-bold font-mono text-[#F3F6F4] mt-1">
              ~{profile.speed.avg_time_minutes} minutes
            </p>
            <p className="text-[11px] text-muted mt-1">Total execution & on-chain dispatch</p>
          </div>
          <div className="p-4 bg-white/[0.03] rounded-xl border border-white/5">
            <p className="text-xs text-[#8FA3AD]">Deposit Detection</p>
            <p className="text-2xl font-bold font-mono text-[#F3F6F4] mt-1">
              ~{profile.speed.deposit_detection_minutes} minutes
            </p>
            <p className="text-[11px] text-muted mt-1">Mempool scan & network validation</p>
          </div>
          <div className="p-4 bg-white/[0.03] rounded-xl border border-white/5">
            <p className="text-xs text-[#8FA3AD]">Payout Settlement</p>
            <p className="text-2xl font-bold font-mono text-[#F3F6F4] mt-1">
              ~{profile.speed.payout_dispatch_minutes} minutes
            </p>
            <p className="text-[11px] text-muted mt-1">Immediate on-chain transaction release</p>
          </div>
        </div>
      </div>

      {/* AML / KYC Check Policy Card */}
      <div className="bg-[#13222C]/75 backdrop-blur-md border border-gold/15 rounded-2xl p-6 shadow-xl space-y-4">
        <div className="flex items-center justify-between">
          <h2 className="font-display font-bold text-base text-[#F3F6F4] flex items-center gap-2">
            <svg className="w-5 h-5 text-gold" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
              <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z" />
            </svg>
            AML / KYC Compliance Policy
          </h2>
          <span className="text-xs font-semibold text-gold bg-gold/10 px-3 py-1 rounded-full border border-gold/20">
            {profile.aml_kyc.policy_type}
          </span>
        </div>

        <div className="p-4 bg-white/[0.03] rounded-xl border border-white/5 text-xs space-y-2">
          <div className="flex items-center gap-2 text-[#F3F6F4] font-semibold text-sm">
            <span>🛡️ Threshold:</span>
            <span className="text-emerald font-mono">
              Up to ${profile.aml_kyc.no_kyc_threshold_usd.toLocaleString()} without KYC
            </span>
          </div>
          <p className="text-[#8FA3AD] leading-relaxed text-xs">
            {profile.aml_kyc.summary}
          </p>
        </div>

        <div className="grid grid-cols-1 md:grid-cols-2 gap-4 pt-2 text-xs">
          <div className="space-y-2">
            <h3 className="font-semibold text-[#8FA3AD] uppercase tracking-wider text-[11px]">
              Automatic Risk Triggers
            </h3>
            <ul className="space-y-1.5 text-muted">
              {profile.aml_kyc.triggers.map((trig, idx) => (
                <li key={idx} className="flex items-start gap-2">
                  <span className="text-gold">•</span>
                  <span className="text-[#8FA3AD]">{trig}</span>
                </li>
              ))}
            </ul>
          </div>

          <div className="space-y-2">
            <h3 className="font-semibold text-[#8FA3AD] uppercase tracking-wider text-[11px]">
              Sanctioned / Restricted Countries
            </h3>
            <div className="flex flex-wrap gap-1.5">
              {profile.aml_kyc.restricted_countries.map(country => (
                <span
                  key={country}
                  className="px-2.5 py-1 rounded bg-white/5 border border-white/5 text-[11px] font-mono font-medium text-[#8FA3AD]"
                >
                  {country}
                </span>
              ))}
            </div>
          </div>
        </div>
      </div>

      {/* Ratings & Reviews Section */}
      <ProviderReviewsSection
        identifier={profile.identifier}
        providerName={profile.name}
        ratings={profile.ratings}
      />

      <div className="pt-2 flex justify-start">
        <Link
          href="/market/exchangers"
          className="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl text-xs font-semibold bg-[#13222C] hover:bg-gold/15 border border-gold/20 hover:border-gold/40 text-[#F3F6F4] hover:text-gold transition-colors shadow-sm"
        >
          ← Back to Exchangers Comparison
        </Link>
      </div>
    </div>
  )
}
