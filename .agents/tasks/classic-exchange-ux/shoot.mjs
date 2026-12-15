// Audit screenshot helper (Node 22, no deps). Drives headless Chrome through CDP.
// Usage: node shoot.mjs <prefix: before|after>
// Requires: frontend on :3000, backend on :8000, seeded customer@example.com / password123 (local dev DB only).
import { spawn } from 'node:child_process'
import { writeFileSync, mkdirSync, mkdtempSync } from 'node:fs'
import { tmpdir } from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const prefix = process.argv[2] || 'before'
// argv[3]: 'classic' (default) or 'live' — which exchange tab to capture
const TAB = process.argv[3] === 'live' ? 'Live Exchange' : 'Classic Exchange'
const TAG = TAB.startsWith('Live') ? 'live' : 'classic'
const here = path.dirname(fileURLToPath(import.meta.url))
const outDir = path.join(here, 'screenshots')
mkdirSync(outDir, { recursive: true })
const BASE = process.env.SHOOT_BASE || 'http://localhost:3000'
const CHROME = 'C:/Program Files/Google/Chrome/Application/chrome.exe'
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

const profile = mkdtempSync(path.join(tmpdir(), 'cdp-'))
const chrome = spawn(CHROME, ['--headless=new', '--remote-debugging-port=9333', `--user-data-dir=${profile}`, '--no-first-run', '--hide-scrollbars=false', 'about:blank'], { stdio: 'ignore' })
let ws, id = 0
const pending = new Map()
async function connect() {
  for (let i = 0; i < 40; i++) {
    try {
      const list = await (await fetch('http://127.0.0.1:9333/json')).json()
      const page = list.find((t) => t.type === 'page')
      if (page) { ws = new WebSocket(page.webSocketDebuggerUrl); break }
    } catch {}
    await sleep(250)
  }
  await new Promise((r) => (ws.onopen = r))
  ws.onmessage = (m) => { const d = JSON.parse(m.data); if (d.id && pending.has(d.id)) { pending.get(d.id)(d); pending.delete(d.id) } }
}
const send = (method, params = {}) => new Promise((res) => { const i = ++id; pending.set(i, res); ws.send(JSON.stringify({ id: i, method, params })) })
const evalJs = async (expression) => (await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true })).result?.result?.value
const nav = async (url, wait = 2500) => { await send('Page.navigate', { url }); await sleep(wait) }
async function shot(name, full = false) {
  let clip
  if (full) {
    const m = (await send('Page.getLayoutMetrics')).result
    const h = Math.min(Math.ceil(m.cssContentSize.height), 4000)
    clip = { x: 0, y: 0, width: m.cssContentSize.width, height: h, scale: 1 }
  }
  const r = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: !!full, ...(clip ? { clip } : {}) })
  writeFileSync(path.join(outDir, `${prefix}-${name}.png`), Buffer.from(r.result.data, 'base64'))
  console.log('saved', `${prefix}-${name}.png`)
}
const clickText = (sel, text) => evalJs(`(()=>{const e=[...document.querySelectorAll(${JSON.stringify(sel)})].find(x=>x.textContent.trim().startsWith(${JSON.stringify(text)}));if(e){e.click();return true}return false})()`)

await connect()
await send('Page.enable'); await send('Runtime.enable')
const sizes = { desktop: [1280, 900, false], mobile: [390, 844, true] }
await nav(`${BASE}/auth`, 3000)
const lr = await fetch('http://localhost:8000/api/v1/auth/login',{method:'POST',headers:{'Content-Type':'application/json',Accept:'application/json'},body:JSON.stringify({login:'customer@example.com',password:'password123'})})
const tok = (await lr.json()).token
console.log('login', lr.status, !!tok)
await nav(BASE + '/auth', 4000)
console.log('ls', await evalJs(`localStorage.setItem('auth_token', ${JSON.stringify(tok)}); localStorage.getItem('auth_token') ? 'set' : 'missing'`))
await send('Network.enable')
console.log('cookie', JSON.stringify((await send('Network.setCookie',{name:'auth_token',value:tok,url:BASE,path:'/',httpOnly:true,sameSite:'Lax'})).result))

