/**
 * MarcoPolo Universal POS — realtime business-config fan-out server.
 *
 * A small, cross-platform WebSocket fan-out. It does two jobs:
 *
 *  1. PUBLISH  — the Laravel backend POSTs a config snapshot to `/publish`
 *                (signed with a shared secret) whenever configuration changes.
 *  2. SUBSCRIBE — a signed-in browser connects over WebSocket and subscribes to
 *                the install's private config channel (the backend verifies the
 *                client's bearer token via `/api/v1/realtime/authorize`).
 *
 * The server is tenant-isolated: it only forwards a publish to clients that
 * subscribed to the SAME channel, and a channel is unique per install (derived
 * from the Laravel app key). So one business can never receive another
 * business's config.
 *
 * Run:  cd server && npm install && npm start
 * Port: 6001 (HTTP + WS on the same port).
 *
 * The shared secret MUST match the backend's REALTIME_WS_SECRET, or every
 * publish is rejected with 403 and the backend logs "Realtime fan-out rejected
 * the config publish". For local dev this file reads ../.env automatically so
 * the two always agree; set REALTIME_WS_SECRET explicitly in production.
 */
import http from 'node:http'
import crypto from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { WebSocketServer, WebSocket } from 'ws'

const __dirname = path.dirname(fileURLToPath(import.meta.url))
const PORT = Number(process.env.REALTIME_PORT || 6001)
// Bind address. Defaults to loopback (the fan-out is normally reached through
// the same-host reverse proxy / Vite dev proxy). Set REALTIME_HOST=0.0.0.0 only
// when browsers connect to this port directly on a trusted network.
const HOST = process.env.REALTIME_HOST || '127.0.0.1'
const MAX_PUBLISH_BYTES = 1024 * 1024 // 1 MB — config snapshots are tiny

