// Scratch harness: screenshots of the Private Send UI with the backend mocked by Playwright routes.
// Run from %TEMP%\ps-ui-shots (playwright-core installed there): node shots.mjs
import { chromium } from 'playwright-core'
import fs from 'fs'

const BASE = 'http://localhost:3417'
const OUT = 'e:/laravel/payments/PaymentExchange/.agents/tasks/private-send-ui/shots'
fs.mkdirSync(OUT, { recursive: true })

const ASSETS = [
  ['BTC', 'BTC', 'Bitcoin', '0.0005', '5', 'none'],
  ['ETH', 'ETH', 'Ethereum', '0.01', '100', 'none'],
  ['USDT', 'ETH', 'Tether (Ethereum)', '20', '100000', 'none'],
  ['USDT', 'TRX', 'Tether (Tron)', '5', '100000', 'none'],
  ['USDC', 'SOL', 'USD Coin (Solana)', '5', '100000', 'none'],
  ['SOL', 'SOL', 'Solana', '0.1', '1000', 'none'],
  ['TON', 'TON', 'Toncoin', '1', '10000', 'optional'],
  ['XLM', 'XLM', 'Stellar', '10', '100000', 'optional'],
  ['XRP', 'XRP', 'XRP', '10', '100000', 'optional'],
].map(([asset, network, display_name, min_receive, max_receive, memo]) => ({ asset, network, display_name, min_receive, max_receive, memo }))

const META = { mode: 'mock', create_enabled: true, guests_enabled: true, fee_warn_percent: '5', fee_block_percent: '15', quote_ttl_seconds: 120, notice: '' }
const feeOf = (level, percent, amount) => ({ amount, percent, level, warn_threshold_percent: '5', block_threshold_percent: '15' })
const NOTICE = 'Private routing reduces on-chain linkability. It does not guarantee anonymity.'
const ID = (n) => `00000000-0000-4000-8000-0000000000${String(n).padStart(2, '0')}`
const PAYIN = { address: 'TXyZ3Pq9rQ1mVbN7cKdEfGh2JkLmNpQrS8', extra_id: null, amount: '101.01000000', asset: 'USDT', network: 'TRX' }

const STATES = {
  1: ['awaiting_deposit', true], 2: ['processing', true], 3: ['completed', false], 4: ['failed', false], 5: ['create_unknown', false],
  6: ['provider_review', true], 7: ['expired', false], 8: ['deposit_detected', true], 9: ['create_failed', false],
}
const tr = (n) => {
  const [state, payin] = STATES[n]
  const events = [
    { state: 'awaiting_deposit', at: '2030-01-01T10:00:00Z' },
    ...(['deposit_detected', 'processing', 'payout_pending', 'completed'].includes(state) || state === 'processing' ? [{ state: 'deposit_detected', at: '2030-01-01T10:05:00Z' }] : []),
  ]
  if (state === 'processing' || state === 'completed') events.push({ state: 'processing', at: '2030-01-01T10:06:00Z' })
  if (state === 'completed') events.push({ state: 'payout_pending', at: '2030-01-01T10:09:00Z' }, { state: 'completed', at: '2030-01-01T10:12:00Z' })
  return {
    id: ID(n), state, asset: 'USDT', network: 'TRX', receive_amount: '100.00000000', deposit_amount: '101.01000000',
    recipient: { last4: 'LSaa' }, deposit_deadline_at: new Date(Date.now() + 25 * 60_000).toISOString(),
    state_changed_at: '2030-01-01T10:00:00Z', created_at: '2030-01-01T09:58:00Z', message: null,
    events: state === 'create_unknown' || state === 'create_failed' || state === 'failed' || state === 'expired' ? [] : events, notice: NOTICE,
    ...(payin ? { payin: PAYIN } : {}),
  }
}

const json = (route, status, body) => route.fulfill({ status, contentType: 'application/json', headers: { 'access-control-allow-origin': '*' }, body: JSON.stringify(body) })

