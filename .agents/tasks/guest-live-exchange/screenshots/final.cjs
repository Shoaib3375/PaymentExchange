// Final verification: viewport shots + layout assertions. POST /guest/orders and GET /guest/orders/* are MOCKED
// (page.route) so no real provider order is created; quotes are real.
const path = require('path'), fs = require('fs')
const { chromium } = require(path.join(__dirname, '..', 'pw', 'node_modules', 'playwright-core'))
const chrome = ['C:/Program Files/Google/Chrome/Application/chrome.exe','C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find(fs.existsSync)
const results = []

async function assertLayout(page, label) {
  const r = await page.evaluate(() => {
    const out = { hOverflowDoc: document.documentElement.scrollWidth > document.documentElement.clientWidth, clipped: [], overlaps: [] }
    const rows = [...document.querySelectorAll('[data-testid="provider-row"], [data-provider-row], [role="radio"], [role="radiogroup"] > *')]
    out.rowCount = rows.length
    rows.forEach((el, i) => {
      if (el.scrollWidth > el.clientWidth + 1) out.clipped.push(i + ':' + (el.textContent || '').slice(0, 30))
    })
    // descendants overflowing their row's box
    rows.forEach((el, i) => {
      const rb = el.getBoundingClientRect()
      el.querySelectorAll('*').forEach(c => {
        const cb = c.getBoundingClientRect()
        if (cb.width && (cb.right > rb.right + 1 || cb.left < rb.left - 1)) out.clipped.push('child-out:' + i + ':' + (c.textContent || '').slice(0, 20))
      })
    })
    for (let i = 0; i < rows.length; i++) for (let j = i + 1; j < rows.length; j++) {
      const a = rows[i].getBoundingClientRect(), b = rows[j].getBoundingClientRect()
      if (!rows[i].contains(rows[j]) && !rows[j].contains(rows[i]) && a.left < b.right - 1 && b.left < a.right - 1 && a.top < b.bottom - 1 && b.top < a.bottom - 1) out.overlaps.push(i + 'x' + j)
    }
    return out
  })
  results.push({ label, ...r })
}

;(async () => {
  const browser = await chromium.launch({ executablePath: chrome, headless: true })
  for (const w of [1280, 768, 390]) {
    const h = w === 1280 ? 900 : w === 768 ? 1024 : 844
    const ctx = await browser.newContext({ viewport: { width: w, height: h } })
    const page = await ctx.newPage()
    const mockOrder = {
      order_id: '22222222-2222-2222-2222-222222222222', sell_asset: 'BTC', buy_asset: 'ETH-ERC20', sell_amount: '0.005', buy_amount: '0.17', fee_amount: '0', rate: '35.7',
      status: 'awaiting_deposit', provider: 'fixedfloat', is_guest: true, events: [], created_at: new Date().toISOString(), quote_id: 'x',
      deposit_instructions: { address: 'bc1qmockmockmockmockmockmockmockmock0xyz', asset: 'BTC', network: null, amount: '0.005', memo: null }
    }
    await page.route('**/api/v1/guest/orders', r => r.request().method() === 'POST' ? r.fulfill({ status: 201, contentType: 'application/json', body: JSON.stringify({ ...mockOrder, guest_token: 'a'.repeat(40) }) }) : r.continue())
    await page.route('**/api/v1/guest/orders/*', r => r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(mockOrder) }))
    const shot = async (step, scrollTo) => {
      if (scrollTo) { await scrollTo.scrollIntoViewIfNeeded().catch(() => {}); await page.evaluate(() => window.scrollBy(0, -80)) }
      await page.screenshot({ path: path.join(__dirname, `after-${step}-${w}.png`) })
    }
    try {
      await page.goto('http://localhost:3000/', { waitUntil: 'networkidle' })
      const live = page.getByRole('tab', { name: /Live Exchange/ }); if (await live.count()) await live.first().click()
      const amt = page.getByLabel('Amount to send'); await amt.waitFor({ timeout: 20000 })
      await amt.fill('0.005'); await page.waitForTimeout(2500)
      await shot('select', amt)
      await page.getByRole('button', { name: /Get live quote/ }).click()
      const hd = page.getByRole('heading', { name: 'Choose your provider' }); await hd.waitFor({ timeout: 30000 }); await page.waitForTimeout(800)
      await shot('quote', hd)
      await assertLayout(page, `quote-${w}`)
      await page.evaluate(() => window.scrollBy(0, 500)); await page.screenshot({ path: path.join(__dirname, `after-quote-b-${w}.png`) })
      await page.getByRole('button', { name: /Continue with/ }).click()
      const ch = page.getByRole('heading', { name: 'Confirm your order' }); await ch.waitFor({ timeout: 15000 })
      await shot('confirm', ch)
      await page.evaluate(() => window.scrollBy(0, 600)); await page.screenshot({ path: path.join(__dirname, `after-confirm-b-${w}.png`) })
      // fill address & submit (mocked)
      const addr = page.getByLabel(/address/i).first()
      await addr.fill('0x71C7656EC7ab88b098defB751B7401B5f6d8976F')
      await page.waitForTimeout(300)
      const create = page.getByRole('button', { name: /Create order/ })
      results.push({ label: `create-enabled-${w}`, enabled: await create.isEnabled() })
      await create.click()
      await page.waitForTimeout(2000)
      await page.evaluate(() => window.scrollTo(0, 0))
      const dh = page.getByText(/Send exactly/i).first()
      results.push({ label: `deposit-visible-${w}`, visible: await dh.isVisible().catch(() => false) })
      await shot('deposit', dh)
      await page.evaluate(() => window.scrollBy(0, 600)); await page.screenshot({ path: path.join(__dirname, `after-deposit-b-${w}.png`) })
    } catch (e) {
      results.push({ label: `ERROR-${w}`, msg: e.message.split('\n')[0] })
      await page.screenshot({ path: path.join(__dirname, `after-error-${w}.png`) }).catch(() => {})
    }
    await ctx.close()
  }
  await browser.close()
  console.log(JSON.stringify(results, null, 1))
})()
