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
