// Usage: node shoot.js <prefix> [baseUrl]   e.g. node shoot.js before
// Requires playwright-core from ../pw (installed outside the project). Uses system Chrome.
// Does not click "Create order"; stops before any provider order is created.
const path = require('path')
const fs = require('fs')
const { chromium } = require(path.join(__dirname, '..', 'pw', 'node_modules', 'playwright-core'))

const prefix = process.argv[2] || 'before'
const base = process.argv[3] || 'http://localhost:3000'
const widths = [1280, 768, 390]
const chrome = ['C:/Program Files/Google/Chrome/Application/chrome.exe', 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'].find(fs.existsSync)

async function pick(page, side, ticker) {
  await page.getByRole('button', { name: side === 'sell' ? /coin to send|Select coin/ : /coin to receive|Select coin/ }).first().click()
  await page.getByPlaceholder('Search by name or ticker').fill(ticker)
  await page.waitForTimeout(600)
  const dlg = page.locator('[role=dialog], body').first()
  await dlg.locator('button', { hasText: new RegExp('^\\s*' + ticker, 'i') }).first().click()
}

;(async () => {
  const browser = await chromium.launch({ executablePath: chrome, headless: true })
  const log = []
  for (const w of widths) {
    const ctx = await browser.newContext({ viewport: { width: w, height: 900 } })
    const page = await ctx.newPage()
    const shot = async (step) => {
      const f = path.join(__dirname, `${prefix}-${step}-${w}.png`)
      const a = page.getByLabel('Amount to send'); if (await a.count()) { await a.scrollIntoViewIfNeeded({ timeout: 3000 }).catch(() => {}); await page.evaluate(() => window.scrollBy(0, -150)) } else { await page.evaluate(() => window.scrollTo(0, 0)) }; await page.screenshot({ path: f })
      log.push(path.basename(f))
    }
    try {
      await page.goto(base + '/', { waitUntil: 'networkidle' })
      const live = page.getByRole('tab', { name: /Live Exchange/ })
      if (await live.count()) await live.first().click()
      await page.getByLabel('Amount to send').waitFor({ timeout: 20000 })
      await page.getByLabel('Amount to send').scrollIntoViewIfNeeded()
      await page.getByLabel('Amount to send').fill(process.env.AMT || '1')
      await page.waitForTimeout(2500)
      await shot('select')
      // Quote step (calls POST /quotes only; no order is created)
      await page.getByRole('button', { name: /Get live quote/ }).click()
      await page.waitForTimeout(6000)
      await shot('quote')
      const accept = page.getByRole('button', { name: /Accept|Continue|Next/ }).first()
      if (await accept.count()) {
        await accept.click()
        await page.waitForTimeout(2500)
        await shot('confirm')
      }
    } catch (e) {
      log.push(`ERROR@${w}: ${e.message.split('\n')[0]}`)
      await page.screenshot({ path: path.join(__dirname, `${prefix}-error-${w}.png`), fullPage: false }).catch(() => {})
    }
    await ctx.close()
  }
  await browser.close()
  console.log(log.join('\n'))
})()


