'use client'
import { useState } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminComplianceApi } from '@/lib/api/admin'

type JurRule = { id: number; country_code: string; customer_type: string; product: string; asset_code: string; allowed: boolean; kyc_level_required: number; daily_limit: string | null; monthly_limit: string | null; per_transaction_limit: string | null; manual_review_required: boolean; reason: string | null; active: boolean }
type RiskCase = { id: number; uuid: string; user_id: number; order_id: number | null; reason: string; severity: string; status: string; reviewer: string | null; notes: string | null; resolved_at: string | null; created_at: string }
type ScreenResult = { id: number; subject_type: string; subject_id: number; provider: string; check_type: string; result: string; risk_score: string | null; notes: string | null; screened_at: string }

const SEVERITY_COLOR: Record<string,string> = { low:'bg-gray-100 text-gray-600', medium:'bg-yellow-50 text-yellow-700', high:'bg-orange-100 text-orange-700', critical:'bg-red-100 text-red-700' }
const CASE_STATUS_COLOR: Record<string,string> = { open:'bg-red-50 text-red-700', investigating:'bg-yellow-50 text-yellow-700', customer_contacted:'bg-blue-50 text-blue-700', escalated:'bg-orange-100 text-orange-700', cleared:'bg-emerald-100 text-emerald-700', rejected:'bg-gray-100 text-gray-600' }

