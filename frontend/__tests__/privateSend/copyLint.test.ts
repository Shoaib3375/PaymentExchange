import fs from 'fs'
import path from 'path'

/**
 * Copy lint (brief: no claim of anonymity in any UI copy). Scans every Private Send source file in the browser
 * bundle. Forbidden: anything claiming anonymity or untraceability. The only allowed occurrence of the stem is the
 * exact sentence that denies the claim.
 */
const ROOT = path.resolve(__dirname, '..', '..')
const DIRS = [
  'lib/privateSend',
  'components/private-send',
  'app/(marketing)/private-send',
  'app/(app)/private-send',
]

const ALLOWED_SENTENCE = 'It does not guarantee anonymity.'
const FORBIDDEN = /anonym|untrace|untrack|invisible|undetect|no[\s-]+trace|cannot be traced|can't be traced|completely private|100%\s*private|hidden from|off the grid|no\s+one\s+can\s+(look|see|trace|track)|(wallet|address)[^.]{0,40}(not|never)[^.]{0,20}(exposed|visible|revealed)|guarante\w*\s+(privacy|private|anonym)|compliance[\s-]*free|(no|without|skip)\s+(kyc|aml|compliance)|changenow|0\.4\s*%|revenue\s*share|powered\s+by/i

function files(dir: string): string[] {
  const abs = path.join(ROOT, dir)
  if (!fs.existsSync(abs)) return []
  const out: string[] = []
  for (const entry of fs.readdirSync(abs, { withFileTypes: true })) {
    const p = path.join(abs, entry.name)
    if (entry.isDirectory()) out.push(...files(path.relative(ROOT, p)))
    else if (/\.(ts|tsx)$/.test(entry.name)) out.push(p)
  }
  return out
}

describe('Private Send copy lint', () => {
  const sources = DIRS.flatMap(files)

  it('finds the Private Send source files', () => {
    expect(sources.length).toBeGreaterThan(10)
  })

  it.each(sources.map((f) => [path.relative(ROOT, f), f]))('%s makes no anonymity claim', (_name, file) => {
    // Comments may explain the rule, so only string and JSX text content is checked: strip comments first.
    const text = fs.readFileSync(file, 'utf8')
      .replace(/\/\*[\s\S]*?\*\//g, '')
      .replace(/^\s*\/\/.*$/gm, '')
      .replace(/\{\/\*[\s\S]*?\*\/\}/g, '')
    const cleaned = text.split(ALLOWED_SENTENCE).join('')
    const hit = cleaned.match(FORBIDDEN)
    expect(hit ? hit[0] : null).toBeNull()
  })

  it('the privacy notice denies the guarantee instead of making one', async () => {
    const { PRIVACY_NOTICE } = await import('@/lib/privateSend/copy')
    expect(PRIVACY_NOTICE).toContain(ALLOWED_SENTENCE)
    expect(PRIVACY_NOTICE).toMatch(/reduces on-chain linkability/)
  })

  it('every string exported from the copy module passes the forbidden-word check', async () => {
    const copy = await import('@/lib/privateSend/copy')
    const strings: string[] = []
    const collect = (v: unknown): void => {
      if (typeof v === 'string') strings.push(v)
      else if (v && typeof v === 'object') Object.values(v as Record<string, unknown>).forEach(collect)
    }
    Object.values(copy).forEach(collect)
    expect(strings.length).toBeGreaterThan(20)
    for (const s of strings) {
      expect(s.split(ALLOWED_SENTENCE).join('')).not.toMatch(FORBIDDEN)
    }
  })

  it('the lint itself would catch a violation', () => {
    for (const bad of ['Fully anonymous transfers', 'untraceable payments', 'untrackable', 'Completely private', 'No one can look it up', 'Your wallet is never exposed', 'Guaranteed privacy', 'compliance-free', 'No KYC', 'ChangeNOW', 'Revenue share 0.4%', 'Powered by X']) {
      expect(bad).toMatch(FORBIDDEN)
    }
  })

  it('states that transfers are subject to compliance screening and review', async () => {
    const { COMPLIANCE_NOTE, TERMS_LABEL } = await import('@/lib/privateSend/copy')
    expect(COMPLIANCE_NOTE).toContain('subject to compliance screening and review')
    expect(TERMS_LABEL).toMatch(/cannot be reversed/)
  })
  it('does not touch the shared nav or Guest Exchange stores', () => {
    const own = DIRS.flatMap(files).map((f) => fs.readFileSync(f, 'utf8')).join('\n')
    expect(own).not.toMatch(/guestOrderStore|GuestExchangeWizard|UserSidebar|LandingNav/)
  })
})
