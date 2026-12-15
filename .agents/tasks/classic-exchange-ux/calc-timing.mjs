// Measures keystroke -> "You'll receive" latency in the authenticated Classic Exchange.
// Usage: node calc-timing.mjs <label> [runs]
// Requires: frontend on :3000, backend on :8000, seeded customer@example.com / password123 (local dev DB only).
import { spawn } from 'node:child_process'
import { mkdtempSync } from 'node:fs'
import { tmpdir } from 'node:os'
import path from 'node:path'

const label = process.argv[2] || 'run'
const RUNS = Number(process.argv[3] || 4)
const BASE = process.env.SHOOT_BASE || 'http://127.0.0.1:3000'
const CHROME = 'C:/Program Files/Google/Chrome/Application/chrome.exe'
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

const profile = mkdtempSync(path.join(tmpdir(), 'cdp-'))
const chrome = spawn(CHROME, ['--headless=new', '--remote-debugging-port=9334', `--user-data-dir=${profile}`, '--no-first-run', 'about:blank'], { stdio: 'ignore' })
let ws, id = 0
const pending = new Map()
let opened
for (let i = 0; i < 40 && !ws; i++) {
  try {
    const page = (await (await fetch('http://127.0.0.1:9334/json')).json()).find((t) => t.type === 'page')
    if (page) { ws = new WebSocket(page.webSocketDebuggerUrl); opened = new Promise((r) => (ws.onopen = r)); break }
  } catch {}
  await sleep(250)
}
await opened
ws.onmessage = (m) => { const d = JSON.parse(m.data); if (d.id && pending.has(d.id)) { pending.get(d.id)(d); pending.delete(d.id) } }
const send = (method, params = {}) => new Promise((res) => { const i = ++id; pending.set(i, res); ws.send(JSON.stringify({ id: i, method, params })) })
const evalJs = async (expression) => (await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true })).result?.result?.value

await send('Page.enable'); await send('Runtime.enable'); await send('Network.enable')
await send('Emulation.setDeviceMetricsOverride', { width: 1280, height: 900, deviceScaleFactor: 1, mobile: false })
const lr = await fetch('http://127.0.0.1:8000/api/v1/auth/login', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ login: 'customer@example.com', password: 'password123' }) })
const tok = (await lr.json()).token
console.log('login', lr.status, !!tok)
await send('Network.setCookie', { name: 'auth_token', value: tok, url: BASE, path: '/', httpOnly: true, sameSite: 'Lax' })
await send('Page.navigate', { url: `${BASE}/auth` })
await sleep(5000)
await evalJs(`localStorage.setItem('auth_token', ${JSON.stringify(tok)})`)
await send('Page.navigate', { url: `${BASE}/exchange` })

let ready = false
for (let i = 0; i < 120 && !ready; i++) {
  await sleep(1500)
  await evalJs(`(()=>{const t=[...document.querySelectorAll('button[role=tab]')].find(x=>x.textContent.trim().startsWith('Classic Exchange'));if(t&&t.getAttribute('aria-selected')!=='true')t.click()})()`)
  ready = await evalJs(`!!document.querySelector('button[data-side=send][aria-label*="(BDT)"]')`)
}
console.log('wizard ready', ready)
if (!ready) {
  console.log(await evalJs(`location.href + ' | ' + [...document.querySelectorAll('button[role=tab]')].map(t=>t.textContent+':'+t.getAttribute('aria-selected')).join(',') + ' | sendRows=' + document.querySelectorAll('button[data-side=send]').length + ' | ' + document.body.innerText.slice(0, 600)`))
  ws.close(); chrome.kill(); process.exit(1)
}
await evalJs(`document.querySelector('button[data-side=send][aria-label*="(BDT)"]').click()`)
await sleep(500)
await evalJs(`document.querySelector('button[data-side=receive][aria-label*="(USD-VOLET)"]').click()`)
await sleep(800)

const amounts = ['1000', '2500', '1234', '5000', '777', '3210']
const results = []
for (let r = 0; r < RUNS; r++) {
  const amt = amounts[r % amounts.length]
  await evalJs(`(()=>{const i=document.getElementById('amount-send');i.focus();i.select();performance.clearResourceTimings()})()`)
  await send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Backspace', code: 'Backspace', windowsVirtualKeyCode: 8 })
  await send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Backspace', code: 'Backspace', windowsVirtualKeyCode: 8 })
  for (const ch of amt) { await send('Input.insertText', { text: ch }); await sleep(90) }
  const t = await evalJs(`new Promise((res)=>{const t0=performance.now();let first=null,firstVal=null;const tick=()=>{const v=document.getElementById('amount-receive')?.value||'';const now=performance.now()-t0;if(v&&first===null){first=now;firstVal=v}
    const calcs=performance.getEntriesByType('resource').filter(e=>e.name.includes('/exchange/calculate'));
    const confirmed=document.getElementById('amount-receive')?.dataset.state==='confirmed'||(!document.querySelector('#amount-receive ~ svg.animate-spin')&&!!v&&calcs.length>0&&calcs.every(c=>c.responseEnd>0));
    if((confirmed&&first!==null)||now>90000){res({firstShownMs:Math.round(first??-1),firstVal,confirmedMs:Math.round(now),finalVal:v,requests:calcs.map(c=>Math.round(c.duration))})}else setTimeout(tick,20)};tick()})`)
  console.log(label, amt, JSON.stringify(t))
  results.push(t)
  await sleep(1500)
}
const avg = (k) => Math.round(results.reduce((s, x) => s + x[k], 0) / results.length)
console.log(label, 'avg firstShownMs', avg('firstShownMs'), 'avg confirmedMs', avg('confirmedMs'))
ws.close(); chrome.kill()
process.exit(0)
