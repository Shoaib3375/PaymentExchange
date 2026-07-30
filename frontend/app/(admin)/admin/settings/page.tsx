'use client'
import { useState, useEffect } from 'react'
import { useQuery, useMutation } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminSettingApi } from '@/lib/api/admin'

const SETTING_LABELS: Record<string, string> = {
  registration_enabled: 'User registration',
  guest_exchange_enabled: 'Guest exchange',
  kyc_required: 'KYC required for exchange',
  maintenance_mode: 'Maintenance mode',
  email_notifications: 'Email notifications',
  api_access: 'API access',
}

export default function AdminSettingsPage() {
  const { data, isLoading } = useQuery({
    queryKey: ['admin-settings'],
    queryFn: () => AdminSettingApi.list().then((r) => r.data.data ?? r.data),
  })

  const [settings, setSettings] = useState<Record<string, boolean>>({})

  useEffect(() => {
    if (data) {
      const parsed: Record<string, boolean> = {}
      if (Array.isArray(data)) {
        data.forEach((s: { key: string; value: string | boolean }) => { parsed[s.key] = Boolean(s.value) })
      } else {
        Object.entries(data).forEach(([k, v]) => { parsed[k] = Boolean(v) })
      }
      setSettings(parsed)
    }
  }, [data])

  const save = useMutation({
    mutationFn: () => AdminSettingApi.update(settings),
    onSuccess: () => toast.success('Settings saved'),
    onError: () => toast.error('Failed to save settings'),
  })

  const toggle = (key: string) => setSettings((s) => ({ ...s, [key]: !s[key] }))

  return (
    <>
      <div className="flex items-center justify-between">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Settings</h1>
          <p className="text-sm text-muted mt-0.5">Platform configuration</p>
        </div>
        <button onClick={() => save.mutate()} disabled={save.isPending}
          className="bg-ink text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
          {save.isPending ? 'Saving…' : 'Save changes'}
        </button>
      </div>

      <div className="bg-white border border-paper2 rounded-lg divide-y divide-paper2 max-w-lg">
        {isLoading ? (
          Array.from({ length: 6 }).map((_, i) => (
            <div key={i} className="flex items-center justify-between p-5">
              <div className="skeleton h-4 w-40" />
              <div className="skeleton h-6 w-10 rounded-full" />
            </div>
          ))
        ) : Object.keys(SETTING_LABELS).map((key) => (
          <div key={key} className="flex items-center justify-between p-5">
            <div>
              <p className="text-sm font-medium">{SETTING_LABELS[key]}</p>
              <p className="text-xs text-muted font-mono mt-0.5">{key}</p>
            </div>
            <button type="button" onClick={() => toggle(key)}
              className={`w-10 h-6 rounded-full relative transition-colors ${settings[key] ? 'bg-emerald' : 'bg-paper2'}`}>
              <span className={`absolute top-1 w-4 h-4 rounded-full bg-white shadow transition-transform ${settings[key] ? 'translate-x-5' : 'translate-x-1'}`} />
            </button>
          </div>
        ))}
      </div>
    </>
  )
}