for (const [label, [w, h, mobile]] of Object.entries(sizes)) {
  await send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile })
  for (const [pageName, url] of [['home', `${BASE}/`], ['exchange', `${BASE}/exchange`]]) {
    await nav(url, 3000)
    // /currencies is ~1MB / 12-45s on this stack; wait for hydration, then retry the tab click
    let ok = false
    for (let i = 0; i < 60 && !ok; i++) {
      await clickText('button[role=tab]', TAB)
      await sleep(1500)
      ok = TAG === 'live' ? await evalJs(`/You send/.test(document.body.innerText)`) : await evalJs(`[...document.querySelectorAll('p,h2,h3,span')].some(p=>p.textContent.trim()==='You send') && document.querySelectorAll('button[aria-pressed]').length > 4`)
    }
    console.log(label, pageName, TAG + ' wizard rendered:', ok)
    await sleep(1500)
    await shot(`${pageName}-${TAG}-step1-${label}`)
    await shot(`${pageName}-${TAG}-step1-${label}-full`, true)
    const metrics = await evalJs(`JSON.stringify({
      vw: innerWidth,
      docScrollW: document.documentElement.scrollWidth,
      tabsW: document.querySelector('[role=tablist]')?.getBoundingClientRect().width,
      scrollLists: [...document.querySelectorAll('div')].filter(d=>getComputedStyle(d).overflowY==='auto'&&d.scrollHeight>d.clientHeight).map(d=>({w:d.clientWidth,h:d.clientHeight,sh:d.scrollHeight,cls:d.className.slice(0,60)})),
      headingColors: [...document.querySelectorAll('p')].filter(p=>/Authenticated Exchange|Quick currency/.test(p.textContent)).map(p=>({t:p.textContent.slice(0,30),color:getComputedStyle(p).color})),
      stepLabels: [...document.querySelectorAll('[aria-label^="Step"] span')].map(s=>({t:s.textContent,display:getComputedStyle(s).display,color:getComputedStyle(s).color})),
      url: location.pathname,
      containers: [...document.querySelectorAll('[role=tablist]')].map(t=>({w:t.getBoundingClientRect().width,x:t.getBoundingClientRect().x})),
      cards: [...document.querySelectorAll('.bg-ink.rounded-xl')].map(c=>{const r=c.getBoundingClientRect();return {x:Math.round(r.x),w:Math.round(r.width),h:Math.round(r.height)}}),
      rows: [...document.querySelectorAll('button[aria-pressed]')].filter(b=>b.className.includes('w-full')).slice(0,3).map(b=>({h:b.getBoundingClientRect().height,t:b.innerText.replace(/\\n/g,' | ')})),
      receiveRowsSample: [...document.querySelectorAll('button[aria-pressed] .font-mono')].slice(0,6).map(e=>e.innerText)
    })`)
    console.log(label, pageName, metrics)
    // select a pair: first receive row (different currency), then screenshot amount area
    if (TAG === 'classic') {
      // after-redesign rows carry data-side="receive"; before-state rows are detected by their inner .grid
      await evalJs(`(()=>{let recv=[...document.querySelectorAll('button[data-side=receive]')];if(!recv.length)recv=[...document.querySelectorAll('button[aria-pressed]')].filter(b=>b.querySelector('.grid'));if(recv[1])recv[1].click();return recv.length})()`)
      await sleep(800)
      await shot(`${pageName}-${TAG}-pair-selected-${label}-full`, true)
      console.log(label, pageName, 'horizontal overflow:', await evalJs(`document.documentElement.scrollWidth > innerWidth`))
    }
  }
}
ws.close(); chrome.kill()
process.exit(0)
