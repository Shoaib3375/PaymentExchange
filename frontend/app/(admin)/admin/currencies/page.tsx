'use client'
import { useState, useMemo } from 'react'
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { AdminCurrencyApi } from '@/lib/api/admin'
import { getStorageUrl, getCurrencyImageUrl } from '@/lib/utils'
import StatusStamp from '@/components/shared/StatusStamp'
import { TableRowSkeleton } from '@/components/shared/Skeleton'
import type { Currency } from '@/lib/types'

const EMPTY_CURRENCY = {
  id: 0,
  code: '', name: '', symbol: '', type: 'fiat', rate_to_base: '1.00000000', reserve: '1000.00000000',
  gateway: 'Manual', available_for_sell: true, available_for_buy: true,
  show_rate: true, auto_rate_update: false,
  percent_decrease_for_buy: '0.00', percent_increase_for_sell: '0.00',
  add_automatic_rate: '0.00', decimal_places: '2', wallet_id: '',
  min_buy: '10.00', max_buy: '5000.00', buy_fixed_charge: '0.00', buy_percent_charge: '0.00',
  min_sell: '10.00', max_sell: '5000.00', sell_fixed_charge: '0.00', sell_percent_charge: '0.00',
  instruction: '', status: 'active', image_path: '', wallet_fields: []
}

function ToggleButton({ active, labelOn = 'Yes', labelOff = 'No', onToggle, inactiveColor = 'bg-brick' }: any) {
  return (
    <div className="flex border border-paper2 rounded overflow-hidden text-xs font-semibold cursor-pointer select-none" onClick={onToggle}>
      <div className={`flex-1 flex items-center justify-center p-2.5 transition-colors ${active ? 'bg-emerald text-white' : 'bg-paper text-muted'}`}>
        {labelOn}
      </div>
      <div className={`flex-1 flex items-center justify-center p-2.5 transition-colors ${!active ? `${inactiveColor} text-white` : 'bg-paper text-muted'}`}>
        {labelOff}
      </div>
    </div>
  )
}

