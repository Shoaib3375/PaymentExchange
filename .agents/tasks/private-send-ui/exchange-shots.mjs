// Scratch harness: capture the existing Exchange quote widget (/exchange, client-rendered) with the API mocked,
// plus computed styles of both widgets for a theme comparison. Run from %TEMP%\ps-ui-shots: node exchange-shots.mjs
import { chromium } from 'playwright-core'
import fs from 'fs'

const BASE = 'http://localhost:3417'
const OUT = 'e:/laravel/payments/PaymentExchange/.agents/tasks/private-send-ui/shots'
const cur = (id, code, name, type, rate) => ({
  id, code, name, symbol: code, type, source: 'live', rate_to_base: rate, reserve: 1e6, wallet_id: '', available_for_sell: true,
  available_for_buy: true, show_rate: true, auto_rate_update: true, percent_decrease_for_buy: 0, percent_increase_for_sell: 0,
  add_automatic_rate: 0, decimal_places: 8, min_buy: 1, max_buy: 1e6, buy_fixed_charge: 0, buy_percent_charge: 0, min_sell: 1,
  max_sell: 1e6, sell_fixed_charge: 0, sell_percent_charge: 0, status: 'active', display_code: code, network_label: null,
})
const CURRENCIES = [cur(1, 'USDT-TRX', 'Tether (Tron)', 'stablecoin', 1), cur(2, 'BTC', 'Bitcoin', 'crypto', 65000), cur(3, 'ETH', 'Ethereum', 'crypto', 3200)]
const json = (route, status, body) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) })

const pickStyles = () => {
  const pick = (el) => el && (({ fontFamily, color, backgroundColor, borderRadius, borderColor, borderWidth, fontSize, fontWeight }) => ({ fontFamily, color, backgroundColor, borderRadius, borderColor, borderWidth, fontSize, fontWeight }))(getComputedStyle(el))
  const btns = [...document.querySelectorAll('main button, button')].filter((b) => b.offsetParent)
  const primary = btns.find((b) => /bg-gold|sd-gold|E8B830/.test(b.className + (b.getAttribute('style') || ''))) || btns.find((b) => getComputedStyle(b).backgroundColor.includes('201, 162, 39') || getComputedStyle(b).backgroundColor.includes('232, 184, 48'))
  const input = [...document.querySelectorAll('input')].find((i) => i.offsetParent)
  const h = document.querySelector('h1, h2')
  const cards = [...document.querySelectorAll('div')].filter((d) => /rounded-2xl|rounded-xl/.test(d.className) && d.offsetWidth > 300)
  return { body: pick(document.body), heading: pick(h), card: pick(cards[0]), input: pick(input), primaryButton: pick(primary) }
}

const browser = await chromium.launch({ executablePath: 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', headless: true })
for (const [view, vp] of [['desktop', { width: 1280, height: 900 }], ['mobile', { width: 390, height: 844 }]]) {
  const ctx = await browser.newContext({ viewport: vp, deviceScaleFactor: view === 'mobile' ? 2 : 1 })
  await ctx.addCookies([{ name: 'auth_token', value: 'harness-only', domain: 'localhost', path: '/' }])
  const page = await ctx.newPage()
  await page.route('**/api/v1/**', async (route) => {
    const path = new URL(route.request().url()).pathname.replace('/api/v1', '')
    if (path === '/me') return json(route, 200, { user: { id: 1, name: 'Test User', email: 't@example.com' }, data: { id: 1, name: 'Test User', email: 't@example.com' } })
    if (path === '/private-send/assets') return json(route, 200, { data: [{ asset: 'USDT', network: 'TRX', display_name: 'Tether (Tron)', min_receive: '5', max_receive: '100000', memo: 'none' }], meta: { mode: 'mock', create_enabled: true, guests_enabled: true, fee_warn_percent: '5', fee_block_percent: '15', quote_ttl_seconds: 120, notice: '' } })
    if (path === '/currencies') return json(route, 200, { data: CURRENCIES })
    return json(route, 200, { data: [] })
  })
  await page.goto(`${BASE}/exchange`, { timeout: 120000 })
  await page.waitForTimeout(6000)
  await page.screenshot({ path: `${OUT}/30-exchange-widget-${view}.png`, fullPage: true })
  fs.writeFileSync(`${OUT}/30-exchange-css-${view}.json`, JSON.stringify(await page.evaluate(pickStyles), null, 2))
  await page.goto(`${BASE}/private-send`, { timeout: 120000 })
  await page.getByLabel('Recipient gets').waitFor()
  fs.writeFileSync(`${OUT}/30-privatesend-css-${view}.json`, JSON.stringify(await page.evaluate(pickStyles), null, 2))
  await ctx.close()
}
await browser.close()
console.log('done')
