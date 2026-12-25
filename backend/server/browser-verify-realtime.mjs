import WebSocket from 'ws'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { spawn } from 'node:child_process'

const API = 'http://127.0.0.1:8000/api/v1'
const APP_URL = 'http://localhost:5173'
const CDP = 'http://127.0.0.1:9222'
const CHROME = 'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe'

const here = path.dirname(fileURLToPath(import.meta.url))
const envText = fs.readFileSync(path.resolve(here, '..', '.env'), 'utf8')
const env = {}
for (const line of envText.split(/\r?\n/)) {
  const m = line.match(/^\s*([A-Z0-9_]+)\s*=\s*(.*)\s*$/)
  if (m) env[m[1]] = m[2].replace(/^["']|["']$/g, '')
}
const EMAIL = env.ADMIN_EMAIL
const PASS = env.ADMIN_PASSWORD

let passed = 0, failed = 0
const ok = (label, cond, detail = '') => {
  if (cond) { passed++; console.log(`  PASS  ${label}`) }
  else { failed++; console.log(`  FAIL  ${label} ${detail}`) }
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

async function api(p, opts = {}) {
  const res = await fetch(API + p, {
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...(opts.token ? { Authorization: `Bearer ${opts.token}` } : {}) },
    method: opts.method || 'GET',
    body: opts.body ? JSON.stringify(opts.body) : undefined,
  })
  let data = null
  try { data = await res.json() } catch {}
  return { status: res.status, data }
}

class Cdp {
  constructor(ws) { this.ws = ws; this.id = 0; this.pending = new Map(); this.handlers = {} }
  send(method, params = {}) {
    const id = ++this.id
    return new Promise((resolve, reject) => {
      this.pending.set(id, { resolve, reject })
      this.ws.send(JSON.stringify({ id, method, params }))
      setTimeout(() => { if (this.pending.has(id)) { this.pending.delete(id); reject(new Error('cdp timeout ' + method)) } }, 15000)
    })
  }
  async eval(expression, awaitPromise = false) {
    const r = await this.send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise })
    if (r.exceptionDetails) throw new Error('eval error: ' + JSON.stringify(r.exceptionDetails.exception?.description || r.exceptionDetails))
    return r.result?.value
  }
  on(method, handler) { this.handlers[method] = handler }
  _route(msg) {
    const { id, method, params } = msg
    if (id && this.pending.has(id)) {
      const p = this.pending.get(id); this.pending.delete(id)
      // CDP command responses use `result`; events use `params`.
      msg.error ? p.reject(new Error(msg.error.message)) : p.resolve(msg.result || {})
    } else if (this.handlers[method]) this.handlers[method](params)
  }
}

async function getPageTarget() {
  const list = await (await fetch(CDP + '/json')).json()
  return list.find((t) => t.type === 'page') || list[0]
}

async function connectCdp() {
  const target = await getPageTarget()
  const ws = new WebSocket(target.webSocketDebuggerUrl, { maxPayload: 64 * 1024 * 1024 })
  await new Promise((res, rej) => { ws.on('open', res); ws.on('error', rej) })
  const cdp = new Cdp(ws)
  ws.on('message', (raw) => { try { cdp._route(JSON.parse(raw.toString())) } catch {} })
  return cdp
}

async function waitFor(cdp, expr, timeoutMs = 12000) {
  const start = Date.now()
  while (Date.now() - start < timeoutMs) {
    try { const v = await cdp.eval(expr); if (v) return v } catch {}
    await sleep(250)
  }
  throw new Error('timeout waiting for: ' + expr)
}

const brandExpr = `(document.querySelector('.bg-navy .truncate')?.textContent || '').trim()`

console.log(`\n[1] Launching headless Chrome (CDP :9222) ...`)
const chrome = spawn(CHROME, [
  '--headless=new', '--remote-debugging-port=9222', '--no-first-run', '--no-default-browser-check',
  '--disable-gpu', '--disable-extensions', `--user-data-dir=${path.join(here, '.chrome-rt-profile')}`,
  'about:blank',
], { stdio: 'ignore' })
await sleep(3500)

let cdp
try { cdp = await connectCdp() } catch (e) { console.log(`  FAIL  launch chrome: ${e.message}`); process.exit(1) }
await cdp.send('Page.enable')
await cdp.send('Runtime.enable')
await cdp.send('Network.enable')
// Capture every WebSocket frame the page receives (diagnostic for the push).
const wsFrames = []
cdp.on('Network.webSocketFrameReceived', (p) => {
  try { wsFrames.push(p.response?.payloadData || '') } catch {}
})

console.log(`\n[2] Logging in as ${EMAIL} ...`)
const login = await api('/auth/login', { method: 'POST', body: { login: EMAIL, password: PASS } })
ok('login succeeds', login.status === 200 && login.data?.data?.token, `status=${login.status}`)
if (login.status !== 200) process.exit(1)
const token = login.data.data.token
const role = login.data.data.user?.role
console.log(`    role = ${role}`)

