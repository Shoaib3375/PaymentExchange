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

function lum(c){const [r,g,b]=c.map(v=>{v/=255;return v<=0.03928?v/12.92:Math.pow((v+0.055)/1.055,2.4)});return 0.2126*r+0.7152*g+0.0722*b}
for (const [label, [w, h, mobile]] of Object.entries(sizes)) {
  await send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile })
  await nav(`${BASE}/exchange`, 3500)
  for (const [tag, tab] of [['live','Live Exchange'],['classic','Classic Exchange'],['orders','My Orders']]) {
    for (let i=0;i<40;i++){ if (await clickText('button[role=tab]', tab)) break; await sleep(1000) }
    await sleep(tag==='classic'?8000:3000)
    await shot(`exchange-${tag}-${label}`, true)
    const bad = await evalJs(`(()=>{const L=${lum.toString()};const parse=s=>s.match(/[\\d.]+/g).map(Number);
      function bg(e){while(e){const c=parse(getComputedStyle(e).backgroundColor);if(c.length<4||c[3]>0.5)return c.slice(0,3);e=e.parentElement}return [255,255,255]}
      const out=[];for(const e of document.querySelectorAll('main *')){if(![...e.childNodes].some(n=>n.nodeType===3&&n.textContent.trim()))continue;const r=e.getBoundingClientRect();if(!r.width||!r.height)continue;const cs=getComputedStyle(e);if(cs.visibility==='hidden'||cs.display==='none')continue;const f=parse(cs.color);const a=f.length>3?f[3]:1;const b=bg(e);const fg=f.slice(0,3).map((v,i)=>v*a+b[i]*(1-a));const l1=L(fg),l2=L(b);const cr=(Math.max(l1,l2)+.05)/(Math.min(l1,l2)+.05);if(cr<3)out.push(cr.toFixed(2)+' '+e.textContent.trim().slice(0,30)+' '+cs.color)}return JSON.stringify(out.slice(0,15))})()`)
    console.log(label, tag, 'lowcontrast(<3):', bad)
  }
}
ws.close(); chrome.kill()
process.exit(0)
