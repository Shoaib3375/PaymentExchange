'use client'
import { useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { AdminFinanceApi } from '@/lib/api/admin'
import { CardSkeleton } from '@/components/shared/Skeleton'

// All money values are rendered as the raw string from the API — no Number/parseFloat/toFixed.

type AssetLiability = {
  asset_code: string
  total: string
}

type CustodyAsset = {
  asset_code: string
  network: string | null
  total: string
}

type AssetAmount = {
  asset_code: string
  total: string
}

type FeeRevenue = {
  asset_code: string
  total: string
}

type OutstandingSettlement = {
  asset_code: string
  total: string
}

type FinanceSummary = {
  customer_liabilities_by_asset: AssetLiability[]
  custody_assets_by_asset: CustodyAsset[]
  available_funds_by_asset: AssetAmount[]
  reserved_funds_by_asset: AssetAmount[]
  fee_revenue_by_asset: FeeRevenue[]
  outstanding_settlement_balances: OutstandingSettlement[]
}

function SectionHeader({ title, subtitle }: { title: string; subtitle?: string }) {
  return (
    <div className="mb-3">
      <h2 className="font-display font-semibold text-sm text-ink">{title}</h2>
      {subtitle && <p className="text-xs text-muted">{subtitle}</p>}
    </div>
  )
}

function MonoCell({ value }: { value: string }) {
  return <span className="font-mono text-xs text-ink">{value}</span>
}

export default function FinanceDashboardPage() {
  const [lastRefreshed, setLastRefreshed] = useState<Date | null>(null)

  const { data, isLoading, isError, error, refetch, isFetching } = useQuery<FinanceSummary>({
    queryKey: ['admin-finance-summary'],
    queryFn: () =>
      AdminFinanceApi.summary().then((r) => {
        setLastRefreshed(new Date())
        return r.data.data ?? r.data
      }),
    refetchInterval: 60_000,
  })

  // API returns available and reserved as separate per-asset arrays; merge by asset_code (strings only).
  const availableReserved = (data?.available_funds_by_asset ?? []).map((a) => ({
    asset_code: a.asset_code,
    available: a.total,
    reserved: data?.reserved_funds_by_asset.find((r) => r.asset_code === a.asset_code)?.total ?? '0.00000000',
  }))

  const handleRefresh = () => {
    refetch()
  }

  return (
    <div className="space-y-6">
      <div className="flex items-start justify-between">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Finance Dashboard</h1>
          <p className="text-sm text-muted mt-0.5">
            Platform-wide financial position — per asset, never combined across assets.
          </p>
        </div>
        <div className="flex items-center gap-3">
          {lastRefreshed && (
            <p className="text-xs text-muted hidden sm:block">
              Updated {lastRefreshed.toLocaleTimeString()}
            </p>
          )}
          <button
            onClick={handleRefresh}
            disabled={isFetching}
            className="flex items-center gap-2 px-4 py-2 border border-paper2 rounded-md text-sm hover:bg-paper transition-colors disabled:opacity-50"
          >
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" className={isFetching ? 'animate-spin' : ''}>
              <path d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" />
            </svg>
            Refresh
          </button>
        </div>
      </div>

      {isError && (
        <div className="bg-red-50 border border-red-200 rounded-lg p-4 flex items-center justify-between">
          <div>
            <p className="text-sm font-medium text-red-800">Failed to load finance summary</p>
            <p className="text-xs text-red-600 mt-0.5">
              {(error as { message?: string })?.message ?? 'Unknown error'}
            </p>
          </div>
          <button
            onClick={handleRefresh}
            className="px-3 py-1.5 bg-red-100 text-red-700 text-xs rounded-md hover:bg-red-200 transition-colors"
          >
            Retry
          </button>
        </div>
      )}

      {isLoading ? (
        <div className="space-y-6">
          <div className="grid grid-cols-2 lg:grid-cols-4 gap-4">
            {Array.from({ length: 4 }).map((_, i) => <CardSkeleton key={i} />)}
          </div>
          <div className="animate-pulse h-48 bg-paper2 rounded-lg" />
        </div>
      ) : data ? (
        <>
          {/* Customer Liabilities */}
          <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
            <div className="px-5 py-4 border-b border-paper2">
              <SectionHeader
                title="Customer Liabilities"
                subtitle="Platform owes this amount to customers — one row per asset"
              />
            </div>
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2 bg-paper">
                    <th className="font-medium px-5 py-3">Asset</th>
                    <th className="font-medium px-5 py-3 text-right">Total</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {data.customer_liabilities_by_asset.length === 0 ? (
                    <tr>
                      <td colSpan={2} className="px-5 py-6 text-center text-sm text-muted">No data</td>
                    </tr>
                  ) : (
                    data.customer_liabilities_by_asset.map((row) => (
                      <tr key={row.asset_code} className="hover:bg-paper/50">
                        <td className="px-5 py-3 font-mono font-semibold text-ink">{row.asset_code}</td>
                        <td className="px-5 py-3 text-right"><MonoCell value={row.total} /></td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          </div>

          {/* Custody Assets */}
          <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
            <div className="px-5 py-4 border-b border-paper2">
              <SectionHeader
                title="Custody Assets"
                subtitle="Assets held in platform custody per network"
              />
            </div>
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2 bg-paper">
                    <th className="font-medium px-5 py-3">Asset</th>
                    <th className="font-medium px-5 py-3">Network</th>
                    <th className="font-medium px-5 py-3 text-right">Total</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {data.custody_assets_by_asset.length === 0 ? (
                    <tr>
                      <td colSpan={3} className="px-5 py-6 text-center text-sm text-muted">No data</td>
                    </tr>
                  ) : (
                    data.custody_assets_by_asset.map((row, i) => (
                      <tr key={`${row.asset_code}-${row.network ?? '—'}-${i}`} className="hover:bg-paper/50">
                        <td className="px-5 py-3 font-mono font-semibold text-ink">{row.asset_code}</td>
                        <td className="px-5 py-3 text-xs text-muted">{row.network ?? '—'}</td>
                        <td className="px-5 py-3 text-right"><MonoCell value={row.total} /></td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          </div>

          {/* Available vs Reserved */}
          <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
            <div className="px-5 py-4 border-b border-paper2">
              <SectionHeader
                title="Available vs Reserved Funds"
                subtitle="Per asset — do not sum across assets"
              />
            </div>
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2 bg-paper">
                    <th className="font-medium px-5 py-3">Asset</th>
                    <th className="font-medium px-5 py-3 text-right">Available</th>
                    <th className="font-medium px-5 py-3 text-right">Reserved</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {availableReserved.length === 0 ? (
                    <tr>
                      <td colSpan={3} className="px-5 py-6 text-center text-sm text-muted">No data</td>
                    </tr>
                  ) : (
                    availableReserved.map((row) => (
                      <tr key={row.asset_code} className="hover:bg-paper/50">
                        <td className="px-5 py-3 font-mono font-semibold text-ink">{row.asset_code}</td>
                        <td className="px-5 py-3 text-right font-mono text-xs text-emerald-700">{row.available}</td>
                        <td className="px-5 py-3 text-right font-mono text-xs text-gold">{row.reserved}</td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          </div>

          {/* Fee Revenue */}
          <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
            <div className="px-5 py-4 border-b border-paper2">
              <SectionHeader
                title="Fee Revenue"
                subtitle="Accumulated fee income per asset"
              />
            </div>
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2 bg-paper">
                    <th className="font-medium px-5 py-3">Asset</th>
                    <th className="font-medium px-5 py-3 text-right">Total Fees</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {data.fee_revenue_by_asset.length === 0 ? (
                    <tr>
                      <td colSpan={2} className="px-5 py-6 text-center text-sm text-muted">No data</td>
                    </tr>
                  ) : (
                    data.fee_revenue_by_asset.map((row) => (
                      <tr key={row.asset_code} className="hover:bg-paper/50">
                        <td className="px-5 py-3 font-mono font-semibold text-ink">{row.asset_code}</td>
                        <td className="px-5 py-3 text-right font-mono text-xs text-emerald-700">{row.total}</td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          </div>

          {/* Outstanding Settlements */}
          <div className="bg-white border border-paper2 rounded-lg overflow-hidden">
            <div className="px-5 py-4 border-b border-paper2">
              <SectionHeader
                title="Outstanding Settlement Balances"
                subtitle="Pending/processing exchange orders awaiting settlement — per asset"
              />
            </div>
            <div className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead>
                  <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2 bg-paper">
                    <th className="font-medium px-5 py-3">Asset</th>
                    <th className="font-medium px-5 py-3 text-right">Total</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {data.outstanding_settlement_balances.length === 0 ? (
                    <tr>
                      <td colSpan={2} className="px-5 py-6 text-center text-sm text-muted">No outstanding settlements</td>
                    </tr>
                  ) : (
                    data.outstanding_settlement_balances.map((row) => (
                      <tr key={row.asset_code} className="hover:bg-paper/50">
                        <td className="px-5 py-3 font-mono font-semibold text-ink">{row.asset_code}</td>
                        <td className="px-5 py-3 text-right font-mono text-xs text-gold">{row.total}</td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>
          </div>
        </>
      ) : null}
    </div>
  )
}
