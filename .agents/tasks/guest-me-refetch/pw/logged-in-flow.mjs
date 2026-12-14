// Logged-in flow (seeded local user customer@example.com / password123 from DatabaseSeeder).
// Phase A: guest on "/" (['me'] cached as null) -> client-side nav to /auth -> login -> /dashboard
//          -> client-side nav back to "/" : /me must re-resolve with the user (no stale guest null).
// Phase B: full reload of "/" while logged in: exactly one /me, LoggedInWizard shown, focus events cause no refetch.
// Phase C: Log out from LandingNav: redirect to /auth; then "/" shows guest layout again.
// Usage: node logged-in-flow.mjs <label>
import { createRequire } from 'module'
import fs from 'fs'
const require = createRequire('e:/laravel/payments/PaymentExchange/.agents/tasks/guest-live-exchange/pw/')
const { chromium } = require('playwright-core')
const label = process.argv[2] || 'after'
const T0 = Date.now(); const t = () => +((Date.now() - T0) / 1000).toFixed(1)
const out = { label, me: [], steps: [] }
let phase = 'A'
const step = (e, extra) => { const s = { t: t(), phase, e, ...(extra || {}) }; out.steps.push(s); console.log(JSON.stringify(s)) }
const b = await chromium.launch({ headless: true }); const ctx = await b.newContext(); const p = await ctx.newPage()
p.on('request', (r) => { if (/\/api\/v1\/me$/.test(r.url())) out.me.push({ t: t(), phase, kind: 'req' }) })
p.on('response', (r) => { if (/\/api\/v1\/me$/.test(r.url())) out.me.push({ t: t(), phase, kind: 'res', status: r.status() }) })
const meCount = (ph) => out.me.filter((x) => x.phase === ph && x.kind === 'req').length
const heroState = () => p.evaluate(() => ({
  loggedInWizard: /Dashboard →/.test(document.body.innerText),
  guestNavLogin: [...document.querySelectorAll('a[href="/auth"]')].some((a) => /Log in/.test(a.textContent)),
  navLogout: [...document.querySelectorAll('button')].some((x) => /Log out/.test(x.textContent)),
}))
const fire = () => p.evaluate(() => {
  window.dispatchEvent(new Event('blur'))
  Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' }); document.dispatchEvent(new Event('visibilitychange'))
  Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'visible' }); document.dispatchEvent(new Event('visibilitychange'))
  window.dispatchEvent(new Event('focus'))
})

// Phase A
await p.goto('http://localhost:3000/', { waitUntil: 'domcontentloaded', timeout: 180000 })
await p.waitForResponse((r) => /\/api\/v1\/me$/.test(r.url()), { timeout: 180000 })
await p.waitForTimeout(1000)
step('guest landing settled', { meReq: meCount('A'), ...(await heroState()) })
await p.locator('a[href="/auth"]', { hasText: 'Log in' }).first().click()
await p.waitForURL('**/auth', { timeout: 120000 })
await p.locator('input[type=email]').first().waitFor({ timeout: 120000 })
step('client-side nav to /auth (same QueryClient)')
await p.locator('input[type=email]').first().fill('customer@example.com')
await p.locator('input[type=password]').first().fill('password123')
await p.locator('form button[type=submit]').first().click()
await p.waitForURL(/\/(dashboard|admin)/, { timeout: 180000 }).catch(() => {})
step('after login', { url: p.url() })
await p.waitForTimeout(3000)
const beforeBack = meCount('A')
await p.evaluate(() => { const a = document.querySelector('a[href="/"]'); if (a) a.click(); else history.pushState(null, '', '/') })
await p.waitForURL('http://localhost:3000/', { timeout: 120000 }).catch(() => {})
await p.waitForFunction(() => /Dashboard →/.test(document.body.innerText) || [...document.querySelectorAll('a[href="/auth"]')].some((a) => /Log in/.test(a.textContent)), null, { timeout: 180000 }).catch(() => {})
await p.waitForTimeout(1500)
step('client-side nav back to "/" after login', { meReqTotalA: meCount('A'), meReqOnReturn: meCount('A') - beforeBack, ...(await heroState()) })

// Phase B
phase = 'B'
await p.goto('http://localhost:3000/', { waitUntil: 'domcontentloaded', timeout: 180000 })
await p.waitForFunction(() => /Dashboard →/.test(document.body.innerText), null, { timeout: 180000 }).catch(() => {})
step('full reload "/" logged in', { meReq: meCount('B'), ...(await heroState()) })
for (let i = 0; i < 3; i++) { await p.waitForTimeout(5000); await fire() }
await p.waitForTimeout(12000)
step('after 3 blur/visibility/focus cycles', { meReq: meCount('B'), ...(await heroState()) })

// Phase C
phase = 'C'
await p.locator('button', { hasText: 'Log out' }).first().click()
await p.waitForURL('**/auth', { timeout: 180000 }).catch(() => {})
step('after logout', { url: p.url() })
await p.goto('http://localhost:3000/', { waitUntil: 'domcontentloaded', timeout: 180000 })
await p.waitForResponse((r) => /\/api\/v1\/me$/.test(r.url()), { timeout: 180000 }).then((r) => step('/me after logout', { status: r.status() })).catch(() => {})
await p.waitForTimeout(1500)
step('"/" after logout', { meReq: meCount('C'), ...(await heroState()) })
fs.writeFileSync(new URL(`../${label}-logged-in-flow.json`, import.meta.url), JSON.stringify(out, null, 2))
await b.close()
