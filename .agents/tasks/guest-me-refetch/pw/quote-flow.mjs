// Guest quote flow after the fix: type amount -> estimate, Get live quote -> countdown ticks,
// focus/visibility events during countdown, verify widget node identity and /me count.
// Usage: node quote-flow.mjs <label>
import { createRequire } from 'module'
import fs from 'fs'
const require = createRequire('e:/laravel/payments/PaymentExchange/.agents/tasks/guest-live-exchange/pw/')
const { chromium } = require('playwright-core')
const label = process.argv[2] || 'after'
const T0 = Date.now(); const t = () => +((Date.now() - T0) / 1000).toFixed(1)
const out = { label, me: 0, api: [], steps: [] }
const step = (e, extra) => { const s = { t: t(), e, ...(extra || {}) }; out.steps.push(s); console.log(JSON.stringify(s)) }
const b = await chromium.launch({ headless: true }); const ctx = await b.newContext(); const p = await ctx.newPage()
p.on('request', (r) => { const u = r.url(); if (/\/api\/v1\/me$/.test(u)) out.me++; if (/api\/v1/.test(u)) out.api.push({ t: t(), m: r.method(), u: u.replace(/^.*\/api\/v1/, '').slice(0, 90) }) })
await p.goto('http://localhost:3000/', { waitUntil: 'domcontentloaded', timeout: 180000 })
const input = p.locator('div.w-full input').first()
await input.waitFor({ timeout: 180000 })
await p.evaluate(() => { window.__w = document.querySelector('div.w-full') })
step('widget ready')
const fire = () => p.evaluate(() => {
  window.dispatchEvent(new Event('blur'))
  Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' }); document.dispatchEvent(new Event('visibilitychange'))
  Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'visible' }); document.dispatchEvent(new Event('visibilitychange'))
  window.dispatchEvent(new Event('focus'))
})
await input.fill('0.05')
step('typed 0.05')
const est = await p.waitForResponse((r) => /exchange\/estimate|\/estimate/.test(r.url()), { timeout: 90000 }).then((r) => r.status()).catch(() => 'no estimate response')
step('estimate response', { status: est })
await fire(); step('fired blur/visibility/focus after estimate')
const btn = p.getByRole('button', { name: /Get live quote/ })
await btn.waitFor({ timeout: 60000 }).catch(() => {})
const enabled = await btn.isEnabled().catch(() => false)
step('Get live quote button', { enabled })
if (enabled) {
  await btn.click()
  const q = await p.waitForResponse((r) => /quote/.test(r.url()) && r.request().method() === 'POST', { timeout: 120000 }).then(async (r) => ({ status: r.status(), body: (await r.text()).slice(0, 200) })).catch(() => ({ status: 'no quote response' }))
  step('quote response', q)
  await p.waitForTimeout(1500)
  const readTimer = () => p.evaluate(() => document.querySelector('[role=timer]')?.textContent ?? null)
  const t1 = await readTimer(); step('timer read 1', { timer: t1 })
  for (let i = 0; i < 3; i++) { await p.waitForTimeout(3000); await fire() }
  const t2 = await readTimer(); step('timer read 2 (after 9 s + 3 focus cycles)', { timer: t2 })
  // wait for expiry, then use the expiry refresh path (guest re-quote)
  await p.waitForFunction(() => /Quote expired/.test(document.querySelector('[role=timer]')?.textContent ?? ''), null, { timeout: 150000 }).catch(() => {})
  step('timer after expiry wait', { timer: await readTimer() })
  const again = p.getByRole('button', { name: /Get a new quote/ }).first()
  if (await again.count()) {
    await again.click()
    const r2 = await p.waitForResponse((r) => /quote/.test(r.url()) && r.request().method() === 'POST', { timeout: 120000 }).then((r) => r.status()).catch(() => 'no re-quote response')
    await p.waitForTimeout(1500)
    step('re-quote after expiry', { status: r2, timer: await readTimer() })
  } else step('no Get a new quote button found')
}
step('final', { sameWidgetNode: await p.evaluate(() => window.__w.isConnected && document.querySelector('div.w-full') === window.__w), meRequests: out.me })
fs.writeFileSync(new URL(`../${label}-quote-flow.json`, import.meta.url), JSON.stringify(out, null, 2))
await b.close()
