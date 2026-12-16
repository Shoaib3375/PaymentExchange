// Usage: BASE=http://localhost:3000 node ticker-check.mjs
// Local dev stack only. Needs backend :8000 with customer@example.com / password123.
import path from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'
const { chromium } = await import(pathToFileURL('E:/laravel/payments/PaymentExchange/.agents/tasks/mobile-menu-fix/node_modules/playwright/index.mjs').href)
const here = path.dirname(fileURLToPath(import.meta.url))
const BASE = process.env.BASE || 'http://localhost:3000'
const API = 'http://localhost:8000/api/v1'
let failed = 0
const check = (name, ok, extra) => { if (!ok) failed++; console.log(ok ? 'PASS' : 'FAIL', name, extra ?? '') }
const fmt = (rate) => { const n = Number(rate); const a = Math.abs(n); const dp = a >= 1000 ? 0 : a >= 100 ? 2 : 4; return n.toLocaleString('en-US', { minimumFractionDigits: dp, maximumFractionDigits: dp }) }
const norm = (s) => s.replace(/\s+/g, ' ').trim()

// (1) API
const api = await (await fetch(`${API}/market/ticker`)).json()
console.log(JSON.stringify(api, null, 1))
check('API returns pairs', Array.isArray(api.data) && api.data.length > 0)
const btc = api.data.find((p) => p.pair === 'BTC / USD')
const aed = api.data.find((p) => p.pair === 'USD / AED')
const OLD = ['3,412', '64,120', '0.9241', '1.2718', '157.42', '3.6725', '0.8412']
const oldAllowed = (s) => !OLD.some((o) => s.includes(o) && !api.data.some((p) => fmt(p.rate) === o))

const lr = await fetch(`${API}/auth/login`, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ login: 'customer@example.com', password: 'password123' }) })
const token = (await lr.json()).token
const browser = await chromium.launch()

// (2) dashboard + (6) periodic refresh + (5) keep last good data on failure
{
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } })
  await ctx.addCookies([{ name: 'auth_token', value: token, url: BASE, httpOnly: true, sameSite: 'Lax' }])
  const page = await ctx.newPage()
  await page.addInitScript((t) => localStorage.setItem('auth_token', t), token)
  const reqs = []
  page.on('request', (r) => { if (r.url().includes('/market/ticker')) reqs.push(Date.now()) })
  await page.goto(BASE + '/dashboard', { waitUntil: 'domcontentloaded', timeout: 90000 })
  await page.locator('.ticker-track .tick').first().waitFor({ timeout: 30000 })
  await page.evaluate(() => { window.__noReload = true })
  const text = norm(await page.locator('.ticker-track').innerText())
  check('dashboard: BTC / USD matches API', text.includes(`BTC / USD ${fmt(btc.rate)}`), text.slice(0, 120))
  check('dashboard: BTC arrow + pct shown', text.includes(`▲ ${btc.change_24h.toFixed(2)}%`))
  check('dashboard: USD / AED has rate and no arrow/pct (null change)', aed.change_24h === null && text.includes(`USD / AED ${fmt(aed.rate)}`) && !/USD \/ AED [\d.,]+ [▲▼—]/.test(text))
  check('dashboard: no old hardcoded values', oldAllowed(text))
  await page.screenshot({ path: path.join(here, 'ticker-dashboard.png') })
  await page.locator('.bg-ink.overflow-hidden').first().screenshot({ path: path.join(here, 'ticker-dashboard-strip.png') })

  await page.waitForTimeout(62000)
  check('periodic refresh: >=2 ticker requests, ~60s apart, no navigation', reqs.length >= 2 && Math.abs((reqs[1] - reqs[0]) - 60000) < 20000 && (await page.evaluate(() => window.__noReload === true)), JSON.stringify({ n: reqs.length, gap: reqs[1] - reqs[0] }))

  // (5) fail every following request; last good values must remain
  let failedReqs = 0
  await page.route('**/market/ticker', (route) => { failedReqs++; route.fulfill({ status: 500, body: '{}' }) })
  await page.waitForTimeout(125000)
  const after = norm(await page.locator('.ticker-track').innerText())
  check('failure: refetch attempted and failed', failedReqs >= 1, `failedReqs=${failedReqs}`)
  check('failure: last good data kept', after.includes(`BTC / USD ${fmt(btc.rate)}`) && oldAllowed(after))
  await ctx.close()
}

// (3) auth page
{
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } })
  const page = await ctx.newPage()
  await page.goto(BASE + '/auth', { waitUntil: 'domcontentloaded', timeout: 90000 })
  await page.locator('.ticker-track .tick').first().waitFor({ timeout: 30000 })
  const text = norm(await page.locator('.ticker-track').innerText())
  // live rates move; compare with the API value fetched now (served from the same 60 s cache)
  const btcNow = (await (await fetch(`${API}/market/ticker`)).json()).data.find((p) => p.pair === 'BTC / USD')
  check('auth: BTC / USD matches API', text.includes(`BTC / USD ${fmt(btcNow.rate)}`), text.slice(0, 120))
  check('auth: no old hardcoded values', oldAllowed(text))
  await page.screenshot({ path: path.join(here, 'ticker-auth.png') })
  await ctx.close()
}

// (4) API failure from the start: strip must be absent (dashboard + auth)
{
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } })
  await ctx.addCookies([{ name: 'auth_token', value: token, url: BASE, httpOnly: true, sameSite: 'Lax' }])
  const page = await ctx.newPage()
  await page.addInitScript((t) => localStorage.setItem('auth_token', t), token)
  await page.route('**/market/ticker', (route) => route.fulfill({ status: 500, body: '{}' }))
  await page.goto(BASE + '/dashboard', { waitUntil: 'domcontentloaded', timeout: 90000 })
  await page.locator('aside#sidebar').waitFor({ state: 'attached', timeout: 30000 })
  await page.waitForTimeout(6000) // retry:1 default delay
  check('failure at start (dashboard): no ticker rendered', (await page.locator('.ticker-track').count()) === 0)
  const body = await page.locator('body').innerText()
  check('failure at start (dashboard): no hardcoded values', !OLD.some((o) => body.includes(o)))
  await page.goto(BASE + '/auth', { waitUntil: 'domcontentloaded', timeout: 90000 })
  await page.waitForTimeout(6000)
  check('failure at start (auth): no ticker rendered', (await page.locator('.ticker-track').count()) === 0)
  await ctx.close()
}

await browser.close()
console.log(failed ? `FAILED ${failed}` : 'ALL PASS')
process.exit(failed ? 1 : 0)




