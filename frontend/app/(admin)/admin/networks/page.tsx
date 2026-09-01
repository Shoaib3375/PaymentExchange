'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminNetworkApi } from '@/lib/api/admin'

type Network = {
  id: number; name: string; identifier: string; chain_id: string | null
  required_confirmations: number; deposit_enabled: boolean
  withdrawal_enabled: boolean; active: boolean
}
type AssetNetwork = {
  id: number; currency_id: number; network_id: number
  currency?: { code: string }; network?: { identifier: string; name: string }
  contract_address: string | null; decimals: number
  min_deposit: string; max_deposit: string | null
  min_withdrawal: string; max_withdrawal: string | null
  withdrawal_fee: string; deposit_enabled: boolean; withdrawal_enabled: boolean
}

function Toggle({ value, onChange }: { value: boolean; onChange: (v: boolean) => void }) {
  return (
    <button
      type="button"
      onClick={() => onChange(!value)}
      className={`relative inline-flex h-5 w-9 rounded-full transition-colors ${value ? 'bg-emerald-600' : 'bg-gray-300'}`}
    >
      <span className={`inline-block h-4 w-4 mt-0.5 rounded-full bg-white shadow transition-transform ${value ? 'translate-x-4' : 'translate-x-0.5'}`} />
    </button>
  )
}

