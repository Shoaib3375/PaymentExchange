'use client'

import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminReferralApi, AdminCurrencyApi } from '@/lib/api/admin'
import { CardSkeleton } from '@/components/shared/Skeleton'
import type { AdminReferralStats } from '@/lib/types'

export default function AdminReferralsPage() {
  const [activeTab, setActiveTab] = useState<'overview' | 'settings'>('overview')
  const qc = useQueryClient()

  // Fetch stats
  const { data: statsData, isLoading: statsLoading } = useQuery({
    queryKey: ['admin-referrals-stats'],
    queryFn: () => AdminReferralApi.stats().then(r => r.data.data ?? r.data),
  })

  // Fetch currencies for manual reward
  const { data: currenciesData } = useQuery({
    queryKey: ['admin-currencies'],
    queryFn: () => AdminCurrencyApi.list().then(r => r.data.data ?? r.data),
  })

  // Settings Mutation
  const updateSettings = useMutation({
    mutationFn: (p: Record<string, any>) => AdminReferralApi.updateSettings(p),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['admin-referrals-stats'] })
      toast.success('Settings updated successfully')
    },
    onError: () => toast.error('Failed to update settings'),
  })

  // Manual Reward Mutation
  const [rewardForm, setRewardForm] = useState({ referrer_id: '', amount: '', currency_id: '', notes: '' })
  const manualReward = useMutation({
    mutationFn: (p: any) => AdminReferralApi.manualReward(p),
    onSuccess: () => {
      toast.success('Reward credited successfully')
      setRewardForm({ referrer_id: '', amount: '', currency_id: '', notes: '' })
      qc.invalidateQueries({ queryKey: ['admin-referrals-stats'] })
    },
    onError: () => toast.error('Failed to credit reward'),
  })

  const stats = statsData as AdminReferralStats | undefined

  return (
    <div className="space-y-6">
      <div className="flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Referral Management</h1>
          <p className="text-sm text-muted mt-0.5">Manage the referral program, view top referrers, and configure settings.</p>
        </div>
        
        <div className="flex bg-paper border border-paper2 rounded-lg p-1">
          <button
            onClick={() => setActiveTab('overview')}
            className={`px-4 py-1.5 text-sm font-medium rounded-md transition-colors ${activeTab === 'overview' ? 'bg-white shadow-sm text-ink' : 'text-muted hover:text-ink'}`}
          >
            Overview
          </button>
          <button
            onClick={() => setActiveTab('settings')}
            className={`px-4 py-1.5 text-sm font-medium rounded-md transition-colors ${activeTab === 'settings' ? 'bg-white shadow-sm text-ink' : 'text-muted hover:text-ink'}`}
          >
            Settings
          </button>
        </div>
      </div>

      {statsLoading ? (
        <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
          <CardSkeleton /><CardSkeleton /><CardSkeleton />
        </div>
      ) : activeTab === 'overview' && stats ? (
        <div className="space-y-6">
          <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
            <div className="bg-white border border-paper2 rounded-xl p-5">
              <p className="text-muted text-xs uppercase tracking-wider mb-2">Total Referrals</p>
              <p className="text-3xl font-display font-medium">{stats.total_referrals}</p>
            </div>
            <div className="bg-white border border-paper2 rounded-xl p-5">
              <p className="text-muted text-xs uppercase tracking-wider mb-2">Active Referrers</p>
              <p className="text-3xl font-display font-medium text-emerald">{stats.total_active_referrers}</p>
            </div>
            <div className="bg-white border border-paper2 rounded-xl p-5">
              <p className="text-muted text-xs uppercase tracking-wider mb-2">Rewards Granted</p>
              <p className="text-3xl font-display font-medium text-gold">{stats.total_rewards_count}</p>
            </div>
          </div>

          <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <div className="lg:col-span-2 bg-white border border-paper2 rounded-xl overflow-hidden">
              <div className="px-5 py-4 border-b border-paper2 flex items-center justify-between">
                <h2 className="font-semibold text-ink">Top Referrers</h2>
              </div>
              <div className="overflow-x-auto">
                <table className="w-full text-sm text-left">
                  <thead className="bg-paper text-muted text-xs uppercase tracking-wider">
                    <tr>
                      <th className="px-5 py-3 font-medium">User</th>
                      <th className="px-5 py-3 font-medium">Referrals</th>
                      <th className="px-5 py-3 font-medium">Earned</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-paper2">
                    {stats.top_referrers.length === 0 ? (
                      <tr><td colSpan={3} className="px-5 py-8 text-center text-muted">No referrers found.</td></tr>
                    ) : stats.top_referrers.map((user) => (
                      <tr key={user.id} className="hover:bg-paper/30 transition-colors">
                        <td className="px-5 py-3">
                          <div className="flex items-center gap-2">
                            <div className="w-8 h-8 rounded-full bg-ink/5 text-ink flex items-center justify-center font-display font-semibold text-xs">
                              {user.name.charAt(0)}
                            </div>
                            <div>
                              <p className="font-medium">{user.username}</p>
                              <p className="text-xs text-muted">{user.email}</p>
                            </div>
                          </div>
                        </td>
                        <td className="px-5 py-3 font-mono">{user.referrals_count}</td>
                        <td className="px-5 py-3 font-mono text-emerald">{user.total_earned}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </div>

            <div className="space-y-6">
              <div className="bg-white border border-paper2 rounded-xl overflow-hidden">
                <div className="px-5 py-4 border-b border-paper2">
                  <h2 className="font-semibold text-ink">Disbursed by Currency</h2>
                </div>
                <div className="p-5 space-y-4">
                  {stats.earnings_by_currency.length === 0 ? (
                    <p className="text-sm text-muted">No earnings disbursed yet.</p>
                  ) : stats.earnings_by_currency.map((c) => (
                    <div key={c.currency_code} className="flex items-center justify-between">
                      <span className="text-sm font-medium">{c.currency_code}</span>
                      <div className="text-right">
                        <p className="text-sm font-mono text-gold">{parseFloat(c.total_amount).toLocaleString()}</p>
                        <p className="text-xs text-muted">{c.tx_count} rewards</p>
                      </div>
                    </div>
                  ))}
                </div>
              </div>

              <div className="bg-paper border border-paper2 rounded-xl p-5">
                <h2 className="font-semibold text-ink mb-4">Manual Reward</h2>
                <form 
                  onSubmit={(e) => {
                    e.preventDefault()
                    manualReward.mutate(rewardForm)
                  }}
                  className="space-y-4"
                >
                  <div>
                    <label className="block text-xs font-medium text-muted mb-1">Referrer ID</label>
                    <input 
                      type="number" 
                      required 
                      value={rewardForm.referrer_id}
                      onChange={e => setRewardForm(s => ({ ...s, referrer_id: e.target.value }))}
                      className="w-full bg-white border border-paper2 rounded-md px-3 py-2 text-sm focus:border-gold focus:ring-1 focus:ring-gold outline-none transition-all"
                    />
                  </div>
                  <div className="grid grid-cols-2 gap-3">
                    <div>
                      <label className="block text-xs font-medium text-muted mb-1">Amount</label>
                      <input 
                        type="number" 
                        step="any"
                        required 
                        value={rewardForm.amount}
                        onChange={e => setRewardForm(s => ({ ...s, amount: e.target.value }))}
                        className="w-full bg-white border border-paper2 rounded-md px-3 py-2 text-sm focus:border-gold focus:ring-1 focus:ring-gold outline-none transition-all"
                      />
                    </div>
                    <div>
                      <label className="block text-xs font-medium text-muted mb-1">Currency</label>
                      <select
                        required
                        value={rewardForm.currency_id}
                        onChange={e => setRewardForm(s => ({ ...s, currency_id: e.target.value }))}
                        className="w-full bg-white border border-paper2 rounded-md px-3 py-2 text-sm focus:border-gold focus:ring-1 focus:ring-gold outline-none transition-all"
                      >
                        <option value="">Select...</option>
                        {currenciesData?.map((c: any) => (
                          <option key={c.id} value={c.id}>{c.code}</option>
                        ))}
                      </select>
                    </div>
                  </div>
                  <div>
                    <label className="block text-xs font-medium text-muted mb-1">Notes (Optional)</label>
                    <input 
                      type="text" 
                      value={rewardForm.notes}
                      onChange={e => setRewardForm(s => ({ ...s, notes: e.target.value }))}
                      className="w-full bg-white border border-paper2 rounded-md px-3 py-2 text-sm focus:border-gold focus:ring-1 focus:ring-gold outline-none transition-all"
                    />
                  </div>
                  <button
                    type="submit"
                    disabled={manualReward.isPending}
                    className="w-full bg-ink text-white rounded-md py-2 text-sm font-medium hover:bg-ink/90 transition-colors disabled:opacity-50"
                  >
                    {manualReward.isPending ? 'Processing...' : 'Credit Reward'}
                  </button>
                </form>
              </div>
            </div>
          </div>
        </div>
      ) : activeTab === 'settings' && stats ? (
        <div className="bg-white border border-paper2 rounded-xl p-6 max-w-2xl">
          <h2 className="font-semibold text-ink mb-6">Referral Configuration</h2>
          <form 
            onSubmit={(e) => {
              e.preventDefault()
              const fd = new FormData(e.currentTarget)
              const payload = {
                referral_enabled: fd.get('referral_enabled') === 'true',
                referral_commission_type: fd.get('referral_commission_type'),
                referral_calculation_basis: fd.get('referral_calculation_basis'),
                referral_commission_percent: parseFloat(fd.get('referral_commission_percent') as string),
                referral_flat_reward_amount: parseFloat(fd.get('referral_flat_reward_amount') as string),
                referral_min_trade_amount: parseFloat(fd.get('referral_min_trade_amount') as string),
                referral_reward_event: fd.get('referral_reward_event'),
                referral_auto_credit: fd.get('referral_auto_credit') === 'true',
              }
              updateSettings.mutate(payload)
            }}
            className="space-y-5"
          >
            <div className="flex items-center justify-between pb-5 border-b border-paper2">
              <div>
                <p className="font-medium text-ink text-sm">Enable Referral System</p>
                <p className="text-xs text-muted">Turn the entire referral program on or off.</p>
              </div>
              <select name="referral_enabled" defaultValue={stats.settings.referral_enabled.toString()} className="bg-paper border border-paper2 rounded-md px-3 py-1.5 text-sm">
                <option value="true">Enabled</option>
                <option value="false">Disabled</option>
              </select>
            </div>

            <div className="grid grid-cols-2 gap-6">
              <div>
                <label className="block text-sm font-medium text-ink mb-1">Commission Type</label>
                <select name="referral_commission_type" defaultValue={stats.settings.referral_commission_type} className="w-full bg-white border border-paper2 rounded-md px-3 py-2 text-sm focus:border-gold outline-none">
                  <option value="percentage">Percentage</option>
                  <option value="flat">Flat Amount</option>
                </select>
              </div>
              <div>
                <label className="block text-sm font-medium text-ink mb-1">Calculation Basis</label>
                <select name="referral_calculation_basis" defaultValue={stats.settings.referral_calculation_basis} className="w-full bg-white border border-paper2 rounded-md px-3 py-2 text-sm focus:border-gold outline-none">
                  <option value="amount_percentage">% of Trade Amount</option>
                  <option value="fee_percentage">% of Trade Fee</option>
                </select>
              </div>
              
              <div>
                <label className="block text-sm font-medium text-ink mb-1">Commission Percent (%)</label>
                <input type="number" step="0.01" name="referral_commission_percent" defaultValue={stats.settings.referral_commission_percent} className="w-full bg-white border border-paper2 rounded-md px-3 py-2 text-sm focus:border-gold outline-none" />
              </div>
              <div>
                <label className="block text-sm font-medium text-ink mb-1">Flat Reward Amount (USD)</label>
                <input type="number" step="0.01" name="referral_flat_reward_amount" defaultValue={stats.settings.referral_flat_reward_amount} className="w-full bg-white border border-paper2 rounded-md px-3 py-2 text-sm focus:border-gold outline-none" />
              </div>

              <div>
                <label className="block text-sm font-medium text-ink mb-1">Min. Trade Amount</label>
                <input type="number" step="0.01" name="referral_min_trade_amount" defaultValue={stats.settings.referral_min_trade_amount} className="w-full bg-white border border-paper2 rounded-md px-3 py-2 text-sm focus:border-gold outline-none" />
              </div>
              <div>
                <label className="block text-sm font-medium text-ink mb-1">Reward Event</label>
                <select name="referral_reward_event" defaultValue={stats.settings.referral_reward_event} className="w-full bg-white border border-paper2 rounded-md px-3 py-2 text-sm focus:border-gold outline-none">
                  <option value="every_exchange">Every Exchange</option>
                  <option value="first_exchange">First Exchange Only</option>
                </select>
              </div>
            </div>

            <div className="flex items-center justify-between pt-5 border-t border-paper2">
              <div>
                <p className="font-medium text-ink text-sm">Auto Credit Wallet</p>
                <p className="text-xs text-muted">Automatically credit the referrer's wallet upon exchange completion.</p>
              </div>
              <select name="referral_auto_credit" defaultValue={stats.settings.referral_auto_credit.toString()} className="bg-paper border border-paper2 rounded-md px-3 py-1.5 text-sm">
                <option value="true">Yes</option>
                <option value="false">No</option>
              </select>
            </div>

            <div className="pt-4">
              <button
                type="submit"
                disabled={updateSettings.isPending}
                className="bg-gold text-ink font-medium px-6 py-2 rounded-md hover:bg-gold/90 transition-colors disabled:opacity-50"
              >
                {updateSettings.isPending ? 'Saving...' : 'Save Settings'}
              </button>
            </div>
          </form>
        </div>
      ) : null}
    </div>
  )
}