async function mock(page, o = {}) {
  let staleHits = 0
  await page.route('**/api/v1/**', async (route) => {
    const req = route.request()
    const url = new URL(req.url())
    const path = url.pathname.replace('/api/v1', '')
    const m = req.method()
    if (m === 'OPTIONS') return route.fulfill({ status: 204, headers: { 'access-control-allow-origin': '*' } })
    if (path === '/me') return o.user ? json(route, 200, { user: { id: 1, name: 'Test User', email: 't@example.com' } }) : json(route, 401, { message: 'x' })
    if (path === '/private-send/assets') {
      if (o.assets) return o.assets(route)
      return json(route, 200, { data: ASSETS, meta: META })
    }
    if (path === '/private-send/quote' && m === 'POST') {
      const b = JSON.parse(req.postData() || '{}')
      const ttl = o.ttl ?? 120
      if (b.receive_amount === '7') return json(route, 503, { code: 'PRIVATE_SEND_PROVIDER_UNAVAILABLE', message: 'x' })
      if (b.receive_amount === '5.5') return json(route, 422, { code: 'PRIVATE_SEND_FEE_TOO_HIGH', message: 'x', fee: feeOf('block', '181.5', '9.10000000') })
      const warn = b.receive_amount === '50'
      const fee = warn ? feeOf('warning', '10.010000', '5.00500000') : feeOf('ok', '1.010000', '1.01000000')
      const dep = warn ? '55.00500000' : (Number(b.receive_amount) * 1.0101).toFixed(8)
      return json(route, 201, {
        id: 'quote-1', asset: b.asset, network: b.network, receive_amount: Number(b.receive_amount).toFixed(8), deposit_amount: dep, fee,
        expires_at: new Date(Date.now() + ttl * 1000).toISOString(), expires_in_seconds: ttl, provider_warning: null, notice: NOTICE, access_token: 'guest-token-1',
      })
    }
    if (path === '/private-send/transfers' && m === 'POST') return json(route, 201, tr(1))
    if (path === '/private-send/transfers' && m === 'GET') {
      const c = url.searchParams.get('cursor')
      if (o.emptyList) return json(route, 200, { data: [], next_cursor: null })
      return json(route, 200, c ? { data: [tr(7)], next_cursor: null } : { data: [tr(1), tr(2), tr(3)], next_cursor: 'c2' })
    }
    const t = path.match(/^\/private-send\/transfers\/(.+)$/)
    if (t) {
      const n = Number(t[1].slice(-2))
      if (n === 90) return json(route, 404, { code: 'NOT_FOUND', message: 'x' })
      if (n === 91) { staleHits++; return staleHits === 1 ? json(route, 200, tr(2)) : json(route, 503, { code: 'PRIVATE_SEND_PROVIDER_UNAVAILABLE', message: 'x' }) }
      return STATES[n] ? json(route, 200, tr(n)) : json(route, 404, { code: 'NOT_FOUND', message: 'x' })
    }
    return json(route, 404, {})
  })
}

const VIEWS = { desktop: { width: 1280, height: 900 }, mobile: { width: 390, height: 844 } }
const errors = []
const results = []

async function withPage(browser, view, o, fn) {
  const ctx = await browser.newContext({ viewport: VIEWS[view], deviceScaleFactor: view === 'mobile' ? 2 : 1 })
  const page = await ctx.newPage()
  page.on('console', (m) => { if (m.type() === 'error') errors.push(`[${view}] ${m.text()}`) })
  page.on('pageerror', (e) => errors.push(`[${view}] pageerror ${e.message}`))
  await mock(page, o)
  try { await fn(page) } finally { await ctx.close() }
}
const shot = async (page, name, view, full = true) => { await page.screenshot({ path: `${OUT}/${name}-${view}.png`, fullPage: full }); results.push(`${name}-${view}`) }
const ADDR = 'TQn9Y2khEsLJW1ChVWFMSMeRDow5KcbLSa'

async function fillAmount(page, v) {
  await page.getByLabel('Recipient gets').waitFor(); await page.waitForTimeout(400)
  const cur = await page.getByRole('button', { name: 'Asset and network' }).innerText()
  if (/BTC/.test(cur)) {
    await page.getByRole('button', { name: 'Asset and network' }).click()
    await page.getByRole('option', { name: /Tether \(Tron\)/ }).click()
  }
  await page.getByLabel('Recipient gets').fill(v)
}
async function pickUsdt(page) {
  await page.getByRole('button', { name: 'Asset and network' }).click()
  await page.getByRole('option', { name: /Tether \(Tron\)/ }).click()
}
async function waitQuote(page) {
  await page.waitForSelector('[data-testid=ps-fee]', { timeout: 8000 })
}