function CurrencyForm({ editId, initialData, onBack, onSaved }: { editId: string | null, initialData: any, onBack: () => void, onSaved: () => void }) {
  const [form, setForm] = useState({
    ...initialData,
    wallet_fields: Array.isArray(initialData.wallet_fields) ? initialData.wallet_fields : []
  })
  const [imageFile, setImageFile] = useState<File | null>(null)

  const save = useMutation({
    mutationFn: () => {
      const fd = new FormData()
      Object.entries(form).forEach(([k, v]: [string, any]) => {
        if (v !== null && v !== undefined) fd.append(k, Array.isArray(v) ? JSON.stringify(v) : (typeof v === 'boolean' ? (v ? '1' : '0') : String(v)))
      })
      if (imageFile) fd.append('image', imageFile)

      return editId ? AdminCurrencyApi.update(editId, fd) : AdminCurrencyApi.create(fd)
    },
    onSuccess: () => { toast.success(editId ? 'Currency updated' : 'Currency created'); onSaved() },
    onError: (e: any) => {
        const msg = e.response?.data?.message || 'Save failed';
        toast.error(msg);
    }
  })

  const baseRate = parseFloat(form.rate_to_base) || 0
  const decBuy = parseFloat(form.percent_decrease_for_buy) || 0
  const incSell = parseFloat(form.percent_increase_for_sell) || 0
  const buyAt = Math.max(0, baseRate - (baseRate * decBuy / 100))
  const sellAt = baseRate + (baseRate * incSell / 100)

  return (
    <div className="bg-paper min-h-[calc(100vh-80px)] -mx-4 sm:-mx-8 -my-6 p-4 sm:p-8">
      <div className="flex items-center justify-between mb-6 bg-white p-4 rounded-lg border border-paper2 shadow-sm">
         <h1 className="font-display text-xl font-semibold tracking-tight">{editId ? 'Edit Currency' : 'Add Currency'}</h1>
         <button onClick={onBack} className="flex items-center gap-1.5 border border-paper2 bg-white px-3 py-1.5 rounded text-sm hover:bg-paper transition-colors font-medium">
           <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M15 18l-6-6 6-6"/></svg> Back
         </button>
      </div>

      <div className="grid grid-cols-1 xl:grid-cols-4 gap-6">
        {/* Left Col - Image */}
        <div className="xl:col-span-1 border border-paper2 bg-white rounded-lg p-5">
            <label className="block text-xs font-semibold mb-2">Image</label>
            <div className="border border-dashed border-paper3 bg-paper rounded-lg p-2 text-center relative overflow-hidden aspect-square flex flex-col items-center justify-center">
                {imageFile ? (
                    <img src={URL.createObjectURL(imageFile)} alt="Preview" className="object-cover w-full h-full rounded" />
                ) : form.image_path ? (
                    <img src={getCurrencyImageUrl(form.id || 0)} alt="Currency Image" className="object-cover w-full h-full rounded" onError={(e) => { e.currentTarget.src = getStorageUrl(form.image_path); }} />
                ) : (
                   <span className="text-muted text-sm px-4">Click to select 400x400px image</span> 
                )}
                <input type="file" onChange={(e) => e.target.files && setImageFile(e.target.files[0])} className="absolute inset-0 opacity-0 cursor-pointer" accept="image/*" />
            </div>
            <p className="text-[11px] text-muted mt-2">Supported files: .png, .jpg, .jpeg.</p>
        </div>

        {/* Right Col - Core Fields */}
        <div className="xl:col-span-3 border border-paper2 bg-white rounded-lg p-5 grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <label className="block text-xs font-semibold mb-1">Currency Name <span className="text-brick">*</span></label>
                <input type="text" value={form.name} onChange={e => setForm({...form, name: e.target.value})} className="w-full border border-paper2 rounded px-3 py-2 text-sm outline-none focus:border-gold" />
            </div>
            <div>
                <label className="block text-xs font-semibold mb-1">Currency Code <span className="text-brick">*</span></label>
                <input type="text" value={form.code} onChange={e => setForm({...form, code: e.target.value.toUpperCase()})} className="w-full border border-paper2 rounded px-3 py-2 text-sm font-mono outline-none focus:border-gold uppercase" />
            </div>
            
            <div>
                <label className="block text-xs font-semibold mb-1">Currency Symbol <span className="text-brick">*</span></label>
                <input type="text" value={form.symbol} onChange={e => setForm({...form, symbol: e.target.value})} className="w-full border border-paper2 rounded px-3 py-2 text-sm outline-none focus:border-gold" placeholder="e.g. $, €, ₿" />
            </div>
            
            <div>
                <label className="block text-xs font-semibold mb-1">Currency Type <span className="text-brick">*</span></label>
                <select value={form.type || 'fiat'} onChange={e => setForm({...form, type: e.target.value})} className="w-full border border-paper2 rounded px-3 py-2 text-sm outline-none focus:border-gold bg-white">
                    <option value="fiat">Fiat</option>
                    <option value="crypto">Crypto</option>
                    <option value="stablecoin">Stablecoin</option>
                </select>
            </div>
            <div className="md:col-span-2 grid grid-cols-1 md:grid-cols-2 gap-4">
               <div>
                   <div className="flex justify-between items-center mb-1">
                      <label className="block text-xs font-semibold">Conversion Rate <span className="text-brick">*</span></label>
                      <span className="text-[10px] font-bold text-sky-500">1 {form.code || 'CODE'} to BASE</span>
                   </div>
                   <div className="flex bg-white border border-paper2 rounded overflow-hidden focus-within:border-gold">
                      <span className="px-3 py-2 bg-paper text-sm text-muted font-medium border-r border-paper2">1 {form.code || 'CODE'} =</span>
                      <input type="text" value={form.rate_to_base} onChange={e => setForm({...form, rate_to_base: e.target.value})} className="flex-1 px-3 py-2 text-sm font-mono outline-none" />
                   </div>
               </div>
               <div>
                   <label className="block text-xs font-semibold mb-1">Reserve <span className="text-brick">*</span></label>
                   <div className="flex bg-white border border-paper2 rounded overflow-hidden focus-within:border-gold">
                      <input type="text" value={form.reserve} onChange={e => setForm({...form, reserve: e.target.value})} className="flex-1 px-3 py-2 text-sm font-mono outline-none" />
                      <span className="px-3 py-2 bg-paper text-sm text-muted font-medium border-l border-paper2">{form.code || 'CODE'}</span>
                   </div>
               </div>
            </div>

            <div>
                <label className="block text-xs font-semibold mb-1">Percent Decrease For Buy <span className="text-brick">*</span></label>
                <div className="flex bg-white border border-paper2 rounded overflow-hidden focus-within:border-gold">
                    <input type="text" value={form.percent_decrease_for_buy} onChange={e => setForm({...form, percent_decrease_for_buy: e.target.value})} className="flex-1 px-3 py-2 text-sm font-mono outline-none" />
                    <span className="px-3 py-2 bg-paper text-sm text-muted font-medium border-l border-paper2">%</span>
                </div>
            </div>
            <div>
                <label className="block text-xs font-semibold mb-1">Buy At (Computed)</label>
                <div className="flex bg-paper border border-paper2 rounded overflow-hidden opacity-80">
                    <input type="text" value={buyAt.toFixed(4)} disabled className="flex-1 px-3 py-2 text-sm font-mono outline-none bg-transparent" />
                    <span className="px-3 py-2 bg-paper border-l border-paper2 text-xs font-mono font-medium">BASE</span>
                </div>
            </div>

            <div>
                <label className="block text-xs font-semibold mb-1">Percent Increase For Sell <span className="text-brick">*</span></label>
                <div className="flex bg-white border border-paper2 rounded overflow-hidden focus-within:border-gold">
                    <input type="text" value={form.percent_increase_for_sell} onChange={e => setForm({...form, percent_increase_for_sell: e.target.value})} className="flex-1 px-3 py-2 text-sm font-mono outline-none" />
                    <span className="px-3 py-2 bg-paper text-sm text-muted font-medium border-l border-paper2">%</span>
                </div>
            </div>
            <div>
                <label className="block text-xs font-semibold mb-1">Sell At (Computed)</label>
                <div className="flex bg-paper border border-paper2 rounded overflow-hidden opacity-80">
                    <input type="text" value={sellAt.toFixed(4)} disabled className="flex-1 px-3 py-2 text-sm font-mono outline-none bg-transparent" />
                    <span className="px-3 py-2 bg-paper border-l border-paper2 text-xs font-mono font-medium">BASE</span>
                </div>
            </div>
            
            <div className="md:col-span-2 grid grid-cols-1 md:grid-cols-4 gap-4 mt-2">
                <div>
                   <label className="block text-xs font-semibold mb-1">Payment Gateway</label>
                   <select value={form.gateway || 'Manual'} onChange={e => setForm({...form, gateway: e.target.value})} className="w-full border border-paper2 rounded px-3 py-2 text-sm outline-none bg-white focus:border-gold">
                       <option value="Manual">Manual</option>
                       <option value="Automatic">Automatic</option>
                   </select>
                </div>
                <div>
                   <label className="block text-xs font-semibold mb-1">Decimal Points</label>
                   <input type="number" value={form.decimal_places} onChange={e => setForm({...form, decimal_places: e.target.value})} className="w-full border border-paper2 rounded px-3 py-2 text-sm outline-none focus:border-gold" />
                </div>
                <div className="md:col-span-2">
                   <label className="block text-xs font-semibold mb-1">Wallet ID / Gateway Email</label>
                   <input type="text" value={form.wallet_id} onChange={e => setForm({...form, wallet_id: e.target.value})} className="w-full border border-paper2 rounded px-3 py-2 text-sm outline-none focus:border-gold" placeholder="e.g. your_email@example.com" />
                </div>
            </div>

            <div className="md:col-span-2 grid grid-cols-2 md:grid-cols-4 gap-4 mt-2">
               <div>
                  <label className="block text-[11px] font-bold uppercase text-muted mb-1">Avail. for Sell</label>
                  <ToggleButton active={form.available_for_sell} onToggle={() => setForm({...form, available_for_sell: !form.available_for_sell})} />
               </div>
               <div>
                  <label className="block text-[11px] font-bold uppercase text-muted mb-1">Avail. for Buy</label>
                  <ToggleButton active={form.available_for_buy} onToggle={() => setForm({...form, available_for_buy: !form.available_for_buy})} />
               </div>
               <div>
                  <label className="block text-[11px] font-bold uppercase text-muted mb-1">Rate Show</label>
                  <ToggleButton active={form.show_rate} onToggle={() => setForm({...form, show_rate: !form.show_rate})} />
               </div>
               <div>
                  <label className="block text-[11px] font-bold uppercase text-muted mb-1">Auto Rate Upd.</label>
                  <ToggleButton active={form.auto_rate_update} inactiveColor="bg-brick" onToggle={() => setForm({...form, auto_rate_update: !form.auto_rate_update})} />
               </div>
            </div>
        </div>
      </div>

      <div className="grid grid-cols-1 md:grid-cols-2 gap-6 mt-6">
         {/* Limit & Charge for Sale */}
         <div className="border border-sky-200 bg-white rounded-lg overflow-hidden shadow-sm">
             <div className="bg-sky-400 text-white font-semibold text-sm px-4 py-2.5">Limit & Charge for Sale</div>
             <div className="p-5 grid grid-cols-2 gap-4">
                <div>
                   <label className="block text-xs font-semibold mb-1">Minimum Amount <span className="text-brick">*</span></label>
                   <div className="flex bg-white border border-paper2 rounded overflow-hidden focus-within:border-sky-400">
                      <input type="text" value={form.min_sell} onChange={e => setForm({...form, min_sell: e.target.value})} className="flex-1 px-3 py-2 text-sm font-mono outline-none" />
                      <span className="px-3 py-2 bg-paper text-sm text-muted font-medium border-l border-paper2">{form.code || 'CODE'}</span>
                   </div>
                </div>
                <div>
                   <label className="block text-xs font-semibold mb-1">Maximum Amount <span className="text-brick">*</span></label>
                   <div className="flex bg-white border border-paper2 rounded overflow-hidden focus-within:border-sky-400">
                      <input type="text" value={form.max_sell} onChange={e => setForm({...form, max_sell: e.target.value})} className="flex-1 px-3 py-2 text-sm font-mono outline-none" />
                      <span className="px-3 py-2 bg-paper text-sm text-muted font-medium border-l border-paper2">{form.code || 'CODE'}</span>
                   </div>
                </div>
                <div>
                   <label className="block text-xs font-semibold mb-1">Fixed Charge <span className="text-brick">*</span></label>
                   <div className="flex bg-white border border-paper2 rounded overflow-hidden focus-within:border-sky-400">
                      <input type="text" value={form.sell_fixed_charge} onChange={e => setForm({...form, sell_fixed_charge: e.target.value})} className="flex-1 px-3 py-2 text-sm font-mono outline-none" />
                      <span className="px-3 py-2 bg-paper text-sm text-muted font-medium border-l border-paper2">{form.code || 'CODE'}</span>
                   </div>
                </div>
                <div>
                   <label className="block text-xs font-semibold mb-1">Percent Charge <span className="text-brick">*</span></label>
                   <div className="flex bg-white border border-paper2 rounded overflow-hidden focus-within:border-sky-400">
                      <input type="text" value={form.sell_percent_charge} onChange={e => setForm({...form, sell_percent_charge: e.target.value})} className="flex-1 px-3 py-2 text-sm font-mono outline-none" />
                      <span className="px-3 py-2 bg-paper text-sm text-muted font-medium border-l border-paper2">%</span>
                   </div>
                </div>
             </div>
         </div>

         {/* Limit & Charge to Buy */}
         <div className="border border-orange-200 bg-white rounded-lg overflow-hidden shadow-sm">
             <div className="bg-orange-400 text-white font-semibold text-sm px-4 py-2.5">Limit & Charge to Buy</div>
             <div className="p-5 grid grid-cols-2 gap-4">
                <div>
                   <label className="block text-xs font-semibold mb-1">Minimum Amount <span className="text-brick">*</span></label>
                   <div className="flex bg-white border border-paper2 rounded overflow-hidden focus-within:border-orange-400">
                      <input type="text" value={form.min_buy} onChange={e => setForm({...form, min_buy: e.target.value})} className="flex-1 px-3 py-2 text-sm font-mono outline-none" />
                      <span className="px-3 py-2 bg-paper text-sm text-muted font-medium border-l border-paper2">{form.code || 'CODE'}</span>
                   </div>
                </div>
                <div>
                   <label className="block text-xs font-semibold mb-1">Maximum Amount <span className="text-brick">*</span></label>
                   <div className="flex bg-white border border-paper2 rounded overflow-hidden focus-within:border-orange-400">
                      <input type="text" value={form.max_buy} onChange={e => setForm({...form, max_buy: e.target.value})} className="flex-1 px-3 py-2 text-sm font-mono outline-none" />
                      <span className="px-3 py-2 bg-paper text-sm text-muted font-medium border-l border-paper2">{form.code || 'CODE'}</span>
                   </div>
                </div>
                <div>
                   <label className="block text-xs font-semibold mb-1">Fixed Charge <span className="text-brick">*</span></label>
                   <div className="flex bg-white border border-paper2 rounded overflow-hidden focus-within:border-orange-400">
                      <input type="text" value={form.buy_fixed_charge} onChange={e => setForm({...form, buy_fixed_charge: e.target.value})} className="flex-1 px-3 py-2 text-sm font-mono outline-none" />
                      <span className="px-3 py-2 bg-paper text-sm text-muted font-medium border-l border-paper2">{form.code || 'CODE'}</span>
                   </div>
                </div>
                <div>
                   <label className="block text-xs font-semibold mb-1">Percent Charge <span className="text-brick">*</span></label>
                   <div className="flex bg-white border border-paper2 rounded overflow-hidden focus-within:border-orange-400">
                      <input type="text" value={form.buy_percent_charge} onChange={e => setForm({...form, buy_percent_charge: e.target.value})} className="flex-1 px-3 py-2 text-sm font-mono outline-none" />
                      <span className="px-3 py-2 bg-paper text-sm text-muted font-medium border-l border-paper2">%</span>
                   </div>
                </div>
             </div>
         </div>
      </div>

      <div className="mt-6 border border-paper2 bg-white rounded-lg overflow-hidden shadow-sm">
          <div className="bg-indigo-50 border-b border-paper2 text-indigo-900 font-semibold text-sm px-4 py-2.5 flex items-center gap-2">
             <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg> Instruction 
          </div>
          <div className="p-5">
             <textarea value={form.instruction || ''} onChange={e => setForm({...form, instruction: e.target.value})} className="w-full border border-paper2 rounded px-3 py-2 text-sm outline-none focus:border-gold min-h-[150px]" placeholder="Add instructions here..." />
          </div>
      </div>

      <div className="mt-6 border border-paper2 bg-white rounded-lg overflow-hidden shadow-sm">
          <div className="bg-emerald-50 border-b border-paper2 text-emerald-900 font-semibold text-sm px-4 py-2.5 flex items-center gap-2">
             <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M12 5v14M5 12h14"/></svg> Wallet Input Fields
          </div>
          <div className="p-5 space-y-4">
             {!Array.isArray(form.wallet_fields) || form.wallet_fields.length === 0 ? (
                <p className="text-sm text-muted mb-4">No wallet fields defined. Add fields to customize wallet input requirements.</p>
             ) : (
                form.wallet_fields.map((field: any, idx: number) => (
                   <div key={idx} className="grid grid-cols-4 gap-2 p-3 bg-paper2/30 rounded border border-paper2/50">
                      <div className="col-span-2">
                         <label className="block text-xs text-muted font-semibold mb-1">Label</label>
                         <input
                            type="text"
                            value={field.label}
                            onChange={(e) => {
                               const newFields = [...form.wallet_fields]
                               newFields[idx].label = e.target.value
                               // Auto-generate name from label if not set
                               if (!newFields[idx].name) {
                                  newFields[idx].name = e.target.value.toLowerCase().replace(/\s+/g, '_')
                               }
                               setForm({...form, wallet_fields: newFields})
                            }}
                            className="w-full border border-paper2 rounded px-2 py-1.5 text-sm outline-none focus:border-gold"
                            placeholder="e.g., Email Address"
                         />
                      </div>
                      <div>
                         <label className="block text-xs text-muted font-semibold mb-1">Type</label>
                         <select
                            value={field.type || 'text'}
                            onChange={(e) => {
                               const newFields = [...form.wallet_fields]
                               newFields[idx].type = e.target.value
                               setForm({...form, wallet_fields: newFields})
                            }}
                            className="w-full border border-paper2 rounded px-2 py-1.5 text-sm outline-none focus:border-gold bg-white"
                         >
                            <option value="text">Text</option>
                            <option value="email">Email</option>
                            <option value="tel">Phone</option>
                            <option value="number">Number</option>
                         </select>
                      </div>
                      <div className="flex flex-col justify-end gap-1">
                         <label className="flex items-center gap-2 cursor-pointer text-sm">
                            <input
                               type="checkbox"
                               checked={field.required || false}
                               onChange={(e) => {
                                  const newFields = [...form.wallet_fields]
                                  newFields[idx].required = e.target.checked
                                  setForm({...form, wallet_fields: newFields})
                               }}
                               className="w-4 h-4 cursor-pointer"
                            />
                            <span className="text-xs text-muted font-semibold">Required</span>
                         </label>
                         <button
                            onClick={() => {
                               const newFields = form.wallet_fields.filter((_: any, i: number) => i !== idx)
                               setForm({...form, wallet_fields: newFields})
                            }}
                            className="text-xs font-medium text-brick hover:bg-brick/10 px-2 py-1 rounded"
                         >
                            Remove
                         </button>
                      </div>
                   </div>
                ))
             )}
             <button
                onClick={() => {
                   const newFields = [...(form.wallet_fields || []), {name: '', label: '', type: 'text', required: true, placeholder: ''}]
                   setForm({...form, wallet_fields: newFields})
                }}
                className="w-full text-sm font-medium text-emerald border border-emerald/30 px-4 py-2 rounded hover:bg-emerald/5 transition-colors"
             >
                + Add Field
             </button>
          </div>
      </div>

      <div className="mt-6 flex justify-end gap-3 pb-8">
          <button onClick={onBack} className="bg-white border border-paper2 text-sm font-medium px-6 py-2.5 rounded-md hover:bg-paper transition-colors shadow-sm">Cancel</button>
          <button onClick={() => save.mutate()} disabled={save.isPending} className="bg-ink text-white text-sm font-medium px-8 py-2.5 rounded-md hover:bg-ink2 transition-colors disabled:opacity-70 shadow-sm flex items-center gap-2">
             {save.isPending ? (
                <svg className="animate-spin h-4 w-4 text-white" viewBox="0 0 24 24"><circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" fill="none"></circle><path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path></svg>
             ) : (
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M19 21H5a2 2 0 01-2-2V5a2 2 0 012-2h11l5 5v11a2 2 0 01-2 2z"/><path d="M17 21v-8H7v8M7 3v5h8"/></svg>
             )}
             {save.isPending ? 'Saving...' : 'Save Changes'}
          </button>
      </div>
    </div>
  )
}

