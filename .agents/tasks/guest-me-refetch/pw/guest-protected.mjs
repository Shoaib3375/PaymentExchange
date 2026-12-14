// Guest: protected-route redirects still work, and /terms (LandingNav only) does one /me.
// 1. Fresh context: goto /dashboard -> must end on /auth ((app) layout redirect on 401).
// 2. Fresh context: goto "/" (guest 401 cached) -> client-side router.push('/dashboard')
//    -> must end on /auth using the cached 401 (no stale "success").
// 3. Fresh context: goto /terms -> exactly one /me, with blur/focus events.
// Usage: node guest-protected.mjs <label>
import { createRequire } from 'module'
import fs from 'fs'
const require = createRequire('e:/laravel/payments/PaymentExchange/.agents/tasks/guest-live-exchange/pw/')
const { chromium } = require('playwright-core')
const label = process.argv[2] || 'after'
const T0 = Date.now(); const t = () => +((Date.now() - T0) / 1000).toFixed(1)
const out = { label, steps: [] }
const step = (e, extra) => { const s = { t: t(), e, ...(extra || {}) }; out.steps.push(s); console.log(JSON.stringify(s)) }
const b = await chromium.launch({ headless: true })
const fresh = async () => {
  const ctx = await b.newContext(); const p = await ctx.newPage(); const me = []
  p.on('request', (r) => { if (/\/api\/v1\/me$/.test(r.url())) me.push(t()) })
  return { ctx, p, me }
}
const isMeRes = (r) => /\/api\/v1\/me$/.test(r.url())

{ // 1
  const { ctx, p, me } = await fresh()
  await p.goto('http://localhost:3000/dashboard', { waitUntil: 'domcontentloaded', timeout: 180000 })
  await p.waitForURL('**/auth', { timeout: 180000 }).catch(() => {})
  step('1. guest direct /dashboard', { finalUrl: p.url(), meRequests: me.length })
  await ctx.close()
}
{ // 2
  const { ctx, p, me } = await fresh()
  await p.goto('http://localhost:3000/', { waitUntil: 'domcontentloaded', timeout: 180000 })
  await p.waitForResponse(isMeRes, { timeout: 180000 })
  await p.waitForTimeout(1000)
  const before = me.length
  const pushed = await p.evaluate(() => { if (window.next?.router?.push) { window.next.router.push('/dashboard'); return true } return false })
  await p.waitForURL('**/auth', { timeout: 180000 }).catch(() => {})
  step('2. guest "/" then client-side push /dashboard', { clientPush: pushed, finalUrl: p.url(), meOnLanding: before, meAfterPush: me.length - before })
  await ctx.close()
}
{ // 3
  const { ctx, p, me } = await fresh()
  await p.goto('http://localhost:3000/terms', { waitUntil: 'domcontentloaded', timeout: 180000 })
  await p.waitForResponse(isMeRes, { timeout: 180000 }).catch(() => {})
  for (let i = 0; i < 3; i++) {
    await p.waitForTimeout(3000)
    await p.evaluate(() => {
      window.dispatchEvent(new Event('blur'))
      Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' }); document.dispatchEvent(new Event('visibilitychange'))
      Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'visible' }); document.dispatchEvent(new Event('visibilitychange'))
      window.dispatchEvent(new Event('focus'))
    })
  }
  await p.waitForTimeout(12000)
  step('3. guest /terms + 3 focus cycles', { meRequests: me.length })
  await ctx.close()
}
fs.writeFileSync(new URL(`../${label}-guest-protected.json`, import.meta.url), JSON.stringify(out, null, 2))
await b.close()