export default function AdminNetworksPage() {
  const qc = useQueryClient()
  const [tab, setTab] = useState<'networks' | 'asset-networks'>('networks')
  const [showCreate, setShowCreate] = useState(false)
  const [form, setForm] = useState({ name: '', identifier: '', chain_id: '', required_confirmations: 1, deposit_enabled: true, withdrawal_enabled: true, active: true })
  const [anFilter, setAnFilter] = useState<{ currency_id?: number; network_id?: number }>({})
  const [showAnCreate, setShowAnCreate] = useState(false)
  const [anForm, setAnForm] = useState({ currency_id: '', network_id: '', contract_address: '', decimals: 6, min_deposit: '10', max_deposit: '', min_withdrawal: '10', max_withdrawal: '', withdrawal_fee: '1', deposit_enabled: true, withdrawal_enabled: true })

  const { data: networks = [], isLoading } = useQuery({ queryKey: ['admin-networks'], queryFn: () => AdminNetworkApi.list().then(r => r.data.data ?? r.data) })
  const { data: assetNetworks = [], isLoading: anLoading } = useQuery({ queryKey: ['admin-asset-networks', anFilter], queryFn: () => AdminNetworkApi.assetNetworks(anFilter).then(r => r.data.data ?? r.data) })

  const createNetwork = useMutation({
    mutationFn: (p: typeof form) => AdminNetworkApi.create({ ...p, chain_id: p.chain_id || null }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-networks'] }); setShowCreate(false); toast.success('Network created') },
    onError: () => toast.error('Failed to create network'),
  })
  const updateNetwork = useMutation({
    mutationFn: ({ id, p }: { id: number; p: Partial<Network> }) => AdminNetworkApi.update(id, p as Record<string, unknown>),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-networks'] }); toast.success('Updated') },
  })
  const createAssetNetwork = useMutation({
    mutationFn: (p: typeof anForm) => AdminNetworkApi.createAssetNetwork({ ...p, currency_id: Number(p.currency_id), network_id: Number(p.network_id), decimals: Number(p.decimals), max_deposit: p.max_deposit || null, max_withdrawal: p.max_withdrawal || null }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-asset-networks'] }); setShowAnCreate(false); toast.success('Asset-network created') },
    onError: () => toast.error('Failed'),
  })
  const updateAssetNetwork = useMutation({
    mutationFn: ({ id, p }: { id: number; p: Partial<AssetNetwork> }) => AdminNetworkApi.updateAssetNetwork(id, p as Record<string, unknown>),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-asset-networks'] }); toast.success('Updated') },
  })

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-2xl font-bold text-ink">Networks</h1>
          <p className="text-sm text-muted mt-0.5">Blockchain networks and asset-network configurations</p>
        </div>
      </div>

      {/* Tabs */}
      <div className="flex gap-1 border-b border-paper2">
        {(['networks', 'asset-networks'] as const).map(t => (
          <button key={t} onClick={() => setTab(t)} className={`px-4 py-2 text-sm font-medium border-b-2 -mb-px transition-colors ${tab === t ? 'border-gold text-ink' : 'border-transparent text-muted hover:text-ink'}`}>
            {t === 'networks' ? 'Networks' : 'Asset Networks'}
          </button>
        ))}
      </div>

      {tab === 'networks' && (
        <div className="space-y-4">
          <div className="flex justify-end">
            <button onClick={() => setShowCreate(!showCreate)} className="px-4 py-2 bg-ink text-white text-sm rounded-lg hover:bg-ink/90">+ Add Network</button>
          </div>

          {showCreate && (
            <div className="bg-paper border border-paper2 rounded-xl p-6 space-y-4">
              <h3 className="font-semibold text-ink">New Network</h3>
              <div className="grid grid-cols-2 gap-4">
                {[['name', 'Name'], ['identifier', 'Identifier (e.g. TRC20)'], ['chain_id', 'Chain ID (optional)']].map(([k, l]) => (
                  <div key={k}><label className="text-xs text-muted mb-1 block">{l}</label>
                    <input value={(form as Record<string, unknown>)[k] as string} onChange={e => setForm(f => ({ ...f, [k]: e.target.value }))} className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm" /></div>
                ))}
                <div><label className="text-xs text-muted mb-1 block">Required Confirmations</label>
                  <input type="number" value={form.required_confirmations} onChange={e => setForm(f => ({ ...f, required_confirmations: +e.target.value }))} className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm" /></div>
              </div>
              <div className="flex gap-6">
                {[['deposit_enabled', 'Deposits'], ['withdrawal_enabled', 'Withdrawals'], ['active', 'Active']].map(([k, l]) => (
                  <label key={k} className="flex items-center gap-2 text-sm"><Toggle value={(form as unknown as Record<string, boolean>)[k]} onChange={v => setForm(f => ({ ...f, [k]: v }))} />{l}</label>
                ))}
              </div>
              <div className="flex gap-2">
                <button onClick={() => createNetwork.mutate(form)} disabled={createNetwork.isPending} className="px-4 py-2 bg-gold text-ink text-sm rounded-lg font-medium hover:opacity-90">
                  {createNetwork.isPending ? 'Saving…' : 'Save'}
                </button>
                <button onClick={() => setShowCreate(false)} className="px-4 py-2 bg-paper border border-paper2 text-sm rounded-lg">Cancel</button>
              </div>
            </div>
          )}

          {isLoading ? <div className="animate-pulse h-40 bg-paper2 rounded-xl" /> : (
            <div className="bg-white rounded-xl border border-paper2 overflow-hidden">
              <table className="w-full text-sm">
                <thead className="bg-paper border-b border-paper2">
                  <tr>{['Identifier', 'Name', 'Chain ID', 'Confirmations', 'Deposits', 'Withdrawals', 'Active'].map(h => (
                    <th key={h} className="px-4 py-3 text-left text-xs font-medium text-muted uppercase">{h}</th>
                  ))}</tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {(networks as Network[]).map(n => (
                    <tr key={n.id} className="hover:bg-paper/50">
                      <td className="px-4 py-3 font-mono font-semibold text-gold">{n.identifier}</td>
                      <td className="px-4 py-3 text-ink">{n.name}</td>
                      <td className="px-4 py-3 text-muted font-mono">{n.chain_id || '—'}</td>
                      <td className="px-4 py-3 text-center">{n.required_confirmations}</td>
                      {[n.deposit_enabled, n.withdrawal_enabled, n.active].map((v, i) => (
                        <td key={i} className="px-4 py-3">
                          <Toggle value={v} onChange={nv => updateNetwork.mutate({ id: n.id, p: [{ deposit_enabled: nv }, { withdrawal_enabled: nv }, { active: nv }][i] })} />
                        </td>
                      ))}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}

      {tab === 'asset-networks' && (
        <div className="space-y-4">
          <div className="flex items-center justify-between">
            <div className="flex gap-2">
              <input placeholder="Filter by network ID" type="number" onChange={e => setAnFilter(f => ({ ...f, network_id: e.target.value ? +e.target.value : undefined }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm w-40" />
              <input placeholder="Filter by currency ID" type="number" onChange={e => setAnFilter(f => ({ ...f, currency_id: e.target.value ? +e.target.value : undefined }))} className="border border-paper2 rounded-lg px-3 py-2 text-sm w-40" />
            </div>
            <button onClick={() => setShowAnCreate(!showAnCreate)} className="px-4 py-2 bg-ink text-white text-sm rounded-lg hover:bg-ink/90">+ Add Asset-Network</button>
          </div>

          {showAnCreate && (
            <div className="bg-paper border border-paper2 rounded-xl p-6 space-y-4">
              <h3 className="font-semibold text-ink">New Asset-Network</h3>
              <div className="grid grid-cols-3 gap-4">
                {[['currency_id','Currency ID'],['network_id','Network ID'],['contract_address','Contract Address'],['decimals','Decimals'],['min_deposit','Min Deposit'],['max_deposit','Max Deposit'],['min_withdrawal','Min Withdrawal'],['max_withdrawal','Max Withdrawal'],['withdrawal_fee','Withdrawal Fee']].map(([k,l]) => (
                  <div key={k}><label className="text-xs text-muted mb-1 block">{l}</label>
                    <input value={(anForm as Record<string, unknown>)[k] as string} onChange={e => setAnForm(f => ({ ...f, [k]: e.target.value }))} className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm" /></div>
                ))}
              </div>
              <div className="flex gap-6">
                {[['deposit_enabled','Deposits'],['withdrawal_enabled','Withdrawals']].map(([k,l]) => (
                  <label key={k} className="flex items-center gap-2 text-sm"><Toggle value={(anForm as unknown as Record<string, boolean>)[k]} onChange={v => setAnForm(f => ({ ...f, [k]: v }))} />{l}</label>
                ))}
              </div>
              <div className="flex gap-2">
                <button onClick={() => createAssetNetwork.mutate(anForm)} disabled={createAssetNetwork.isPending} className="px-4 py-2 bg-gold text-ink text-sm rounded-lg font-medium">
                  {createAssetNetwork.isPending ? 'Saving…' : 'Save'}
                </button>
                <button onClick={() => setShowAnCreate(false)} className="px-4 py-2 bg-paper border border-paper2 text-sm rounded-lg">Cancel</button>
              </div>
            </div>
          )}

          {anLoading ? <div className="animate-pulse h-40 bg-paper2 rounded-xl" /> : (
            <div className="bg-white rounded-xl border border-paper2 overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="bg-paper border-b border-paper2">
                  <tr>{['Currency','Network','Decimals','Min Deposit','Withdrawal Fee','Deposits','Withdrawals'].map(h => (
                    <th key={h} className="px-4 py-3 text-left text-xs font-medium text-muted uppercase">{h}</th>
                  ))}</tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {(assetNetworks as AssetNetwork[]).map(an => (
                    <tr key={an.id} className="hover:bg-paper/50">
                      <td className="px-4 py-3 font-mono font-semibold">{an.currency?.code ?? an.currency_id}</td>
                      <td className="px-4 py-3 text-gold font-mono">{an.network?.identifier ?? an.network_id}</td>
                      <td className="px-4 py-3 text-center">{an.decimals}</td>
                      <td className="px-4 py-3 font-mono">{an.min_deposit}</td>
                      <td className="px-4 py-3 font-mono">{an.withdrawal_fee}</td>
                      {[an.deposit_enabled, an.withdrawal_enabled].map((v, i) => (
                        <td key={i} className="px-4 py-3">
                          <Toggle value={v} onChange={nv => updateAssetNetwork.mutate({ id: an.id, p: [{ deposit_enabled: nv }, { withdrawal_enabled: nv }][i] })} />
                        </td>
                      ))}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}
    </div>
  )
}
