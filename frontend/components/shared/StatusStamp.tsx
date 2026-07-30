const COLOR: Record<string, string> = {
  Active: 'text-emerald', Approved: 'text-emerald', Completed: 'text-emerald', Open: 'text-gold',
  Pending: 'text-gold', Suspended: 'text-gold', Rejected: 'text-brick', Banned: 'text-brick',
  Closed: 'text-emerald', Disabled: 'text-brick', Frozen: 'text-brick',
}

export default function StatusStamp({ status }: { status: string }) {
  return <span className={`stamp ${COLOR[status] ?? 'text-muted'}`}>{status}</span>
}
