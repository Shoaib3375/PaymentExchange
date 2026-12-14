// Debug: what happens to the ['me'] query and the QueryClient on an offline->online toggle.
import { createRequire } from 'module'
const require = createRequire('e:/laravel/payments/PaymentExchange/.agents/tasks/guest-me-refetch/../guest-live-exchange/pw/')
const { chromium } = require('playwright-core')
const T0 = Date.now(); const t = () => ((Date.now() - T0) / 1000).toFixed(1)
const browser = await chromium.launch({ headless: true })
const ctx = await browser.newContext()
const page = await ctx.newPage()
page.on('request', (r) => { if (/\/api\/v1\/me$/.test(r.url())) console.log(t(), 'REQ /me') })
page.on('console', (m) => { if (m.text().startsWith('[dbg]')) console.log(t(), m.text()) })
await page.goto('http://localhost:3000/', { waitUntil: 'domcontentloaded', timeout: 120000 })
await page.waitForSelector('div.w-full input', { timeout: 120000 })
const ok = await page.evaluate(() => {
  const el = document.querySelector('div.w-full input')
  const key = Object.keys(el).find((k) => k.startsWith('__reactFiber'))
  let f = el[key]; let client = null
  while (f) { if (f.memoizedProps?.client?.getQueryCache) { client = f.memoizedProps.client; break } f = f.return }
  if (!client) return 'no client'
  window.__qc = client
  client.getQueryCache().subscribe((e) => {
    if (e.query.queryHash !== '["me"]') return
    console.log('[dbg]', e.type, e.action?.type ?? '', 'status=' + e.query.state.status, 'data=' + JSON.stringify(e.query.state.data), 'observers=' + e.query.observers.length)
  })
  const q = client.getQueryCache().find({ queryKey: ['me'] })
  return 'client found; me state=' + JSON.stringify({ status: q?.state.status, data: q?.state.data, err: String(q?.state.error), errStatus: q?.state.error?.response?.status, obs: q?.observers.length, obsOpts: q?.observers.map((o) => ({ rr: o.options.refetchOnReconnect, rf: o.options.refetchOnWindowFocus, fn: String(o.options.queryFn).slice(0, 300) })) })
})
console.log(t(), ok)
await page.waitForTimeout(3000)
console.log(t(), 'setOffline(true)')
await ctx.setOffline(true)
await page.waitForTimeout(1000)
console.log(t(), 'same client after offline?', await page.evaluate(() => {
  const el = document.querySelector('div.w-full input'); if (!el) return 'no input'
  const key = Object.keys(el).find((k) => k.startsWith('__reactFiber')); let f = el[key]
  while (f) { if (f.memoizedProps?.client?.getQueryCache) return f.memoizedProps.client === window.__qc; f = f.return }
  return 'no client'
}))
console.log(t(), 'setOffline(false)')
await ctx.setOffline(false)
await page.waitForTimeout(3000)
console.log(t(), 'same client after online?', await page.evaluate(() => {
  const el = document.querySelector('div.w-full input'); if (!el) return 'no input (skeleton?)'
  const key = Object.keys(el).find((k) => k.startsWith('__reactFiber')); let f = el[key]
  while (f) { if (f.memoizedProps?.client?.getQueryCache) return f.memoizedProps.client === window.__qc; f = f.return }
  return 'no client'
}))
await browser.close()
