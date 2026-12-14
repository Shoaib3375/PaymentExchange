// Usage: node me-check.mjs <label>   (writes <label>-me-check.json next to this folder)
import { createRequire } from 'module'
import fs from 'fs'
const require = createRequire('e:/laravel/payments/PaymentExchange/.agents/tasks/guest-live-exchange/pw/')
const { chromium } = require('playwright-core')
const label = process.argv[2] || 'run'
const T0 = Date.now()
const t = () => +((Date.now() - T0) / 1000).toFixed(1)
const out = { label, me: [], quote: [], events: [], remount: null, skeletonAfterSettle: 0 }

const exe = process.env.CHROME_PATH
const browser = await chromium.launch({ headless: true, ...(exe ? { executablePath: exe } : {}) })
const ctx = await browser.newContext()
const page = await ctx.newPage()
const isMe = (u) => /\/api\/v1\/me$/.test(u.split('?')[0])
const isQuote = (u) => /estimate|min-amount|\/quote/.test(u.split('?')[0])
page.on('request', (r) => { if (isMe(r.url())) out.me.push({ t: t(), kind: 'request' }); else if (isQuote(r.url())) out.quote.push({ t: t(), url: r.url().replace(/^.*\/api\/v1/, '') }) })
out.all = []
page.on('request', (r) => { const u = r.url(); if (!/\.(js|css|woff2?|png|svg|ico|jpg|webp)(\?|$)/.test(u)) out.all.push({ t: t(), m: r.method(), u: u.slice(0, 120) }) })
page.on('websocket', (ws) => { out.events.push({ t: t(), e: 'websocket open ' + ws.url() }); ws.on('close', () => out.events.push({ t: t(), e: 'websocket closed' })) })
page.on('pageerror', (e) => out.events.push({ t: t(), e: 'pageerror ' + String(e).slice(0, 200) }))
page.on('response', (r) => { if (isMe(r.url())) out.me.push({ t: t(), kind: 'response', status: r.status() }) })

page.on('framenavigated', (fr) => { if (fr === page.mainFrame()) out.events.push({ t: t(), e: 'main frame navigated ' + fr.url() }) })
page.on('console', (m) => { if (t() > 20) out.events.push({ t: t(), e: 'console: ' + m.text().slice(0, 150) }) })
await page.addInitScript(() => {
  // Logs transitions with wall-clock time: widget tagged / widget node replaced / hero skeleton shown.
  window.__probe = { tagged: false, log: [], replaced: 0, skeletonShownAfterTag: 0 }
  let skWas = false
  const tag = () => {
    const p = window.__probe
    const sk = document.querySelectorAll('.animate-pulse.space-y-4, .animate-pulse.rounded-xl').length > 0
    if (sk && !skWas && p.tagged) { p.skeletonShownAfterTag++; p.log.push({ at: Date.now(), e: 'skeleton shown' }) }
    skWas = sk
    if (p.tagged && !window.__w.isConnected) { p.replaced++; p.log.push({ at: Date.now(), e: 'widget node replaced' }); p.tagged = false }
    if (!p.tagged && !sk) {
      // widget = right-column wrapper (div.w-full) holding the guest quote form's amount input
      const inp = document.querySelector('div.w-full input')
      if (inp) {
        const el = inp.closest('div.w-full')
        el.setAttribute('data-probe', '1'); window.__w = el; p.tagged = true
        p.log.push({ at: Date.now(), e: 'widget tagged', html: el.outerHTML.slice(0, 80) })
      }
    }
  }
  new MutationObserver(tag).observe(document, { childList: true, subtree: true })
})

await page.goto('http://localhost:3000/', { waitUntil: 'domcontentloaded', timeout: 120000 })
await page.waitForFunction(() => window.__probe && window.__probe.tagged, null, { timeout: 90000 }).catch(() => out.events.push({ t: t(), e: 'widget never tagged' }))
const page2 = await ctx.newPage(); await page2.goto('about:blank')

for (let i = 0; i < 6; i++) {
  await page.waitForTimeout(10000)
  out.events.push({ t: t(), e: 'dispatch blur/hidden/visible/focus' + (i === 2 ? '+offline' : '') + (i === 4 ? '+switch tab' : '') })
  await page.evaluate(() => {
    window.dispatchEvent(new Event('blur'))
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' })
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => true })
    document.dispatchEvent(new Event('visibilitychange'))
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'visible' })
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => false })
    document.dispatchEvent(new Event('visibilitychange'))
    window.dispatchEvent(new Event('focus'))
  })
  if (i === 2) { await ctx.setOffline(true); await page.waitForTimeout(500); await ctx.setOffline(false); await page.evaluate(() => window.dispatchEvent(new Event('online'))) }
  if (i === 4) { await page2.bringToFront(); await page.waitForTimeout(500); await page.bringToFront() }
}
await page.waitForTimeout(12000) // let any slow (~10s) refetch land
out.remount = await page.evaluate(() => ({ ...window.__probe, nodeConnected: window.__w?.isConnected, sameNode: document.querySelector('[data-probe]') === window.__w }))
out.remount.log = out.remount.log.map((x) => ({ t: +((x.at - T0) / 1000).toFixed(1), e: x.e, html: x.html }))
out.meRequests = out.me.filter((x) => x.kind === 'request').length
out.quoteRequestsDuringEvents = out.quote.length
fs.writeFileSync(new URL(`../${label}-me-check.json`, import.meta.url), JSON.stringify(out, null, 2))
console.log(JSON.stringify(out, null, 2))
await browser.close()
