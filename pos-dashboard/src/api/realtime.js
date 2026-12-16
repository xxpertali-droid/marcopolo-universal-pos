// Realtime business-config client.
//
// A thin native WebSocket wrapper for the fan-out server (no Echo/pusher
// dependency, no jQuery). It:
//   - connects and subscribes with the signed-in user's bearer token
//   - reconnects with exponential backoff after a network drop
//   - heartbeats to detect dead sockets
//   - reports connection state so the UI can show offline/reconnecting
//   - delivers config snapshots pushed by the backend
//
// The backend verifies the token before subscription (tenant isolation), so an
// unauthorized socket is never added to a channel.

import { getToken } from './client.js'

const WS_URL = import.meta.env.VITE_REALTIME_WS_URL || 'ws://127.0.0.1:6001'

// Module-level notification bus. The fan-out server broadcasts every
// notifications.changed pulse to the install's shared channel; the realtime
// client emits it here so useNotifications can react without owning a socket
// (the client itself lives in BusinessContext). The pulse carries only a
// user_id — never notification content — so nothing sensitive is exposed.
const notificationListeners = new Set()

/** Subscribe to realtime notification pulses. Returns an unsubscribe fn. */
export function onNotification(cb) {
  notificationListeners.add(cb)
  return () => notificationListeners.delete(cb)
}

function emitNotification(data) {
  for (const cb of notificationListeners) {
    try { cb(data) } catch { /* a listener must not break the socket */ }
  }
}

/**
 * @param {object} opts
 * @param {(snapshot: object) => void} opts.onConfig  called with each pushed config snapshot
 * @param {(status: 'connecting'|'online'|'offline') => void} [opts.onStatus]
 * @returns {{ stop: () => void }}
 */
export function createRealtimeClient({ onConfig, onStatus }) {
  let ws = null
  let stopped = false
  let retry = 0
  let heartbeat = null
  let status = 'connecting'

  // No WebSocket available (older browsers, some test/jsdom environments):
  // report offline once and never spin a reconnect loop. The app still works
  // via the initial GET /settings; config changes arrive on the next reload.
  if (typeof WebSocket === 'undefined') {
    onStatus?.('offline')
    return { stop() {} }
  }

  const setStatus = (s) => {
    if (s === status) return
    status = s
    onStatus?.(s)
  }

  const clearHeartbeat = () => {
    if (heartbeat) clearInterval(heartbeat)
    heartbeat = null
  }

  const connect = () => {
    if (stopped) return
    setStatus('connecting')

    let socket
    try {
      socket = new WebSocket(WS_URL)
    } catch {
      scheduleReconnect()
      return
    }
    ws = socket

    socket.onopen = () => {
      retry = 0
      setStatus('online')
      const token = getToken()
      if (token) {
        socket.send(JSON.stringify({ type: 'subscribe', token }))
      }
      clearHeartbeat()
      heartbeat = setInterval(() => {
        if (socket.readyState === WebSocket.OPEN) {
          socket.send(JSON.stringify({ type: 'ping' }))
        }
      }, 25000)
    }

    socket.onmessage = (e) => {
      let msg = {}
      try {
        msg = JSON.parse(e.data)
      } catch {
        return
      }
      if (msg.event === 'business.config.changed' && msg.data) {
        onConfig?.(msg.data)
      } else if (msg.event === 'notifications.changed') {
        // Content-free pulse (only the recipient's user id). Each client checks
        // whether it is the recipient and re-fetches its own unread count.
        emitNotification(msg.data || {})
      } else if (msg.type === 'error' && msg.message === 'unauthorized') {
        // Token rejected by the backend — do not keep retrying an invalid session.
        setStatus('offline')
        stop()
      }
    }

    socket.onclose = () => {
      setStatus('offline')
      clearHeartbeat()
      ws = null
      if (!stopped) scheduleReconnect()
    }

    socket.onerror = () => {
      try {
        socket.close()
      } catch {
        /* already closing */
      }
    }
  }

  const scheduleReconnect = () => {
    if (stopped) return
    const delay = Math.min(15000, 1000 * 2 ** retry)
    retry += 1
    setTimeout(connect, delay)
  }

  const stop = () => {
    stopped = true
    clearHeartbeat()
    try {
      ws?.close()
    } catch {
      /* noop */
    }
    ws = null
  }

  connect()

  return { stop }
}
