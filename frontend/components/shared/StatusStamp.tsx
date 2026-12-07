const COLOR: Record<string, string> = {
  active: 'text-emerald', approved: 'text-emerald', completed: 'text-emerald', open: 'text-gold',
  pending: 'text-gold', suspended: 'text-gold', rejected: 'text-brick', banned: 'text-brick',
  closed: 'text-emerald', disabled: 'text-brick', frozen: 'text-brick',
}

export default function StatusStamp({ status }: { status: string }) {
  return <span className={`stamp ${COLOR[status.toLowerCase()] ?? 'text-muted'}`}>{status}</span>
}
