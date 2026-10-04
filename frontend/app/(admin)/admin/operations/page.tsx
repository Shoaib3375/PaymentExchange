'use client'
import { useQuery } from '@tanstack/react-query'
import Link from 'next/link'
import { HealthApi } from '@/lib/api/admin'
import { AdminReconciliationCasesApi, AdminOrderApi } from '@/lib/api/admin'

// ── Types ─────────────────────────────────────────────────────────────────────
type CheckStatus = 'ok' | 'degraded' | 'error' | 'unknown' | 'circuit_open' | 'inactive'

interface HealthResponse {
  status: 'ok' | 'degraded'
  service: string
  environment: string
  release: string
  timestamp: string
  checks: {
    database:  { status: CheckStatus; latency_ms?: number; error?: string }
    redis:     { status: CheckStatus; latency_ms?: number; error?: string }
    queue:     { status: CheckStatus; failed?: number; backlog?: number }
    providers: Record<string, { status: CheckStatus; failures?: number; open_until?: string }>
  }
}

// ── Status pill ───────────────────────────────────────────────────────────────
const STATUS_CLS: Record<string, string> = {
  ok:           'bg-emerald-50 text-emerald-700 border-emerald-200',
  degraded:     'bg-yellow-50 text-yellow-700 border-yellow-200',
  error:        'bg-red-100 text-red-700 border-red-200',
  circuit_open: 'bg-red-100 text-red-700 border-red-200',
  inactive:     'bg-gray-100 text-gray-500 border-gray-200',
  unknown:      'bg-gray-100 text-gray-500 border-gray-200',
}

const STATUS_DOT: Record<string, string> = {
  ok:           'bg-emerald-500',
  degraded:     'bg-yellow-500',
  error:        'bg-red-500',
  circuit_open: 'bg-red-500',
  inactive:     'bg-gray-400',
  unknown:      'bg-gray-400',
}