const before = (await api('/settings', { token })).data.data
const origBusinessName = before.business_name
const origType = before.business_type
console.log(`    business_type = ${origType}, business_name = "${origBusinessName}"`)

// Establish a real origin first (about:blank has no accessible localStorage).
await cdp.send('Page.navigate', { url: APP_URL + '/login' })
await waitFor(cdp, `document.readyState === 'complete'`, 15000)
await cdp.eval(`localStorage.setItem('marcopolo_token', ${JSON.stringify(token)}); true`)
await cdp.send('Page.navigate', { url: APP_URL + '/admin/dashboard' })
await waitFor(cdp, `document.readyState === 'complete' && !!document.querySelector('.bg-navy .truncate')`, 15000)

await cdp.eval(`window.__rtNoReload = true; window.__rtStartType = ${JSON.stringify(origType)}; true`)
// Wait for the initial /settings load to settle the brand (the dashboard renders
// with the fallback default first; the async config fetch then sets the real
// name). Read AFTER it settles so the revert comparison is deterministic.
const startSettle = Date.now()
let brandBefore = ''
while (Date.now() - startSettle < 10000) {
  brandBefore = await cdp.eval(brandExpr)
  if (brandBefore === origBusinessName) break
  await sleep(300)
}
console.log(`\n[3] Sidebar brand before push: "${brandBefore}"`)
ok('dashboard rendered with the live business name', brandBefore === origBusinessName, `brand="${brandBefore}"`)

await sleep(2000)

console.log(`\n[4] Remote business_name change via API (no browser interaction) ...`)
{
  const next = 'MarcoPolo RT Browser ' + Date.now()
  const put = await api('/settings', { method: 'PUT', token, body: { business_name: next } })
  ok('settings PUT succeeds', put.status === 200, `status=${put.status}`)

  const start = Date.now()
  let brandAfter = ''
  while (Date.now() - start < 8000) {
    brandAfter = await cdp.eval(brandExpr)
    if (brandAfter === next) break
    await sleep(300)
  }
  ok('UI brand updated live (no reload) to the pushed value', brandAfter === next, `got="${brandAfter}"`)
  ok('no page navigation/reload occurred', await cdp.eval('window.__rtNoReload === true'), '')
  ok('push arrived in < 8s', Date.now() - start < 8000, `${Date.now() - start}ms`)

  const r2 = await api('/settings', { method: 'PUT', token, body: { business_name: origBusinessName } })
  const start2 = Date.now()
  let reverted = ''
  while (Date.now() - start2 < 8000) {
    reverted = await cdp.eval(brandExpr)
    if (reverted === origBusinessName) break
    await sleep(300)
  }
  ok('UI reverted to original brand live', reverted === origBusinessName, `got="${reverted}"`)
  ok('revert PUT succeeds', r2.status === 200, `status=${r2.status}`)
  console.log('    [diag] WS frames received by the page:')
  for (const f of wsFrames) console.log('      ', f.length > 160 ? f.slice(0, 160) + '…' : f)
}

if (role === 'super_owner') {
  console.log(`\n[5] Remote vertical (business_type) switch ...`)
  const candidates = ['retail', 'restaurant', 'grocery', 'bakery', 'hotel', 'catering', 'medical']
  const next = candidates.find((c) => c !== origType)
  if (!next) { ok('vertical switch attempted', false, 'no alternate type') }
  else {
    const put = await api('/settings', { method: 'PUT', token, body: { business_type: next } })
    if (put.status === 200) {
      const start = Date.now()
      let switched = false
      while (Date.now() - start < 8000) {
        if (await cdp.eval('window.__rtNoReload === true')) { switched = true; break }
        await sleep(300)
      }
      ok('shell survived vertical switch (no reload)', switched, '')
      const cur = (await api('/settings', { token })).data.data
      ok('backend business_type switched', cur.business_type === next, `got=${cur.business_type}`)
      const rv = await api('/settings', { method: 'PUT', token, body: { business_type: origType } })
      ok('vertical revert succeeds', rv.status === 200, `status=${rv.status}`)
      const back = (await api('/settings', { token })).data.data
      ok('vertical reverted to original', back.business_type === origType, `got=${back.business_type}`)
    } else {
      console.log(`    vertical switch PUT status=${put.status} msg=${put.data?.message || ''}`)
      ok('vertical switch', false, `status=${put.status}`)
    }
  }
} else {
  console.log(`\n[5] Skipping vertical switch (requires super_owner; role=${role}).`)
}

{
  const final = (await api('/settings', { token })).data.data
  ok('business_name restored', final.business_name === origBusinessName, `got="${final.business_name}"`)
  ok('business_type restored', final.business_type === origType, `got=${final.business_type}`)
}

console.log(`\n==== RESULT: ${passed} passed, ${failed} failed ====`)
cdp.ws.close()
chrome.kill()
process.exit(failed === 0 ? 0 : 1)
