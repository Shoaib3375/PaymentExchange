// Drive React Query's own focus/online entry points on the live QueryClient (what focusManager /
// onlineManager call on a real tab focus / reconnect), then check /me and the widget node.
import { createRequire } from 'module'
const require = createRequire('e:/laravel/payments/PaymentExchange/.agents/tasks/guest-live-exchange/pw/')
const { chromium } = require('playwright-core')
const T0 = Date.now(); const t = () => ((Date.now() - T0) / 1000).toFixed(1)
const b = await chromium.launch({ headless: true }); const p = await (await b.newContext()).newPage()
let me = 0
p.on('request', (r) => { if (/\/api\/v1\/me$/.test(r.url())) { me++; console.log(t(), 'REQ /me #' + me) } })
await p.goto('http://localhost:3000/', { waitUntil: 'domcontentloaded', timeout: 180000 })
await p.waitForSelector('div.w-full input', { timeout: 180000 })
const r = await p.evaluate(() => {
  const el = document.querySelector('div.w-full input'); window.__w = el.closest('div.w-full')
  let f = el[Object.keys(el).find((k) => k.startsWith('__reactFiber'))]
  while (f && !f.memoizedProps?.client?.getQueryCache) f = f.return
  const qc = f.memoizedProps.client; const cache = qc.getQueryCache(); const q = cache.find({ queryKey: ['me'] })
  const s0 = { status: q.state.status, errStatus: q.state.error?.response?.status, observers: q.observers.length }
  cache.onFocus(); cache.onOnline()
  return { s0, afterStatus: q.state.status, fetchStatus: q.state.fetchStatus }
})
console.log(t(), 'before onFocus/onOnline:', JSON.stringify(r.s0), '-> after:', r.afterStatus, r.fetchStatus)
await p.waitForTimeout(15000)
console.log(t(), 'total /me requests:', me, 'same widget node:', await p.evaluate(() => window.__w.isConnected))
await b.close()