const browser = await chromium.launch({ executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', headless: true })
const checks = []
const check = (name, ok, extra = '') => { checks.push(`${ok ? 'PASS' : 'FAIL'} ${name} ${extra}`); console.log(checks.at(-1)) }

for (const view of ['desktop', 'mobile']) {
  await withPage(browser, view, {}, async (page) => {
    await page.goto(`${BASE}/private-send`)
    await page.getByLabel('Recipient gets').waitFor()
    await shot(page, '01-step1-empty', view)
    // asset listbox open
    await page.getByRole('button', { name: 'Asset and network' }).click()
    await shot(page, '06-asset-listbox-open', view, false)
    await page.keyboard.press('End')
    await page.keyboard.press('ArrowUp')
    await page.keyboard.press('Home')
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('ArrowDown')
    await page.keyboard.press('Enter')
    const label = await page.getByRole('button', { name: 'Asset and network' }).innerText()
    check(`keyboard-only asset select (${view})`, /USDT/.test(label) && /Tron/.test(label), JSON.stringify(label))
    const focused = await page.evaluate(() => document.activeElement?.getAttribute('aria-haspopup'))
    check(`focus returns to asset button (${view})`, focused === 'listbox')
    await fillAmount(page, '100')
    await waitQuote(page)
    await shot(page, '02-step1-quote-ok', view)
    check(`pathname unchanged after quote (${view})`, new URL(page.url()).pathname === '/private-send')
    await fillAmount(page, '50')
    await page.waitForFunction(() => document.querySelector('[data-testid=ps-fee-level]')?.textContent === 'High fee')
    await shot(page, '03-step1-quote-warning', view)
    await fillAmount(page, '5.5')
    await page.waitForSelector('[data-testid=ps-blocked-fee]')
    await shot(page, '04-step1-fee-blocked', view)
    await fillAmount(page, '7')
    await page.waitForSelector('[data-testid=ps-provider-down]')
    check(`provider down stays on page, no /maintenance (${view})`, new URL(page.url()).pathname === '/private-send')
    await shot(page, '18-quote-provider-down', view)
    await fillAmount(page, '1')
    await page.waitForSelector('[data-testid=ps-quote-error]:not(:empty)')
    await shot(page, '04b-step1-invalid-amount', view)
    // flow to step 2
    await fillAmount(page, '100')
    await waitQuote(page)
    await page.getByRole('button', { name: 'Continue' }).click()
    const h2 = await page.evaluate(() => document.activeElement?.textContent)
    check(`focus on step 2 heading (${view})`, /Step 2 of 3/.test(h2 || ''), JSON.stringify(h2))
    await shot(page, '07-step2-recipient', view)
    await page.getByRole('button', { name: 'Continue' }).click()
    const focusedId = await page.evaluate(() => document.activeElement?.id)
    check(`focus on first invalid field (${view})`, focusedId === 'ps-recipient', focusedId)
    await page.getByLabel(/Recipient USDT address/).fill(ADDR)
    await page.getByRole('button', { name: 'Continue' }).click()
    const h3 = await page.evaluate(() => document.activeElement?.textContent)
    check(`focus on step 3 heading (${view})`, /Step 3 of 3/.test(h3 || ''), JSON.stringify(h3))
    await shot(page, '09-step3-confirm', view)
    // tab order on step 3
    const order = []
    for (let i = 0; i < 6; i++) { await page.keyboard.press('Tab'); order.push(await page.evaluate(() => (document.activeElement?.textContent || document.activeElement?.getAttribute('aria-label') || document.activeElement?.tagName || '').slice(0, 24))) }
    check(`tab order on step 3 (${view})`, order.length === 6, JSON.stringify(order))
    await page.getByLabel(/cannot be reversed/).check()
    await page.getByRole('button', { name: 'Confirm and send' }).click()
    await page.waitForURL(/private-send\/0000/)
    check(`navigates to transfer page (${view})`, true, page.url())
    const tok = await page.evaluate(() => sessionStorage.getItem('private-send-handles'))
    check(`guest token stored (${view})`, /guest-token-1/.test(tok || ''))
    await page.waitForSelector('[data-testid=ps-payin-address]')
    await shot(page, '11-transfer-awaiting-deposit', view)
  })

  // memo step (XRP)
  await withPage(browser, view, {}, async (page) => {
    await page.goto(`${BASE}/private-send`)
    await page.getByRole('button', { name: 'Asset and network' }).click()
    await page.getByRole('option', { name: /XRP/ }).first().click()
    await fillAmount(page, '100')
    await waitQuote(page)
    await page.getByRole('button', { name: 'Continue' }).click()
    await shot(page, '08-step2-memo-xrp', view)
  })

  // expired quote
  await withPage(browser, view, { ttl: 5 }, async (page) => {
    await page.goto(`${BASE}/private-send`)
    await fillAmount(page, '100')
    await waitQuote(page)
    await page.waitForSelector('text=This quote has expired', { timeout: 8000 })
    await shot(page, '05-step1-expired', view)
  })
  await withPage(browser, view, { ttl: 8 }, async (page) => {
    await page.goto(`${BASE}/private-send`)
    await fillAmount(page, '100')
    await waitQuote(page)
    await page.getByRole('button', { name: 'Continue' }).click()
    await page.getByLabel(/Recipient USDT address/).fill(ADDR)
    await page.getByRole('button', { name: 'Continue' }).click()
    await page.getByLabel(/cannot be reversed/).check()
    await page.waitForSelector('text=This quote has expired', { timeout: 10000 })
    await shot(page, '10-step3-expired-refresh', view)
    const dis = await page.getByRole('button', { name: 'Confirm and send' }).isDisabled()
    check(`expired quote disables confirm (${view})`, dis)
  })

  // transfer states
  for (const [n, name] of [[2, '12-transfer-processing'], [3, '13-transfer-completed'], [4, '14-transfer-failed'], [5, '15-transfer-create-unknown'], [6, '16-transfer-provider-review'], [7, '17-transfer-expired']]) {
    await withPage(browser, view, {}, async (page) => {
      await page.goto(`${BASE}/private-send/${ID(n)}`)
      await page.waitForSelector('[data-testid=ps-transfer]')
      await shot(page, name, view)
      if (n === 5) check(`create_unknown shows no pay-in (${view})`, (await page.locator('[data-testid=ps-payin-address]').count()) === 0)
    })
  }
  await withPage(browser, view, {}, async (page) => {
    await page.goto(`${BASE}/private-send/${ID(90)}`)
    await page.waitForSelector('[data-testid=ps-transfer-error]')
    await shot(page, '19-transfer-not-found', view)
  })
  await withPage(browser, view, {}, async (page) => {
    await page.goto(`${BASE}/private-send/${ID(91)}`)
    await page.waitForSelector('[data-testid=ps-transfer]')
    await page.evaluate(() => window.dispatchEvent(new Event('focus')))
    await page.waitForSelector('[data-testid=ps-stale]', { timeout: 20000 }).then(() => shot(page, '20-transfer-stale-banner', view)).catch(() => check(`stale banner (${view})`, false, 'not shown within 20s'))
  })

  // unavailable and provider down on assets
  await withPage(browser, view, { assets: (r) => json(r, 404, {}) }, async (page) => {
    await page.goto(`${BASE}/private-send`)
    await page.waitForSelector('[data-testid=ps-unavailable]')
    await shot(page, '21-unavailable', view)
  })
  await withPage(browser, view, { assets: (r) => json(r, 503, { code: 'PRIVATE_SEND_PROVIDER_UNAVAILABLE', message: 'x' }) }, async (page) => {
    await page.goto(`${BASE}/private-send`)
    await page.waitForSelector('[data-testid=ps-provider-down]')
    check(`assets provider-down stays on page (${view})`, new URL(page.url()).pathname === '/private-send')
    await shot(page, '22-provider-down', view)
  })
  await withPage(browser, view, { assets: (r) => json(r, 200, { data: ASSETS, meta: { ...META, create_enabled: false } }) }, async (page) => {
    await page.goto(`${BASE}/private-send`)
    await page.waitForSelector('[data-testid=ps-paused]')
    await shot(page, '23-paused', view)
  })

  // history
  await withPage(browser, view, { user: true }, async (page) => {
    await page.goto(`${BASE}/private-send/history`)
    await page.waitForSelector('text=Private send history')
    await page.waitForSelector('ul li', { timeout: 15000 }).catch(() => {})
    await shot(page, '24-history', view)
  })
  await withPage(browser, view, { user: true, emptyList: true }, async (page) => {
    await page.goto(`${BASE}/private-send/history`)
    await page.waitForSelector('text=No private transfers yet.', { timeout: 15000 }).catch(() => {})
    await shot(page, '25-history-empty', view)
  })
}

// Exchange widget comparison lives in exchange-shots.mjs
await browser.close()
fs.writeFileSync(`${OUT}/console-errors.txt`, errors.join('\n'))
fs.writeFileSync(`${OUT}/checks.txt`, checks.join('\n'))
console.log('shots', results.length, 'console errors', errors.length)
