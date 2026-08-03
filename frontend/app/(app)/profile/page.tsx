'use client'
import { useState } from 'react'
import { useProfile, useUpdateProfile, useChangePassword, useSessions, useRevokeSession, useToggle2fa } from '@/lib/hooks'
import { useAuthStore } from '@/lib/stores/authStore'
import type { Session } from '@/lib/types'

type Tab = 'profile' | 'password' | 'sessions' | '2fa'

export default function ProfilePage() {
  const [tab, setTab] = useState<Tab>('profile')
  const user = useAuthStore((s) => s.user)
  const { isLoading } = useProfile()
  const updateProfile = useUpdateProfile()
  const changePassword = useChangePassword()
  const { data: sessions } = useSessions()
  const revokeSession = useRevokeSession()
  const [twoFaPassword, setTwoFaPassword] = useState('')
  const toggle2fa = useToggle2fa(user?.two_factor_enabled ?? false, twoFaPassword)

  const [name, setName] = useState(user?.name ?? '')
  const [phone, setPhone] = useState(user?.phone ?? '')
  const [curPw, setCurPw] = useState('')
  const [newPw, setNewPw] = useState('')
  const [newPwConfirm, setNewPwConfirm] = useState('')

  const TABS: { key: Tab; label: string }[] = [
    { key: 'profile', label: 'Profile' },
    { key: 'password', label: 'Password' },
    { key: 'sessions', label: 'Sessions' },
    { key: '2fa', label: '2FA' },
  ]

  if (isLoading) return <p className="text-sm text-muted">Loading…</p>

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">Profile & Settings</h1>
        <p className="text-sm text-muted mt-0.5">Manage your account details and security</p>
      </div>

      <div className="flex gap-1 border-b border-paper2">
        {TABS.map((t) => (
          <button key={t.key} onClick={() => setTab(t.key)}
            className={`px-4 py-2.5 text-sm font-medium border-b-2 transition-colors ${tab === t.key ? 'border-gold text-ink' : 'border-transparent text-muted hover:text-ink'}`}>
            {t.label}
          </button>
        ))}
      </div>

      {tab === 'profile' && (
        <div className="max-w-md bg-white border border-paper2 rounded-lg p-6 space-y-4">
          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Full name</label>
            <input type="text" value={name} onChange={(e) => setName(e.target.value)} className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
          </div>
          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Email</label>
            <input type="email" value={user?.email ?? ''} disabled className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm bg-paper text-muted" />
          </div>
          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Phone</label>
            <input type="tel" value={phone} onChange={(e) => setPhone(e.target.value)} className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm font-mono outline-none focus:border-gold" />
          </div>
          <button onClick={() => updateProfile.mutate({ name, phone })} disabled={updateProfile.isPending}
            className="w-full bg-ink text-white font-medium text-sm py-3 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
            {updateProfile.isPending ? 'Saving…' : 'Save changes'}
          </button>
        </div>
      )}

      {tab === 'password' && (
        <div className="max-w-md bg-white border border-paper2 rounded-lg p-6 space-y-4">
          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Current password</label>
            <input type="password" value={curPw} onChange={(e) => setCurPw(e.target.value)} placeholder="••••••••" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
          </div>
          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">New password</label>
            <input type="password" value={newPw} onChange={(e) => setNewPw(e.target.value)} placeholder="••••••••" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
          </div>
          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Confirm new password</label>
            <input type="password" value={newPwConfirm} onChange={(e) => setNewPwConfirm(e.target.value)} placeholder="••••••••" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
          </div>
          <button onClick={() => changePassword.mutate({ current_password: curPw, password: newPw, password_confirmation: newPwConfirm })} disabled={changePassword.isPending}
            className="w-full bg-ink text-white font-medium text-sm py-3 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
            {changePassword.isPending ? 'Changing…' : 'Change password'}
          </button>
        </div>
      )}

      {tab === 'sessions' && (
        <div className="max-w-2xl space-y-3">
          {sessions?.length === 0 ? <p className="text-sm text-muted">No active sessions.</p> :
          sessions?.map((s: Session) => (
            <div key={s.id} className="bg-white border border-paper2 rounded-lg p-4 flex items-center justify-between gap-4">
              <div>
                <p className="text-sm font-medium">{s.user_agent}</p>
                <p className="text-xs text-muted font-mono mt-0.5">{s.ip} · Last active {new Date(s.last_active).toLocaleString()}</p>
                {s.is_current && <span className="stamp text-emerald mt-1">Current session</span>}
              </div>
              {!s.is_current && (
                <button onClick={() => revokeSession.mutate(s.id)} disabled={revokeSession.isPending}
                  className="text-xs font-medium text-brick hover:underline shrink-0 disabled:opacity-60">Revoke</button>
              )}
            </div>
          ))}
        </div>
      )}

      {tab === '2fa' && (
        <div className="max-w-md bg-white border border-paper2 rounded-lg p-6">
          <div className="flex items-center justify-between mb-4">
            <div>
              <h3 className="font-display font-semibold">Two-factor authentication</h3>
              <p className="text-sm text-muted mt-1">Add an extra layer of security to your account.</p>
            </div>
            <span className={`stamp ${user?.two_factor_enabled ? 'text-emerald' : 'text-muted'}`}>{user?.two_factor_enabled ? 'Enabled' : 'Disabled'}</span>
          </div>
          {user?.two_factor_enabled && (
            <div className="mb-4">
              <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Confirm password to disable</label>
              <input type="password" value={twoFaPassword} onChange={(e) => setTwoFaPassword(e.target.value)}
                placeholder="••••••••" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
            </div>
          )}
          <button onClick={() => toggle2fa.mutate()} disabled={toggle2fa.isPending || (user?.two_factor_enabled && !twoFaPassword)}
            className={`w-full font-medium text-sm py-3 rounded-md transition-colors disabled:opacity-60 ${user?.two_factor_enabled ? 'bg-brick text-white hover:bg-brick/90' : 'bg-emerald text-white hover:bg-emerald/90'}`}>
            {toggle2fa.isPending ? 'Updating…' : user?.two_factor_enabled ? 'Disable 2FA' : 'Enable 2FA'}
          </button>
        </div>
      )}
    </>
  )
}
