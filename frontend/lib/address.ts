/** Network-aware, client-side address sanity check. The server/provider stays authoritative. */
export type AddressFamily = 'evm' | 'btc' | 'tron' | 'solana' | 'xrp' | 'generic'

const EVM_SUFFIX = ['ERC20', 'BEP20', 'BSC', 'ARB', 'ARBITRUM', 'OP', 'OPTIMISM', 'BASE', 'POLYGON', 'MATIC', 'AVAXC', 'ETH', 'ZKSYNC', 'LINEA']

export function addressFamily(assetCode: string): AddressFamily {
  const code = assetCode.trim().toUpperCase()
  const i = code.indexOf('-')
  const base = i > 0 ? code.slice(0, i) : code
  const suffix = i > 0 ? code.slice(i + 1) : ''
  if (suffix) {
    if (EVM_SUFFIX.includes(suffix)) return 'evm'
    if (suffix === 'TRC20' || suffix === 'TRX') return 'tron'
    if (suffix === 'SOL' || suffix === 'SPL') return 'solana'
    return 'generic'
  }
  if (base === 'BTC') return 'btc'
  if (base === 'ETH') return 'evm'
  if (base === 'TRX') return 'tron'
  if (base === 'SOL') return 'solana'
  if (base === 'XRP') return 'xrp'
  return 'generic'
}

const FAMILY_LABEL: Record<AddressFamily, string> = {
  evm: 'an EVM address (starts with 0x, 42 characters)',
  btc: 'a Bitcoin address (starts with 1, 3 or bc1)',
  tron: 'a Tron address (starts with T, 34 characters)',
  solana: 'a Solana address (32 to 44 characters)',
  xrp: 'an XRP address (starts with r)',
  generic: 'a valid wallet address',
}

/** Returns an error message, or null when the address looks valid (or is empty). */
export function validateAddress(assetCode: string, address: string, networkName?: string | null): string | null {
  const a = address.trim()
  if (!a) return null
  const family = addressFamily(assetCode)
  const ok: Record<AddressFamily, boolean> = {
    evm: /^0x[0-9a-fA-F]{40}$/.test(a),
    btc: /^(bc1[a-z0-9]{25,87}|[13][a-km-zA-HJ-NP-Z1-9]{25,34})$/.test(a),
    tron: /^T[1-9A-HJ-NP-Za-km-z]{33}$/.test(a),
    solana: /^[1-9A-HJ-NP-Za-km-z]{32,44}$/.test(a),
    xrp: /^r[1-9A-HJ-NP-Za-km-z]{24,34}$/.test(a),
    generic: a.length >= 10 && !/\s/.test(a),
  }
  if (ok[family]) return null
  const net = networkName ? ` on ${networkName}` : ''
  return `This does not look like ${FAMILY_LABEL[family]}${net}. Check the address and network.`
}
