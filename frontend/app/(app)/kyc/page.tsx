'use client'
import { useRef } from 'react'
import { useKycDocuments, useUploadKyc } from '@/lib/hooks'
import StatusStamp from '@/components/shared/StatusStamp'
import { CardSkeleton } from '@/components/shared/Skeleton'
import type { KycDocument } from '@/lib/types'

const DOC_TYPES = ['national_id', 'passport', 'driving_license', 'address_proof', 'selfie']

export default function KycPage() {
  const { data: docs, isLoading } = useKycDocuments()
  const upload = useUploadKyc()
  const fileRef = useRef<HTMLInputElement>(null)
  const typeRef = useRef<HTMLSelectElement>(null)

  const handleUpload = () => {
    const file = fileRef.current?.files?.[0]
    const type = typeRef.current?.value
    if (!file || !type) return
    const fd = new FormData()
    fd.append('document', file)
    fd.append('type', type)
    upload.mutate(fd)
  }

  return (
    <>
      <div>
        <h1 className="font-display text-2xl font-semibold tracking-tight">KYC Verification</h1>
        <p className="text-sm text-muted mt-0.5">Upload documents to verify your identity and unlock higher limits</p>
      </div>

      {/* Upload */}
      <div className="bg-white border border-paper2 rounded-lg p-6 max-w-lg">
        <h2 className="font-display font-semibold mb-4">Upload a document</h2>
        <div className="space-y-4">
          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">Document type</label>
            <select ref={typeRef} className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold bg-white">
              {DOC_TYPES.map((t) => <option key={t} value={t}>{t.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase())}</option>)}
            </select>
          </div>
          <div>
            <label className="text-xs text-muted uppercase tracking-wide block mb-1.5">File</label>
            <input ref={fileRef} type="file" accept="image/*,.pdf" className="w-full border border-paper2 rounded-md px-3 py-2.5 text-sm outline-none focus:border-gold" />
          </div>
          <button onClick={handleUpload} disabled={upload.isPending}
            className="w-full bg-ink text-white font-medium text-sm py-3 rounded-md hover:bg-ink2 transition-colors disabled:opacity-60">
            {upload.isPending ? 'Uploading…' : 'Upload document'}
          </button>
        </div>
      </div>

      {/* Existing docs */}
      <div>
        <h2 className="font-display font-semibold mb-4">Submitted documents</h2>
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
          {isLoading ? Array.from({ length: 3 }).map((_, i) => <CardSkeleton key={i} />) : (
            docs?.length === 0 ? <p className="text-sm text-muted">No documents submitted yet.</p> :
            docs?.map((d: KycDocument) => (
              <div key={d.id} className="bg-white border border-paper2 rounded-lg p-5">
                <div className="flex items-center justify-between mb-3">
                  <h3 className="font-display font-semibold text-sm">{d.type.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase())}</h3>
                  <StatusStamp status={d.status} />
                </div>
                <p className="text-xs text-muted">Submitted {new Date(d.submitted_at).toLocaleDateString()}</p>
                {d.rejection_reason && <p className="text-xs text-brick mt-2">{d.rejection_reason}</p>}
              </div>
            ))
          )}
        </div>
      </div>
    </>
  )
}
