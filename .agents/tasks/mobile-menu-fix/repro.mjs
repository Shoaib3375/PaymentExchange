// Usage: BASE=http://localhost:3100 node repro.mjs <before|after> [tag]
// Needs backend :8000 with seeded customer@example.com / password123 (local DB only).
import { chromium, devices } from 'playwright'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
const here = path.dirname(fileURLToPath(import.meta.url))
const BASE = process.env.BASE || 'http://localhost:3100'
const prefix = process.argv[2] || 'before'
const tag = process.argv[3] || 'prod'
const lr = await fetch('http://localhost:8000/api/v1/auth/login', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ login: 'customer@example.com', password: 'password123' }) })
const token = (await lr.json()).token
const browser = await chromium.launch()
const results = []
let failed = 0
const check = (name, ok, extra) => { if (!ok) failed++; console.log(ok ? 'PASS' : 'FAIL', name, extra ?? '') }

async function state(page) {
  return page.evaluate(() => {
    const a = document.querySelector('aside#sidebar')
    const r = a.getBoundingClientRect()
    const cs = getComputedStyle(a)
    const vw = window.innerWidth
    return { x: Math.round(r.x), right: Math.round(r.right), visible: r.right > 1 && r.x < vw, transform: cs.transform, backdrop: !!document.querySelector('div.fixed.inset-0.bg-black\\/40'), path: location.pathname }
  })
}

const profiles = [
  ['iphone13', { ...devices['iPhone 13'], serviceWorkers: 'allow' }, true],
  ['pixel7', { ...devices['Pixel 7'], serviceWorkers: 'allow' }, true],
  ['desktop', { viewport: { width: 1280, height: 800 }, serviceWorkers: 'allow' }, false],
]
for (const [name, opts, mobile] of profiles) {
  const ctx = await browser.newContext(opts)
  await ctx.addCookies([{ name: 'auth_token', value: token, url: BASE, httpOnly: true, sameSite: 'Lax' }])
  const page = await ctx.newPage()
  const errors = []
  page.on('console', (m) => { if (['error', 'warning'].includes(m.type())) errors.push(`${m.type()}: ${m.text()}`) })
  page.on('pageerror', (e) => errors.push('pageerror: ' + e.message))
  await page.addInitScript((t) => localStorage.setItem('auth_token', t), token)
  await page.goto(BASE + '/dashboard')
  const btn = page.locator('button[aria-label="Open menu"]')
  console.log(`== ${name} ${BASE}`)
  if (!mobile) {
    await page.locator('aside#sidebar').waitFor({ state: 'visible' })
    const s = await state(page)
    await page.screenshot({ path: path.join(here, `${prefix}-${tag}-${name}.png`) })
    check('desktop sidebar visible at x=0', s.visible && s.x === 0, JSON.stringify(s))
    check('desktop hamburger hidden', !(await btn.isVisible()))
    await ctx.close(); continue
  }
  await btn.waitFor({ state: 'visible', timeout: 30000 })
  await page.waitForTimeout(500)
  const box = await btn.boundingBox()
  const hit = await page.evaluate(([x, y]) => { const e = document.elementFromPoint(x, y); return e?.closest('button')?.getAttribute('aria-label') ?? e?.tagName }, [box.x + box.width / 2, box.y + box.height / 2])
  check('hamburger is topmost at its center', hit === 'Open menu', hit)
  const s0 = await state(page)
  await page.screenshot({ path: path.join(here, `${prefix}-${tag}-${name}-0-initial.png`) })
  console.log('initial', JSON.stringify(s0))
  await btn.tap(); await page.waitForTimeout(500)
  const s1 = await state(page)
  await page.screenshot({ path: path.join(here, `${prefix}-${tag}-${name}-1-tapped.png`) })
  console.log('after tap', JSON.stringify(s1))
  check('closed initially (aside off-screen)', !s0.visible && !s0.backdrop, JSON.stringify(s0))
  check('open after tap (aside visible, backdrop)', s1.visible && s1.x === 0 && s1.backdrop)
  // tap the hamburger-free area: backdrop on the right of the aside
  await page.touchscreen.tap(opts.viewport.width - 20, opts.viewport.height - 40); await page.waitForTimeout(500)
  const s2 = await state(page)
  check('closes on backdrop tap', !s2.visible && !s2.backdrop, JSON.stringify(s2))
  await btn.tap(); await page.waitForTimeout(500)
  await page.locator('aside#sidebar a[href="/wallets"]').tap()
  await page.waitForURL('**/wallets', { timeout: 30000 }).catch(() => {})
  await page.waitForTimeout(800)
  const s3 = await state(page)
  await page.screenshot({ path: path.join(here, `${prefix}-${tag}-${name}-2-after-link.png`) })
  check('link navigates and closes menu', s3.path === '/wallets' && !s3.visible && !s3.backdrop, JSON.stringify(s3))
  const sw = await page.evaluate(async () => (await navigator.serviceWorker?.getRegistrations?.())?.length ?? 0)
  console.log('sw registrations', sw, 'errors', JSON.stringify(errors.slice(0, 8)))
  await ctx.close()
}
await browser.close()
console.log(failed ? `FAILED ${failed}` : 'ALL PASS')
process.exit(failed ? 1 : 0)
