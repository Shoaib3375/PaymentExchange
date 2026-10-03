'use client'

import { useState } from 'react'
import { toast } from 'sonner'
import { useReferralStats } from '@/lib/hooks'
import { CardSkeleton } from '@/components/shared/Skeleton'
import type { ReferralStats, ReferralReward, ReferredFriend, ReferralEarnings } from '@/lib/types'

export default function ReferralsPage() {
  const { data, isLoading } = useReferralStats()
  const stats = data as ReferralStats | undefined
  const [copied, setCopied] = useState(false)

  const handleCopyLink = () => {
    if (!stats?.referral_link) return
    navigator.clipboard.writeText(stats.referral_link)
    setCopied(true)
    toast.success('Referral link copied to clipboard')
    setTimeout(() => setCopied(false), 2000)
  }

  const handleCopyCode = () => {
    if (!stats?.referral_code) return
    navigator.clipboard.writeText(stats.referral_code)
    toast.success('Referral code copied to clipboard')
  }

  if (isLoading) {
    return (
      <div className="space-y-6">
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
          <CardSkeleton /><CardSkeleton /><CardSkeleton /><CardSkeleton />
        </div>
        <CardSkeleton />
      </div>
    )
  }

  if (!stats) {
    return (
      <div className="bg-white border border-paper2 rounded-lg p-10 text-center">
        <h2 className="text-xl font-semibold mb-2">Referral System</h2>
        <p className="text-muted">Could not load referral data or the system is currently disabled.</p>
      </div>
    )
  }

  const totalEarningsUsd = stats.earnings.find(e => e.currency_code === 'USD')?.total_amount || '0.00'

  return (
    <div className="space-y-6 pb-10">
      <div className="flex flex-col md:flex-row md:items-center justify-between gap-4">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Referrals & Rewards</h1>
          <p className="text-sm text-muted mt-0.5">Invite friends and earn {stats.commission_rate}% commission on their exchanges.</p>
        </div>
      </div>

      <div className="bg-ink text-white rounded-xl p-6 relative overflow-hidden">
        <div className="absolute top-0 right-0 w-64 h-64 bg-gold/10 rounded-full blur-3xl -mr-10 -mt-10 pointer-events-none" />
        
        <div className="relative z-10 grid grid-cols-1 md:grid-cols-2 gap-8 items-center">
          <div>
            <h2 className="text-xl font-display font-semibold mb-2">Share your link</h2>
            <p className="text-paper/70 text-sm mb-6">
              When your friends sign up using your link, you'll earn a commission on every exchange they complete.
            </p>
            
            <div className="space-y-4">
              <div>
                <label className="text-xs uppercase tracking-wider text-paper/50 mb-1 block">Your Referral Link</label>
                <div className="flex items-center gap-2">
                  <input 
                    type="text" 
                    readOnly 
                    value={stats.referral_link} 
                    className="flex-1 bg-paper2/10 border border-paper2/20 text-white text-sm rounded-lg px-4 py-2.5 focus:outline-none"
                  />
                  <button 
                    onClick={handleCopyLink}
                    className="shrink-0 bg-gold text-ink font-medium px-4 py-2.5 rounded-lg hover:bg-gold/90 transition-colors text-sm flex items-center gap-2"
                  >
                    {copied ? (
                      <><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M20 6L9 17l-5-5"/></svg> Copied</>
                    ) : (
                      <><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg> Copy Link</>
                    )}
                  </button>
                </div>
              </div>
              
              <div>
                <label className="text-xs uppercase tracking-wider text-paper/50 mb-1 block">Your Referral Code</label>
                <div className="flex items-center gap-2">
                  <div className="bg-paper2/10 border border-paper2/20 text-white text-lg font-mono tracking-wider font-semibold rounded-lg px-4 py-2 inline-block">
                    {stats.referral_code}
                  </div>
                  <button onClick={handleCopyCode} className="text-gold hover:text-gold/80 text-sm p-2">
                    Copy Code
                  </button>
                </div>
              </div>
            </div>
          </div>

          <div className="grid grid-cols-2 gap-4">
            <div className="bg-white/5 border border-white/10 rounded-lg p-5">
              <p className="text-paper/60 text-xs tracking-wider uppercase mb-1">Total Referrals</p>
              <p className="text-3xl font-display font-medium text-white">{stats.referrals_count}</p>
            </div>
            <div className="bg-white/5 border border-white/10 rounded-lg p-5">
              <p className="text-paper/60 text-xs tracking-wider uppercase mb-1">Active Referrals</p>
              <p className="text-3xl font-display font-medium text-emerald">{stats.active_referrals_count}</p>
            </div>
            <div className="bg-white/5 border border-white/10 rounded-lg p-5 col-span-2">
              <p className="text-paper/60 text-xs tracking-wider uppercase mb-1">Total Earnings</p>
              <div className="flex items-end gap-2">
                <p className="text-4xl font-display font-medium text-gold">${parseFloat(totalEarningsUsd).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</p>
                <p className="text-paper/60 mb-1">USD equiv.</p>
              </div>
              {stats.earnings.filter((e: ReferralEarnings) => e.currency_code !== 'USD').length > 0 && (
                <div className="flex flex-wrap gap-2 mt-3">
                  {stats.earnings.filter((e: ReferralEarnings) => e.currency_code !== 'USD').map((e: ReferralEarnings) => (
                    <span key={e.currency_id} className="text-xs bg-white/10 px-2 py-1 rounded">
                      {parseFloat(e.total_amount).toLocaleString()} {e.currency_code}
                    </span>
                  ))}
                </div>
              )}
            </div>
          </div>
        </div>
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
        {/* Referred Friends */}
        <div className="bg-white border border-paper2 rounded-xl overflow-hidden">
          <div className="px-5 py-4 border-b border-paper2">
            <h2 className="font-semibold text-ink">Referred Friends</h2>
          </div>
          <div className="divide-y divide-paper2 max-h-[400px] overflow-y-auto">
            {stats.friends.length === 0 ? (
              <p className="p-5 text-sm text-muted text-center">You haven't referred anyone yet.</p>
            ) : (
              stats.friends.map((friend: ReferredFriend) => (
                <div key={friend.id} className="flex items-center justify-between p-4 hover:bg-paper/30 transition-colors">
                  <div className="flex items-center gap-3">
                    <div className="w-10 h-10 rounded-full bg-ink/5 flex items-center justify-center font-display font-semibold text-ink">
                      {friend.name.charAt(0).toUpperCase()}
                    </div>
                    <div>
                      <p className="text-sm font-medium text-ink">{friend.username}</p>
                      <p className="text-xs text-muted">Joined {new Date(friend.joined_at).toLocaleDateString()}</p>
                    </div>
                  </div>
                  <div className="text-right">
                    <p className="text-sm font-medium">{friend.completed_exchanges} exchanges</p>
                    <span className={`text-xs px-2 py-0.5 rounded-full inline-block mt-1 ${friend.status === 'active' ? 'bg-emerald/10 text-emerald' : 'bg-paper text-muted'}`}>
                      {friend.status}
                    </span>
                  </div>
                </div>
              ))
            )}
          </div>
        </div>

        {/* Reward History */}
        <div className="bg-white border border-paper2 rounded-xl overflow-hidden">
          <div className="px-5 py-4 border-b border-paper2">
            <h2 className="font-semibold text-ink">Recent Rewards</h2>
          </div>
          <div className="divide-y divide-paper2 max-h-[400px] overflow-y-auto">
            {stats.rewards.length === 0 ? (
              <p className="p-5 text-sm text-muted text-center">No rewards earned yet.</p>
            ) : (
              stats.rewards.map((reward: ReferralReward) => (
                <div key={reward.id} className="p-4 hover:bg-paper/30 transition-colors flex justify-between items-center">
                  <div>
                    <p className="text-sm font-medium text-ink flex items-center gap-1.5">
                      <span className="w-2 h-2 rounded-full bg-emerald shrink-0"></span>
                      Earned {parseFloat(reward.amount).toString()} {reward.currency_code}
                    </p>
                    <p className="text-xs text-muted mt-1">
                      From {reward.referred_username} • {new Date(reward.created_at).toLocaleDateString()}
                    </p>
                  </div>
                  <div className="text-right">
                    <span className="text-xs bg-gold/10 text-gold-dark px-2 py-1 rounded">
                      {reward.commission_rate ? `${reward.commission_rate}%` : 'Flat Rate'}
                    </span>
                  </div>
                </div>
              ))
            )}
          </div>
        </div>
      </div>
    </div>
  )
}