// Resolve the secret: explicit env wins (prod); otherwise read the backend's
// .env so a locally-started server and the Laravel app always agree.
function resolveSecret() {
  if (process.env.REALTIME_WS_SECRET) return process.env.REALTIME_WS_SECRET
  try {
    const envPath = path.resolve(__dirname, '..', '.env')
    const text = fs.readFileSync(envPath, 'utf8')
    const m = text.match(/^\s*REALTIME_WS_SECRET\s*=\s*(.*)\s*$/m)
    if (m) return m[1].replace(/^["']|["']$/g, '')
  } catch {
    /* no .env — fall through to the default */
  }
  return 'change-me-in-prod'
}
const SECRET = resolveSecret()
const DEFAULT_SECRET = 'change-me-in-prod'
// Refuse to run with the well-known default secret in production: anyone who
// knows it could forge /publish and push fake config to every client.
if (SECRET === DEFAULT_SECRET || SECRET.trim() === '') {
  if (process.env.NODE_ENV === 'production') {
    console.error('[realtime] REFUSING TO START: REALTIME_WS_SECRET is unset or still the default value. Set a strong random secret (e.g. `openssl rand -hex 32`) in the environment and in the backend .env.')
    process.exit(1)
  }
  console.warn('[realtime] WARNING: using the default REALTIME_WS_SECRET (dev only — set a strong secret in production).')
}
const VERIFY_URL =
  process.env.REALTIME_VERIFY_URL || 'http://127.0.0.1:8000/api/v1/realtime/authorize'
const HEARTBEAT_MS = 30000

/** A client socket plus the set of channels it is subscribed to. */
const clients = new Map() // ws -> Set<channel>

function subscribeTo(ws, channel) {
  const set = clients.get(ws) || new Set()
  set.add(channel)
  clients.set(ws, set)
}

function send(ws, msg) {
  if (ws.readyState === WebSocket.OPEN) ws.send(JSON.stringify(msg))
}

async function verifyToken(token) {
  try {
    const res = await fetch(VERIFY_URL, {
      method: 'POST',
      headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
    })
    if (!res.ok) return null
    const body = await res.json()
    const data = body?.data
    if (!body?.success || !data?.allowed) return null
    return { channel: String(data.channel), scope: String(data.scope) }
  } catch {
    return null
  }
}

const server = http.createServer((req, res) => {
  // Health check (used by the backend / ops to confirm the fan-out is up).
  if (req.method === 'GET' && req.url === '/health') {
    res.writeHead(200, { 'Content-Type': 'application/json' })
    res.end(JSON.stringify({ ok: true, clients: clients.size }))
    return
  }

  // Publish: the backend posts a signed config snapshot.
  if (req.method === 'POST' && req.url === '/publish') {
    let body = ''
    let tooLarge = false
    req.on('data', (c) => {
      if (tooLarge) return
      body += c
      if (Buffer.byteLength(body) > MAX_PUBLISH_BYTES) {
        tooLarge = true
        res.writeHead(413).end('{"error":"payload too large"}')
        req.destroy()
      }
    })
    req.on('end', () => {
      if (tooLarge) return
      let payload = {}
      try {
        payload = JSON.parse(body || '{}')
      } catch {
        res.writeHead(400).end('{"error":"bad json"}')
        return
      }
      if (!safeEqual(String(payload.secret || ''), SECRET)) {
        res.writeHead(403).end('{"error":"forbidden"}')
        return
      }
      const channel = String(payload.channel || '')
      const event = String(payload.event || 'config')
      const data = payload.data ?? null
      const subs = countSubscribers(channel)
      console.log(`[publish] channel=${channel} event=${event} subscribers=${subs} business_name=${data?.business_name ?? '?'} business_type=${data?.business_type ?? '?'}`)
      broadcast(channel, { event, channel, data })
      res.writeHead(200, { 'Content-Type': 'application/json' })
      res.end(JSON.stringify({ ok: true, delivered: countSubscribers(channel) }))
    })
    return
  }

  res.writeHead(404).end('{"error":"not found"}')
})

function countSubscribers(channel) {
  let n = 0
  for (const set of clients.values()) if (set.has(channel)) n++
  return n
}

function broadcast(channel, message) {
  const text = JSON.stringify(message)
  for (const [ws, set] of clients) {
    if (set.has(channel) && ws.readyState === WebSocket.OPEN) {
      ws.send(text)
    }
  }
}

const wss = new WebSocketServer({ server })

wss.on('connection', (ws, req) => {
  ws.isAlive = true
  ws.on('pong', () => (ws.isAlive = true))

  // A client subscribes by sending { type:'subscribe', token }. The token is
  // verified against the backend before it joins a channel (tenant isolation).
  ws.on('message', async (raw) => {
    let msg = {}
    try {
      msg = JSON.parse(raw.toString())
    } catch {
      send(ws, { type: 'error', message: 'bad message' })
      return
    }

    if (msg.type === 'subscribe') {
      const token = String(msg.token || '')
      if (!token) {
        send(ws, { type: 'error', message: 'token required' })
        return
      }
      const info = await verifyToken(token)
      if (!info) {
        send(ws, { type: 'error', message: 'unauthorized' })
        ws.close(4001, 'unauthorized')
        return
      }
      subscribeTo(ws, info.channel)
      send(ws, { type: 'subscribed', channel: info.channel, scope: info.scope })
      return
    }

    if (msg.type === 'ping') {
      send(ws, { type: 'pong' })
      return
    }
  })

  ws.on('close', () => clients.delete(ws))
  ws.on('error', () => clients.delete(ws))
})

// Sweep dead connections (no pong within a heartbeat window).
const timer = setInterval(() => {
  for (const [ws] of clients) {
    if (!ws.isAlive) {
      ws.terminate()
      clients.delete(ws)
      continue
    }
    ws.isAlive = false
    ws.ping()
  }
}, HEARTBEAT_MS)

function safeEqual(a, b) {
  if (typeof a !== 'string' || typeof b !== 'string') return false
  const ba = Buffer.from(a)
  const bb = Buffer.from(b)
  if (ba.length !== bb.length) return false
  return crypto.timingSafeEqual(ba, bb)
}

server.listen(PORT, HOST, () => {
  console.log(`[realtime] fan-out listening on ${HOST}:${PORT} (verify: ${VERIFY_URL})`)
})

process.on('SIGINT', () => {
  clearInterval(timer)
  server.close(() => process.exit(0))
})