function StatusPill({ status, label }: { status: CheckStatus; label?: string }) {
  return (
    <span className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full border text-xs font-medium ${STATUS_CLS[status] ?? STATUS_CLS.unknown}`}>
      <span className={`w-1.5 h-1.5 rounded-full ${STATUS_DOT[status] ?? STATUS_DOT.unknown}`} />
      {label ?? status.replace('_', ' ')}
    </span>
  )
}

function CheckRow({ label, status, detail }: { label: string; status: CheckStatus; detail?: string }) {
  return (
    <div className="flex items-center justify-between py-3 border-b border-paper2 last:border-0">
      <span className="text-sm font-medium text-ink">{label}</span>
      <div className="flex items-center gap-3">
        {detail && <span className="text-xs text-muted font-mono">{detail}</span>}
        <StatusPill status={status} />
      </div>
    </div>
  )
}

// ── Page ──────────────────────────────────────────────────────────────────────
export default function OperationsPage() {
  const { data: health, isLoading: healthLoading, dataUpdatedAt } = useQuery<HealthResponse>({
    queryKey: ['admin-health'],
    queryFn: () => HealthApi.check().then(r => r.data),
    refetchInterval: 30_000,
    retry: 1,
  })

  const { data: casesSummary } = useQuery({
    queryKey: ['recon-cases-summary'],
    queryFn: () => AdminReconciliationCasesApi.summary().then(r => r.data),
    refetchInterval: 60_000,
  })

  const { data: ordersData } = useQuery({
    queryKey: ['admin-stuck-orders'],
    queryFn: () => AdminOrderApi.list({
      status: 'provider_hold,reconciliation_required,amount_mismatch',
      per_page: 5,
    }).then(r => r.data),
    refetchInterval: 60_000,
  })

  const overallStatus = health?.status ?? 'unknown'
  const lastChecked = dataUpdatedAt ? new Date(dataUpdatedAt).toLocaleTimeString() : '—'

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="flex items-start justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold text-ink">Operations</h1>
          <p className="text-sm text-muted mt-0.5">
            System health · Updated {lastChecked}
            {health?.release && <span className="ml-2 font-mono text-xs">v{health.release}</span>}
          </p>
        </div>
        <div className={`flex items-center gap-2 px-4 py-2 rounded-xl border text-sm font-semibold ${overallStatus === 'ok' ? 'bg-emerald-50 border-emerald-200 text-emerald-700' : 'bg-red-50 border-red-200 text-red-700'}`}>
          <span className={`w-2 h-2 rounded-full ${overallStatus === 'ok' ? 'bg-emerald-500 animate-pulse' : 'bg-red-500'}`} />
          {overallStatus === 'ok' ? 'All systems operational' : 'Degraded'}
        </div>
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {/* Infrastructure */}
        <div className="bg-white border border-paper2 rounded-xl p-5">
          <h2 className="font-semibold text-ink mb-4">Infrastructure</h2>
          {healthLoading ? (
            <div className="space-y-3">{[1,2,3].map(i => <div key={i} className="h-10 bg-paper2 rounded-lg animate-pulse" />)}</div>
          ) : health ? (
            <>
              <CheckRow
                label="Database"
                status={health.checks.database.status}
                detail={health.checks.database.latency_ms ? `${health.checks.database.latency_ms}ms` : undefined}
              />
              <CheckRow
                label="Redis"
                status={health.checks.redis.status}
                detail={health.checks.redis.latency_ms ? `${health.checks.redis.latency_ms}ms` : undefined}
              />
              <CheckRow
                label="Queue"
                status={health.checks.queue.status}
                detail={health.checks.queue.failed ? `${health.checks.queue.failed} failed` : health.checks.queue.backlog ? `${health.checks.queue.backlog} queued` : undefined}
              />
            </>
          ) : (
            <p className="text-sm text-muted py-4 text-center">Health check unavailable</p>
          )}
        </div>

        {/* Providers */}
        <div className="bg-white border border-paper2 rounded-xl p-5">
          <h2 className="font-semibold text-ink mb-4">Liquidity Providers</h2>
          {healthLoading ? (
            <div className="space-y-3">{[1,2,3,4].map(i => <div key={i} className="h-10 bg-paper2 rounded-lg animate-pulse" />)}</div>
          ) : health?.checks.providers ? (
            <>
              {Object.entries(health.checks.providers).map(([id, p]) => (
                <CheckRow
                  key={id}
                  label={id.charAt(0).toUpperCase() + id.slice(1)}
                  status={p.status}
                  detail={p.failures ? `${p.failures} failures` : p.open_until ? `until ${new Date(p.open_until).toLocaleTimeString()}` : undefined}
                />
              ))}
              <Link href="/admin/providers" className="text-xs text-gold hover:underline mt-3 block">Manage providers & reset circuits →</Link>
            </>
          ) : (
            <p className="text-sm text-muted py-4 text-center">No provider data</p>
          )}
        </div>

        {/* Reconciliation incidents */}
        <div className="bg-white border border-paper2 rounded-xl p-5">
          <div className="flex items-center justify-between mb-4">
            <h2 className="font-semibold text-ink">Reconciliation</h2>
            <Link href="/admin/reconciliation/cases" className="text-xs text-gold hover:underline">View all →</Link>
          </div>
          {casesSummary ? (
            <div className="grid grid-cols-2 gap-3">
              {[
                { label: 'Open cases',    value: casesSummary.open_total ?? 0,                                cls: (casesSummary.open_total ?? 0) > 0 ? 'text-red-600' : 'text-emerald-700' },
                { label: 'Critical',      value: casesSummary.by_severity?.critical ?? 0,                    cls: (casesSummary.by_severity?.critical ?? 0) > 0 ? 'text-red-600' : 'text-muted' },
                { label: 'High',          value: casesSummary.by_severity?.high ?? 0,                        cls: (casesSummary.by_severity?.high ?? 0) > 0 ? 'text-orange-600' : 'text-muted' },
                { label: 'Payout issues', value: casesSummary.by_type?.payout_missing ?? 0,                  cls: (casesSummary.by_type?.payout_missing ?? 0) > 0 ? 'text-red-600' : 'text-muted' },
              ].map(({ label, value, cls }) => (
                <div key={label} className="bg-paper rounded-lg p-3">
                  <p className="text-xs text-muted uppercase tracking-wide mb-1">{label}</p>
                  <p className={`text-2xl font-bold font-mono ${cls}`}>{value}</p>
                </div>
              ))}
            </div>
          ) : (
            <div className="h-24 bg-paper2 rounded-lg animate-pulse" />
          )}
        </div>

        {/* Stuck orders */}
        <div className="bg-white border border-paper2 rounded-xl p-5">
          <div className="flex items-center justify-between mb-4">
            <h2 className="font-semibold text-ink">Stuck Orders</h2>
            <Link href="/admin/orders?status=provider_hold,reconciliation_required" className="text-xs text-gold hover:underline">View all →</Link>
          </div>
          {ordersData ? (
            <div className="space-y-2">
              {(ordersData.data ?? ordersData)?.length === 0 ? (
                <p className="text-sm text-muted text-center py-4">No stuck orders</p>
              ) : (ordersData.data ?? ordersData)?.slice(0, 5).map((o: any) => (
                <Link key={o.order_id} href={`/admin/orders`}
                  className="flex items-center justify-between p-3 bg-orange-50 border border-orange-100 rounded-lg hover:border-orange-300 transition-colors">
                  <div>
                    <p className="text-xs font-mono text-ink">{o.order_id?.slice(0, 8)}…</p>
                    <p className="text-xs text-muted mt-0.5">
                      {o.sell_amount} {o.sell_asset} → {o.buy_asset}
                    </p>
                  </div>
                  <span className="text-[10px] font-mono bg-orange-100 text-orange-700 px-2 py-0.5 rounded-full border border-orange-200">
                    {o.status}
                  </span>
                </Link>
              ))}
            </div>
          ) : (
            <div className="space-y-2">{[1,2,3].map(i => <div key={i} className="h-14 bg-paper2 rounded-lg animate-pulse" />)}</div>
          )}
        </div>
      </div>

      {/* Environment info */}
      {health && (
        <div className="bg-paper border border-paper2 rounded-xl p-4 flex flex-wrap gap-6 text-xs font-mono text-muted">
          <span>service: {health.service}</span>
          <span>env: {health.environment}</span>
          <span>release: {health.release || '—'}</span>
          <span>checked: {new Date(health.timestamp).toLocaleString()}</span>
        </div>
      )}
    </div>
  )
}
