'use client'
import { useParams } from 'next/navigation'
import { TransferScreen } from '@/components/private-send/TransferScreen'

export default function PrivateSendTransferPage() {
  const params = useParams<{ id: string }>()
  const id = typeof params?.id === 'string' ? params.id : undefined
  return <TransferScreen id={id} />
}
