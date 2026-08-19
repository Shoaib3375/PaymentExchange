'use client'
import { useState, useEffect } from 'react'
import { useQuery, useMutation } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminSettingApi } from '@/lib/api/admin'

const SETTING_LABELS: Record<string, string> = {
  registrations_open: 'User registration',
  guest_exchange_enabled: 'Guest exchange',
  kyc_required_before_exchange: 'KYC required for exchange',
  maintenance_mode: 'Maintenance mode',
  email_notifications: 'Email notifications',
  api_enabled: 'API access',
}

export default function AdminSettingsPage() {
  const { data, isLoading } = useQuery({
    queryKey: ['admin-settings'],
    queryFn: () => AdminSettingApi.list().then((r) => r.data.data ?? r.data),
  })

  const [settings, setSettings] = useState<Record<string, any>>({})

  useEffect(() => {
    if (data) {
      const parsed: Record<string, any> = {}
      if (Array.isArray(data)) {
        data.forEach((s: { key: string; value: any }) => { parsed[s.key] = s.value })
      } else {
        Object.entries(data).forEach(([k, v]) => { parsed[k] = v })
      }
      setSettings(parsed)
    }
  }, [data])

  const save = useMutation({
    mutationFn: () => AdminSettingApi.update(settings),
    onSuccess: () => toast.success('Settings saved'),
    onError: () => toast.error('Failed to save settings'),
  })

  const toggle = (key: string) => setSettings((s) => ({ ...s, [key]: !Boolean(s[key]) }))

  return (
    <>
      <div className="flex items-center justify-between">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Settings</h1>
          <p className="text-sm text-muted mt-0.5">Platform configuration and defaults</p>
        </div>
        <button onClick={() => save.mutate()} disabled={save.isPending}
          className="bg-ink text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60 flex items-center gap-2">
          {save.isPending ? 'Saving…' : 'Save changes'}
        </button>
      </div>

      <div className="grid grid-cols-1 md:grid-cols-2 gap-6 mt-6 max-w-4xl">
          {/* Main Toggles */}
          <div className="bg-white border border-paper2 rounded-lg divide-y divide-paper2 overflow-hidden shadow-sm">
             <div className="px-5 py-4 bg-paper/30 font-medium text-sm border-b border-paper2">System Configuration</div>
            {isLoading ? (
              Array.from({ length: 6 }).map((_, i) => (
                <div key={i} className="flex items-center justify-between p-5 text-sm">
                  <div className="skeleton h-4 w-40" />
                  <div className="skeleton h-6 w-10 rounded-full" />
                </div>
              ))
            ) : Object.keys(SETTING_LABELS).map((key) => (
              <div key={key} className="flex items-center justify-between p-5 hover:bg-paper/20">
                <div>
                  <p className="text-sm font-medium">{SETTING_LABELS[key]}</p>
                  <p className="text-[11px] text-muted font-mono mt-0.5">{key}</p>
                </div>
                <button type="button" onClick={() => toggle(key)}
                  className={`w-10 h-6 rounded-full relative transition-colors shrink-0 ${settings[key] ? 'bg-emerald' : 'bg-paper2'}`}>
                  <span className={`absolute top-1 w-4 h-4 rounded-full bg-white shadow transition-transform ${settings[key] ? 'translate-x-5' : 'translate-x-1'}`} />
                </button>
              </div>
            ))}
          </div>

          <div className="space-y-6">
              {/* Currency Configuration */}
              <div className="bg-white border border-paper2 rounded-lg overflow-hidden shadow-sm">
                  <div className="px-5 py-4 bg-paper/30 font-medium text-sm border-b border-paper2">Currency Defaults</div>
                  <div className="p-5">
                      <label className="block text-sm font-medium mb-1">Site Base Currency</label>
                      <p className="text-xs text-muted mb-3">All dynamic exchange rates and statistics will be calculated relative to this base currency code.</p>
                      
                      {isLoading ? (
                          <div className="skeleton h-10 w-full" />
                      ) : (
                          <input 
                              type="text" 
                              value={settings.base_currency || ''} 
                              onChange={(e) => setSettings({...settings, base_currency: e.target.value.toUpperCase()})}
                              placeholder="e.g. BDT"
                              className="w-full border border-paper2 rounded px-3 py-2 text-sm outline-none focus:border-gold font-mono uppercase"
                              maxLength={10}
                          />
                      )}
                  </div>
              </div>
          </div>
      </div>
    </>
  )
}