export default function AdminCurrenciesPage() {
  const qc = useQueryClient()
  const { data, isLoading } = useQuery({
    queryKey: ['admin-currencies'],
    queryFn: () => AdminCurrencyApi.list().then((r) => r.data.data ?? r.data),
  })

  const [editId, setEditId] = useState<string | null>(null)
  const [showForm, setShowForm] = useState(false)
  const [initialData, setInitialData] = useState<any>(EMPTY_CURRENCY)

  // ── Filter / search / sort / pagination ────────────────────────────────────
  const [search, setSearch]             = useState('')
  const [typeFilter, setTypeFilter]     = useState<'all' | 'fiat' | 'crypto' | 'stablecoin'>('all')
  const [statusFilter, setStatusFilter] = useState<'all' | 'active' | 'disabled'>('all')
  const [gatewayFilter, setGatewayFilter] = useState('')
  const [sourceFilter, setSourceFilter]   = useState<'all' | 'classic' | 'live'>('all')
  const [providerFilter, setProviderFilter] = useState<'all' | 'simpleswap' | 'changenow' | 'classic'>('all')
  const [sortKey, setSortKey]           = useState<'code' | 'rate_to_base' | 'reserve' | 'buy_at' | 'sell_at' | 'status' | 'type'>('code')
  const [sortDir, setSortDir]           = useState<'asc' | 'desc'>('asc')
  const [page, setPage]                 = useState(1)
  const PAGE_SIZE = 20

  const currencies: Currency[] = Array.isArray(data) ? data : []

  // Helper: detect provider from instruction field
  const getProvider = (c: Currency): 'simpleswap' | 'changenow' | 'classic' => {
    const instr = ((c as any).instruction ?? '').toLowerCase()
    if (instr.includes('simpleswap')) return 'simpleswap'
    if (instr.includes('changenow')) return 'changenow'
    return 'classic'
  }

  const processed = useMemo(() => {
    let list = currencies

    const q = search.trim().toLowerCase()
    if (q) list = list.filter(c => c.code.toLowerCase().includes(q) || c.name.toLowerCase().includes(q) || (c.symbol ?? '').toLowerCase().includes(q))
    if (typeFilter !== 'all')  list = list.filter(c => c.type === typeFilter)
    if (statusFilter !== 'all') list = list.filter(c => c.status === statusFilter)
    if (gatewayFilter) list = list.filter(c => (c as any).gateway === gatewayFilter)
    if (sourceFilter !== 'all') list = list.filter(c => ((c as any).source ?? 'classic') === sourceFilter)
    if (providerFilter !== 'all') list = list.filter(c => getProvider(c) === providerFilter)

    list = [...list].sort((a, b) => {
      const bA = parseFloat(String(a.rate_to_base)) || 0
      const bB = parseFloat(String(b.rate_to_base)) || 0
      const dA = parseFloat(String(a.percent_decrease_for_buy)) || 0
      const dB = parseFloat(String(b.percent_decrease_for_buy)) || 0
      const iA = parseFloat(String(a.percent_increase_for_sell)) || 0
      const iB = parseFloat(String(b.percent_increase_for_sell)) || 0
      let av: number | string = 0, bv: number | string = 0
      switch (sortKey) {
        case 'code':         av = a.code;                         bv = b.code;                     break
        case 'type':         av = a.type;                         bv = b.type;                     break
        case 'rate_to_base': av = bA;                             bv = bB;                         break
        case 'reserve':      av = parseFloat(String(a.reserve)) || 0; bv = parseFloat(String(b.reserve)) || 0; break
        case 'buy_at':       av = Math.max(0, bA - bA * dA / 100); bv = Math.max(0, bB - bB * dB / 100); break
        case 'sell_at':      av = bA + bA * iA / 100;            bv = bB + bB * iB / 100;         break
        case 'status':       av = a.status;                       bv = b.status;                   break
      }
      if (typeof av === 'string' && typeof bv === 'string')
        return sortDir === 'asc' ? av.localeCompare(bv) : bv.localeCompare(av)
      return sortDir === 'asc' ? (av as number) - (bv as number) : (bv as number) - (av as number)
    })
    return list
  }, [currencies, search, typeFilter, statusFilter, gatewayFilter, sourceFilter, providerFilter, sortKey, sortDir])

  const totalPages = Math.max(1, Math.ceil(processed.length / PAGE_SIZE))
  const paginated  = processed.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE)
  const setF = (fn: () => void) => { fn(); setPage(1) }

  const handleSort = (k: typeof sortKey) => {
    if (k === sortKey) setSortDir(d => d === 'asc' ? 'desc' : 'asc')
    else { setSortKey(k); setSortDir('asc') }
    setPage(1)
  }

  const SortIcon = ({ k }: { k: typeof sortKey }) => (
    <span className="ml-0.5 inline-flex flex-col text-[8px] leading-[10px] align-middle opacity-40">
      <span className={sortKey === k && sortDir === 'asc'  ? '!opacity-100 text-gold' : ''}>▲</span>
      <span className={sortKey === k && sortDir === 'desc' ? '!opacity-100 text-gold' : ''}>▼</span>
    </span>
  )

  const toggleStatus = useMutation({
    mutationFn: (c: Currency) => AdminCurrencyApi.update(String(c.id), { ...c, status: c.status === 'active' ? 'disabled' : 'active' }),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-currencies'] }); toast.success('Status updated') },
    onError: () => toast.error('Update failed'),
  })

  const destroy = useMutation({
    mutationFn: (id: string) => AdminCurrencyApi.destroy(id),
    onSuccess: () => { qc.invalidateQueries({ queryKey: ['admin-currencies'] }); toast.success('Currency deleted') },
    onError: (error: any) => toast.error(error?.response?.data?.message || 'Failed to delete'),
  })

  const openAdd = () => { setInitialData({ ...EMPTY_CURRENCY }); setEditId(null); setShowForm(true) }

  const openEdit = (c: Currency) => {
    let wf = c.wallet_fields
    if (typeof wf === 'string') { try { wf = JSON.parse(wf) } catch { wf = [] } }
    if (!Array.isArray(wf)) wf = []
    setInitialData({ ...EMPTY_CURRENCY, ...c, rate_to_base: String(c.rate_to_base), reserve: String(c.reserve), min_buy: String(c.min_buy), max_buy: String(c.max_buy), buy_fixed_charge: String(c.buy_fixed_charge), buy_percent_charge: String(c.buy_percent_charge), min_sell: String(c.min_sell), max_sell: String(c.max_sell), sell_fixed_charge: String(c.sell_fixed_charge), sell_percent_charge: String(c.sell_percent_charge), percent_decrease_for_buy: String(c.percent_decrease_for_buy), percent_increase_for_sell: String(c.percent_increase_for_sell), decimal_places: String(c.decimal_places), wallet_fields: wf })
    setEditId(String(c.id))
    setShowForm(true)
  }

  if (showForm) {
    return <CurrencyForm editId={editId} initialData={initialData} onBack={() => setShowForm(false)} onSaved={() => { setShowForm(false); qc.invalidateQueries({ queryKey: ['admin-currencies'] }) }} />
  }

  return (
    <>
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="font-display text-2xl font-semibold tracking-tight">Currencies</h1>
          <p className="text-sm text-muted mt-0.5">
            Rates, reserves, limits, and fees per currency.
            {processed.length !== currencies.length && <span className="ml-2 text-gold font-medium">{processed.length} of {currencies.length} shown</span>}
          </p>
        </div>
        <button onClick={openAdd} className="flex items-center gap-1.5 bg-ink text-white text-sm font-medium px-4 py-2.5 rounded-md hover:bg-ink2 transition-colors self-start">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M12 5v14M5 12h14"/></svg>
          Add Currency
        </button>
      </div>

      {/* Search + Filters */}
      <div className="bg-white border border-paper2 rounded-lg p-4 mt-4 flex flex-wrap gap-3 items-end shadow-sm">
        {/* Search */}
        <div className="flex-1 min-w-[180px]">
          <label className="text-xs font-semibold text-muted mb-1 block">Search</label>
          <div className="flex items-center gap-2 border border-paper2 rounded-md px-3 h-9 focus-within:border-gold">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#5B6B70" strokeWidth="1.8"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/></svg>
            <input type="text" placeholder="Code, name, symbol…" value={search} onChange={e => setF(() => setSearch(e.target.value))} className="bg-transparent outline-none text-sm w-full placeholder:text-muted" />
            {search && <button onClick={() => setF(() => setSearch(''))} className="text-muted hover:text-ink text-lg leading-none">×</button>}
          </div>
        </div>

        {/* Type */}
        <div>
          <label className="text-xs font-semibold text-muted mb-1 block">Type</label>
          <select value={typeFilter} onChange={e => setF(() => setTypeFilter(e.target.value as typeof typeFilter))} className="border border-paper2 rounded-md px-3 h-9 text-sm bg-white focus:border-gold outline-none">
            <option value="all">All types</option>
            <option value="fiat">Fiat</option>
            <option value="crypto">Crypto</option>
            <option value="stablecoin">Stablecoin</option>
          </select>
        </div>

        {/* Status */}
        <div>
          <label className="text-xs font-semibold text-muted mb-1 block">Status</label>
          <select value={statusFilter} onChange={e => setF(() => setStatusFilter(e.target.value as typeof statusFilter))} className="border border-paper2 rounded-md px-3 h-9 text-sm bg-white focus:border-gold outline-none">
            <option value="all">All statuses</option>
            <option value="active">Active</option>
            <option value="disabled">Disabled</option>
          </select>
        </div>

        {/* Gateway */}
        <div>
          <label className="text-xs font-semibold text-muted mb-1 block">Gateway</label>
          <select value={gatewayFilter} onChange={e => setF(() => setGatewayFilter(e.target.value))} className="border border-paper2 rounded-md px-3 h-9 text-sm bg-white focus:border-gold outline-none">
            <option value="">All gateways</option>
            {Array.from(new Set(currencies.map(c => (c as any).gateway).filter(Boolean))).sort().map(gw => (
              <option key={gw} value={gw}>{gw}</option>
            ))}
          </select>
        </div>

        {/* Source */}
        <div>
          <label className="text-xs font-semibold text-muted mb-1 block">System</label>
          <select value={sourceFilter} onChange={e => setF(() => setSourceFilter(e.target.value as typeof sourceFilter))} className="border border-paper2 rounded-md px-3 h-9 text-sm bg-white focus:border-gold outline-none">
            <option value="all">All systems</option>
            <option value="classic">Classic (manual)</option>
            <option value="live">Live (all providers)</option>
          </select>
        </div>

        {/* Provider — only meaningful for live currencies */}
        <div>
          <label className="text-xs font-semibold text-muted mb-1 block">Provider</label>
          <select value={providerFilter} onChange={e => setF(() => setProviderFilter(e.target.value as typeof providerFilter))} className="border border-paper2 rounded-md px-3 h-9 text-sm bg-white focus:border-gold outline-none">
            <option value="all">All providers</option>
            <option value="simpleswap">SimpleSwap</option>
            <option value="changenow">ChangeNOW</option>
            <option value="classic">Classic only</option>
          </select>
        </div>

        {(search || typeFilter !== 'all' || statusFilter !== 'all' || gatewayFilter || sourceFilter !== 'all' || providerFilter !== 'all') && (
          <button onClick={() => { setSearch(''); setTypeFilter('all'); setStatusFilter('all'); setGatewayFilter(''); setSourceFilter('all'); setProviderFilter('all'); setPage(1) }} className="h-9 px-3 text-sm text-brick border border-brick/20 rounded-md hover:bg-brick/5">
            Clear filters
          </button>
        )}

        <div className="ml-auto text-xs text-muted self-end pb-0.5">{processed.length} result{processed.length !== 1 ? 's' : ''}</div>
      </div>

      {/* Table */}
      <div className="bg-white border border-paper2 rounded-lg overflow-hidden mt-4 shadow-sm">
        <div className="overflow-x-auto">
          <table className="w-full text-sm min-w-[920px]">
            <thead>
              <tr className="text-left text-muted text-xs uppercase tracking-wide border-b border-paper2 bg-paper/30">
                <th className="font-medium px-5 py-3 cursor-pointer hover:text-ink select-none whitespace-nowrap" onClick={() => handleSort('code')}>Currency <SortIcon k="code" /></th>
                <th className="font-medium px-5 py-3 cursor-pointer hover:text-ink select-none" onClick={() => handleSort('type')}>Type <SortIcon k="type" /></th>
                <th className="font-medium px-5 py-3 cursor-pointer hover:text-ink select-none whitespace-nowrap" onClick={() => handleSort('rate_to_base')}>Conversion Rate <SortIcon k="rate_to_base" /></th>
                <th className="font-medium px-5 py-3 cursor-pointer hover:text-ink select-none" onClick={() => handleSort('reserve')}>Reserve <SortIcon k="reserve" /></th>
                <th className="font-medium px-5 py-3 cursor-pointer hover:text-ink select-none whitespace-nowrap" onClick={() => handleSort('buy_at')}>Buy / Sell At <SortIcon k="buy_at" /></th>
                <th className="font-medium px-5 py-3">Gateway</th>
                <th className="font-medium px-5 py-3 cursor-pointer hover:text-ink select-none" onClick={() => handleSort('status')}>Status <SortIcon k="status" /></th>
                <th className="font-medium px-5 py-3 text-right">Actions</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-paper2">
              {isLoading
                ? Array.from({ length: 8 }).map((_, i) => <TableRowSkeleton key={i} cols={8} />)
                : paginated.length === 0
                  ? (
                    <tr>
                      <td colSpan={8} className="px-5 py-12 text-center text-sm text-muted">
                        {(search || typeFilter !== 'all' || statusFilter !== 'all' || gatewayFilter) ? 'No currencies match your filters.' : 'No currencies configured.'}
                      </td>
                    </tr>
                  )
                  : paginated.map((c) => {
                      const base  = parseFloat(String(c.rate_to_base)) || 0
                      const dec   = parseFloat(String(c.percent_decrease_for_buy)) || 0
                      const inc   = parseFloat(String(c.percent_increase_for_sell)) || 0
                      const cBuy  = Math.max(0, base - base * dec / 100)
                      const cSell = base + base * inc / 100
                      const tc    = c.type === 'crypto' ? 'bg-orange-100 text-orange-700' : c.type === 'stablecoin' ? 'bg-blue-100 text-blue-700' : 'bg-green-100 text-green-700'
                      const tl    = c.type === 'crypto' ? 'Crypto' : c.type === 'stablecoin' ? 'Stablecoin' : 'Fiat'
                      const src      = (c as any).source ?? 'classic'
                      const provider = getProvider(c)
                      const providerMeta = {
                        simpleswap: { label: 'SimpleSwap', cls: 'bg-emerald-50 text-emerald-700 border-emerald-200' },
                        changenow:  { label: 'ChangeNOW',  cls: 'bg-blue-50 text-blue-700 border-blue-200'         },
                        classic:    { label: null, cls: '' },
                      }[provider]

                      return (
                        <tr key={c.id} className="hover:bg-paper/50 transition-colors">
                          <td className="px-5 py-3">
                            <div className="flex items-center gap-3">
                              {c.image_path
                                ? <img src={getCurrencyImageUrl(c.id)} alt={c.code} className="w-8 h-8 rounded shrink-0 object-cover border border-paper2" onError={e => {
                                    const fallback = (c.image_path || '').startsWith('http') ? c.image_path! : getStorageUrl(c.image_path || '')
                                    e.currentTarget.src = fallback
                                  }} />
                                : <span className="w-8 h-8 rounded bg-paper2 flex items-center justify-center font-mono text-[9px] text-muted shrink-0 border border-paper3">{c.code}</span>
                              }
                              <div className="flex flex-col leading-tight">
                                <span className="font-semibold">{c.name}</span>
                                <span className="text-muted font-normal text-xs font-mono">{c.code}</span>
                              </div>
                            </div>
                          </td>
                          <td className="px-5 py-3">
                            <div className="flex flex-col gap-1">
                              <span className={`px-2.5 py-0.5 rounded text-xs font-medium w-fit ${tc}`}>{tl}</span>
                              <span className={`px-2 py-0.5 rounded-full text-[10px] font-mono w-fit flex items-center gap-1 ${src === 'live' ? 'bg-gold/10 text-gold border border-gold/20' : 'bg-ink/5 text-muted border border-paper2'}`}>
                                <span className={`w-1.5 h-1.5 rounded-full ${src === 'live' ? 'bg-gold' : 'bg-muted'}`} />
                                {src === 'live' ? 'System: live' : 'System: classic'}
                              </span>
                              {providerMeta.label && (
                                <span className={`px-2 py-0.5 rounded-full text-[10px] font-mono w-fit border ${providerMeta.cls}`}>
                                  {providerMeta.label}
                                </span>
                              )}
                            </div>
                          </td>
                          <td className="px-5 py-3 font-mono text-sm">1 {c.code} = <span className="font-semibold">{Number(c.rate_to_base).toLocaleString(undefined, { maximumFractionDigits: 8 })}</span></td>
                          <td className="px-5 py-3 font-mono text-sm">{Number(c.reserve).toLocaleString(undefined, { maximumFractionDigits: 2 })}</td>
                          <td className="px-5 py-3 font-mono text-xs">
                            <div className="flex items-center gap-1.5 mb-0.5"><span className="text-muted w-4">B:</span><span className="text-emerald font-semibold">{cBuy.toFixed(4)}</span></div>
                            <div className="flex items-center gap-1.5"><span className="text-muted w-4">S:</span><span className="text-brick font-semibold">{cSell.toFixed(4)}</span></div>
                          </td>
                          <td className="px-5 py-3"><span className="bg-paper border border-paper2 px-2 py-0.5 rounded text-xs text-muted font-medium">{(c as any).gateway || 'Manual'}</span></td>
                          <td className="px-5 py-3"><StatusStamp status={c.status === 'active' ? 'Active' : 'Disabled'} /></td>
                          <td className="px-5 py-3 text-right whitespace-nowrap">
                            <button onClick={() => openEdit(c)} className="text-xs font-medium text-ink hover:text-gold underline mr-3">Edit</button>
                            <button onClick={() => toggleStatus.mutate(c)} className={`text-xs font-medium ${c.status === 'active' ? 'text-brick' : 'text-emerald'} hover:underline mr-3`}>
                              {c.status === 'active' ? 'Disable' : 'Enable'}
                            </button>
                            <button onClick={() => { if (confirm(`Delete ${c.code}?`)) destroy.mutate(String(c.id)) }} className="text-xs font-medium text-brick hover:underline">Remove</button>
                          </td>
                        </tr>
                      )
                    })
              }
            </tbody>
          </table>
        </div>

        {/* Pagination */}
        {!isLoading && totalPages > 1 && (
          <div className="flex items-center justify-between px-5 py-3 border-t border-paper2 bg-paper/20">
            <p className="text-xs text-muted">
              Showing {((page - 1) * PAGE_SIZE) + 1}–{Math.min(page * PAGE_SIZE, processed.length)} of {processed.length}
            </p>
            <div className="flex items-center gap-1">
              <button onClick={() => setPage(1)} disabled={page === 1} className="px-2 py-1 text-xs rounded border border-paper2 hover:bg-paper disabled:opacity-40">«</button>
              <button onClick={() => setPage(p => Math.max(1, p - 1))} disabled={page === 1} className="px-2.5 py-1 text-xs rounded border border-paper2 hover:bg-paper disabled:opacity-40">‹</button>
              {Array.from({ length: totalPages }, (_, i) => i + 1)
                .filter(p => p === 1 || p === totalPages || Math.abs(p - page) <= 2)
                .reduce<(number | '…')[]>((acc, p, i, arr) => {
                  if (i > 0 && p - (arr[i - 1] as number) > 1) acc.push('…')
                  acc.push(p); return acc
                }, [])
                .map((p, i) =>
                  p === '…'
                    ? <span key={`e${i}`} className="px-1.5 py-1 text-xs text-muted">…</span>
                    : <button key={p} onClick={() => setPage(p as number)} className={`px-2.5 py-1 text-xs rounded border transition-colors ${page === p ? 'bg-ink text-white border-ink' : 'border-paper2 hover:bg-paper'}`}>{p}</button>
                )}
              <button onClick={() => setPage(p => Math.min(totalPages, p + 1))} disabled={page === totalPages} className="px-2.5 py-1 text-xs rounded border border-paper2 hover:bg-paper disabled:opacity-40">›</button>
              <button onClick={() => setPage(totalPages)} disabled={page === totalPages} className="px-2 py-1 text-xs rounded border border-paper2 hover:bg-paper disabled:opacity-40">»</button>
            </div>
          </div>
        )}
      </div>
    </>
  )
}
