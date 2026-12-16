// Read-only live check of the mobile menu. Usage: BASE=https://... LOGIN=... PW=... node live-check.mjs
import { chromium, devices } from 'playwright'
const BASE = process.env.BASE
const H = { 'ngrok-skip-browser-warning': '1' }
const lr = await fetch(BASE + '/api/v1/auth/login', { method: 'POST', headers: { ...H, 'Content-Type': 'application/json', Accept: 'application/json', Origin: BASE }, body: JSON.stringify({ login: process.env.LOGIN, password: process.env.PW }) })
const body = await lr.json()
const token = body.token
if (!token) { console.log('login failed', lr.status); process.exit(2) }
const host = new URL(BASE).hostname
const browser = await chromium.launch()
let failed = 0
const check = (n, ok, x) => { if (!ok) failed++; console.log(ok ? 'PASS' : 'FAIL', n, x ?? '') }
const state = (page) => page.evaluate(() => { const a = document.querySelector('aside#sidebar'); const r = a.getBoundingClientRect(); return { x: Math.round(r.x), visible: r.right > 1 && r.x < innerWidth, backdrop: !!document.querySelector('div.fixed.inset-0.bg-black\\/40'), path: location.pathname } })
for (const [name, dev] of [['iphone13', devices['iPhone 13']], ['pixel7', devices['Pixel 7']]]) {
  const ctx = await browser.newContext({ ...dev, extraHTTPHeaders: H })
  await ctx.addCookies([{ name: 'auth_token', value: token, domain: host, path: '/', secure: true, httpOnly: true, sameSite: 'Lax' }])
  await ctx.addInitScript((t) => localStorage.setItem('auth_token', t), token)
  const page = await ctx.newPage()
  const errors = []
  page.on('pageerror', (e) => errors.push(e.message))
  await page.goto(BASE + '/dashboard', { waitUntil: 'networkidle', timeout: 60000 })
  const btn = page.locator('button[aria-label="Open menu"]')
  await btn.waitFor({ state: 'visible', timeout: 30000 })
  const s0 = await state(page)
  await btn.tap(); await page.waitForTimeout(700)
  const s1 = await state(page)
  console.log(`== ${name}`)
  check('closed initially', !s0.visible, JSON.stringify(s0))
  check('open after tap', s1.visible && s1.x === 0 && s1.backdrop, JSON.stringify(s1))
  await page.locator('aside#sidebar a[href="/wallets"]').tap()
  await page.waitForURL('**/wallets', { timeout: 30000 }).catch(() => {})
  await page.waitForTimeout(800)
  const s2 = await state(page)
  check('link navigates and closes', s2.path === '/wallets' && !s2.visible, JSON.stringify(s2))
  if (errors.length) console.log('page errors:', errors.slice(0, 5))
  await ctx.close()
}
await browser.close()
console.log(failed ? `FAILED ${failed}` : 'ALL PASS')
process.exit(failed ? 1 : 0)