export default function AdminCompliancePage() {
  const qc = useQueryClient()
  const [tab, setTab] = useState<'jurisdiction' | 'cases' | 'screening'>('jurisdiction')
  const [showCreate, setShowCreate] = useState(false)
  const [editId, setEditId] = useState<number | null>(null)
  const [selectedCase, setSelectedCase] = useState<RiskCase | null>(null)
  const [caseUpdate, setCaseUpdate] = useState({ status: '', notes: '' })
  const [screenUserId, setScreenUserId] = useState('')
  const [ruleForm, setRuleForm] = useState({ country_code: '', customer_type: '*', product: '*', asset_code: '*', allowed: true, kyc_level_required: 1, daily_limit: '', monthly_limit: '', per_transaction_limit: '', manual_review_required: false, reason: '' })

  const rulesQ     = useQuery({ queryKey: ['compliance-rules'],    queryFn: () => AdminComplianceApi.jurisdictionRules().then(r => r.data) })
  const casesQ     = useQuery({ queryKey: ['compliance-cases'],    queryFn: () => AdminComplianceApi.riskCases().then(r => r.data) })
  const screeningQ = useQuery({ queryKey: ['compliance-screening'], queryFn: () => AdminComplianceApi.screeningResults().then(r => r.data) })

  const rules: JurRule[]      = rulesQ.data?.data ?? rulesQ.data ?? []
  const cases: RiskCase[]     = casesQ.data?.data ?? casesQ.data ?? []
  const screening: ScreenResult[] = screeningQ.data?.data ?? screeningQ.data ?? []

  const createRule = useMutation({
    mutationFn: () => AdminComplianceApi.createRule({ ...ruleForm, allowed: ruleForm.allowed, daily_limit: ruleForm.daily_limit || null, monthly_limit: ruleForm.monthly_limit || null, per_transaction_limit: ruleForm.per_transaction_limit || null }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['compliance-rules'] }); setShowCreate(false); toast.success('Rule created') },
    onError: () => toast.error('Failed'),
  })
  const toggleRule = useMutation({
    mutationFn: ({ id, allowed }: { id: number; allowed: boolean }) => AdminComplianceApi.updateRule(id, { allowed }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['compliance-rules'] }); toast.success('Updated') },
  })
  const updateCase = useMutation({
    mutationFn: ({ id }: { id: number }) => AdminComplianceApi.updateCase(id, caseUpdate as Record<string,unknown>),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['compliance-cases'] }); setSelectedCase(null); toast.success('Case updated') },
    onError: () => toast.error('Failed'),
  })
  const screenUser = useMutation({
    mutationFn: () => AdminComplianceApi.screenUser(Number(screenUserId)),
    onSuccess: (d) => { qc.invalidateQueries({ queryKey: ['compliance-screening'] }); toast.success(`Screening result: ${(d as {data:{result:string}}).data.result}`) },
    onError: () => toast.error('Failed'),
  })

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold text-ink">Compliance</h1>
        <p className="text-sm text-muted mt-0.5">Jurisdiction rules, risk cases, and screening results</p>
      </div>

      <div className="flex gap-1 border-b border-paper2">
        {(['jurisdiction','cases','screening'] as const).map(t => (
          <button key={t} onClick={() => setTab(t)} className={`px-4 py-2 text-sm font-medium border-b-2 -mb-px capitalize transition-colors ${tab === t ? 'border-gold text-ink' : 'border-transparent text-muted hover:text-ink'}`}>
            {t === 'jurisdiction' ? 'Jurisdiction Rules' : t === 'cases' ? 'Risk Cases' : 'Screening Results'}
          </button>
        ))}
      </div>

      {tab === 'jurisdiction' && (
        <div className="space-y-4">
          <div className="flex justify-end">
            <button onClick={() => setShowCreate(!showCreate)} className="px-4 py-2 bg-ink text-white text-sm rounded-lg hover:bg-ink/90">+ Add Rule</button>
          </div>

          {showCreate && (
            <div className="bg-paper border border-paper2 rounded-xl p-6 space-y-4">
              <h3 className="font-semibold text-ink">New Jurisdiction Rule</h3>
              <div className="grid grid-cols-3 gap-4">
                {[['country_code','Country Code (ISO-2 or *)'],['customer_type','Customer Type (* / individual / business)'],['product','Product (* / exchange / deposit / withdrawal)'],['asset_code','Asset Code (* or specific)'],['kyc_level_required','KYC Level (0-3)'],['daily_limit','Daily Limit (USD)'],['monthly_limit','Monthly Limit (USD)'],['per_transaction_limit','Per-Transaction Limit (USD)'],['reason','Reason']].map(([k,l]) => (
                  <div key={k}><label className="text-xs text-muted mb-1 block">{l}</label>
                    <input value={(ruleForm as Record<string,unknown>)[k] as string} onChange={e => setRuleForm(f => ({ ...f, [k]: e.target.value }))} className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm" /></div>
                ))}
              </div>
              <div className="flex gap-6">
                {[['allowed','Allow Transactions'],['manual_review_required','Manual Review Required']].map(([k,l]) => (
                  <label key={k} className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={(ruleForm as unknown as Record<string,boolean>)[k]} onChange={e => setRuleForm(f => ({ ...f, [k]: e.target.checked }))} />{l}
                  </label>
                ))}
              </div>
              <div className="flex gap-2">
                <button onClick={() => createRule.mutate()} disabled={createRule.isPending} className="px-4 py-2 bg-gold text-ink text-sm rounded-lg font-medium">{createRule.isPending ? 'Saving…' : 'Save Rule'}</button>
                <button onClick={() => setShowCreate(false)} className="px-4 py-2 border border-paper2 text-sm rounded-lg">Cancel</button>
              </div>
            </div>
          )}

          {rulesQ.isLoading ? <div className="animate-pulse h-40 bg-paper2 rounded-xl" /> : (
            <div className="bg-white rounded-xl border border-paper2 overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="bg-paper border-b border-paper2">
                  <tr>{['Country','Customer','Product','Asset','Allowed','KYC Lvl','Daily Limit','Tx Limit','Manual Review','Reason'].map(h => (
                    <th key={h} className="px-3 py-3 text-left text-xs font-medium text-muted uppercase whitespace-nowrap">{h}</th>
                  ))}</tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {rules.map(r => (
                    <tr key={r.id} className="hover:bg-paper/50">
                      <td className="px-3 py-2 font-mono font-bold text-sm">{r.country_code}</td>
                      <td className="px-3 py-2 text-xs text-muted">{r.customer_type}</td>
                      <td className="px-3 py-2 text-xs text-muted">{r.product}</td>
                      <td className="px-3 py-2 font-mono text-xs">{r.asset_code}</td>
                      <td className="px-3 py-2">
                        <button onClick={() => toggleRule.mutate({ id: r.id, allowed: !r.allowed })}
                          className={`px-2 py-1 rounded text-xs font-semibold ${r.allowed ? 'bg-emerald-100 text-emerald-700 hover:bg-emerald-200' : 'bg-red-100 text-red-700 hover:bg-red-200'}`}>
                          {r.allowed ? 'Allowed' : 'Blocked'}
                        </button>
                      </td>
                      <td className="px-3 py-2 text-center text-xs">{r.kyc_level_required}</td>
                      <td className="px-3 py-2 font-mono text-xs">{r.daily_limit ?? '—'}</td>
                      <td className="px-3 py-2 font-mono text-xs">{r.per_transaction_limit ?? '—'}</td>
                      <td className="px-3 py-2 text-center">{r.manual_review_required ? '✓' : '—'}</td>
                      <td className="px-3 py-2 text-xs text-muted max-w-[160px] truncate">{r.reason ?? '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
              {rules.length === 0 && <p className="text-center text-muted py-10 text-sm">No jurisdiction rules</p>}
            </div>
          )}
        </div>
      )}

      {tab === 'cases' && (
        <div className="space-y-4">
          {casesQ.isLoading ? <div className="animate-pulse h-64 bg-paper2 rounded-xl" /> : (
            <div className="bg-white rounded-xl border border-paper2 overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="bg-paper border-b border-paper2">
                  <tr>{['UUID','User','Reason','Severity','Status','Reviewer','Created','Actions'].map(h => (
                    <th key={h} className="px-4 py-3 text-left text-xs font-medium text-muted uppercase whitespace-nowrap">{h}</th>
                  ))}</tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {cases.map(c => (
                    <tr key={c.id} className="hover:bg-paper/50">
                      <td className="px-4 py-3 font-mono text-xs text-muted">{c.uuid.slice(0,8)}…</td>
                      <td className="px-4 py-3 text-xs">{c.user_id}</td>
                      <td className="px-4 py-3 text-xs max-w-[200px] truncate">{c.reason}</td>
                      <td className="px-4 py-3"><span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${SEVERITY_COLOR[c.severity] ?? ''}`}>{c.severity}</span></td>
                      <td className="px-4 py-3"><span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${CASE_STATUS_COLOR[c.status] ?? ''}`}>{c.status}</span></td>
                      <td className="px-4 py-3 text-xs text-muted">{c.reviewer ?? '—'}</td>
                      <td className="px-4 py-3 text-xs text-muted whitespace-nowrap">{new Date(c.created_at).toLocaleDateString()}</td>
                      <td className="px-4 py-3">
                        <button onClick={() => { setSelectedCase(c); setCaseUpdate({ status: c.status, notes: c.notes ?? '' }) }} className="text-xs px-2 py-1 border border-paper2 rounded hover:bg-paper">Update</button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
              {cases.length === 0 && <p className="text-center text-muted py-10 text-sm">No risk cases</p>}
            </div>
          )}

          {selectedCase && (
            <div className="fixed inset-0 bg-black/40 z-50 flex items-center justify-center p-4" onClick={() => setSelectedCase(null)}>
              <div className="bg-white rounded-xl shadow-2xl p-6 max-w-md w-full space-y-4" onClick={e => e.stopPropagation()}>
                <h2 className="font-bold text-ink">Update Risk Case</h2>
                <p className="text-sm text-muted">{selectedCase.reason}</p>
                <div><label className="text-xs text-muted mb-1 block">Status</label>
                  <select value={caseUpdate.status} onChange={e => setCaseUpdate(f => ({ ...f, status: e.target.value }))} className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm">
                    {['open','investigating','customer_contacted','escalated','cleared','rejected'].map(s => <option key={s} value={s}>{s}</option>)}
                  </select></div>
                <div><label className="text-xs text-muted mb-1 block">Notes</label>
                  <textarea value={caseUpdate.notes} onChange={e => setCaseUpdate(f => ({ ...f, notes: e.target.value }))} rows={3} className="w-full border border-paper2 rounded-lg px-3 py-2 text-sm resize-none" /></div>
                <div className="flex gap-2">
                  <button onClick={() => updateCase.mutate({ id: selectedCase.id })} disabled={updateCase.isPending} className="flex-1 py-2 bg-ink text-white rounded-lg text-sm font-medium">{updateCase.isPending ? 'Saving…' : 'Save'}</button>
                  <button onClick={() => setSelectedCase(null)} className="px-4 py-2 border border-paper2 rounded-lg text-sm">Cancel</button>
                </div>
              </div>
            </div>
          )}
        </div>
      )}

      {tab === 'screening' && (
        <div className="space-y-4">
          <div className="flex gap-2 items-end">
            <div><label className="text-xs text-muted mb-1 block">Screen User ID</label>
              <input value={screenUserId} onChange={e => setScreenUserId(e.target.value)} placeholder="User ID" className="border border-paper2 rounded-lg px-3 py-2 text-sm w-32" /></div>
            <button onClick={() => screenUser.mutate()} disabled={!screenUserId || screenUser.isPending} className="px-4 py-2 bg-ink text-white text-sm rounded-lg hover:bg-ink/90">
              {screenUser.isPending ? 'Screening…' : 'Run Sanctions Check'}
            </button>
          </div>

          {screeningQ.isLoading ? <div className="animate-pulse h-40 bg-paper2 rounded-xl" /> : (
            <div className="bg-white rounded-xl border border-paper2 overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="bg-paper border-b border-paper2">
                  <tr>{['Subject','Check Type','Provider','Result','Risk Score','Notes','Screened At'].map(h => (
                    <th key={h} className="px-4 py-3 text-left text-xs font-medium text-muted uppercase whitespace-nowrap">{h}</th>
                  ))}</tr>
                </thead>
                <tbody className="divide-y divide-paper2">
                  {screening.map(s => (
                    <tr key={s.id} className="hover:bg-paper/50">
                      <td className="px-4 py-3 text-xs font-mono">{s.subject_type}:{s.subject_id}</td>
                      <td className="px-4 py-3 text-xs font-mono">{s.check_type}</td>
                      <td className="px-4 py-3 text-xs text-muted">{s.provider}</td>
                      <td className="px-4 py-3">
                        <span className={`px-2 py-0.5 rounded-full text-[11px] font-medium ${s.result === 'clear' ? 'bg-emerald-100 text-emerald-700' : s.result === 'match' ? 'bg-red-100 text-red-700' : s.result === 'review' ? 'bg-yellow-50 text-yellow-700' : 'bg-gray-100 text-gray-500'}`}>{s.result}</span>
                      </td>
                      <td className="px-4 py-3 font-mono text-xs">{s.risk_score ?? '—'}</td>
                      <td className="px-4 py-3 text-xs text-muted max-w-[160px] truncate">{s.notes ?? '—'}</td>
                      <td className="px-4 py-3 text-xs text-muted whitespace-nowrap">{new Date(s.screened_at).toLocaleString()}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
              {screening.length === 0 && <p className="text-center text-muted py-10 text-sm">No screening results</p>}
            </div>
          )}
        </div>
      )}
    </div>
  )
}
