import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

vi.mock('../api/client.js', () => ({ getToken: () => 'tok-123' }))

import { createRealtimeClient, onNotification } from '../api/realtime.js'

// A controllable fake WebSocket (property-style handlers, like the real API).
class FakeWebSocket {
  static instances = []
  constructor(url) {
    this.url = url
    this.readyState = 0
    this.sent = []
    this.onopen = null
    this.onmessage = null
    this.onclose = null
    this.onerror = null
    FakeWebSocket.instances.push(this)
  }
  send(d) { this.sent.push(JSON.parse(d)) }
  close() { this.readyState = 3; this.onclose?.({}) }
  open() { this.readyState = 1; this.onopen?.({}) }
  receive(obj) { this.onmessage?.({ data: JSON.stringify(obj) }) }
}

describe('createRealtimeClient', () => {
  let client

  beforeEach(() => {
    FakeWebSocket.instances = []
    globalThis.WebSocket = FakeWebSocket
    vi.useFakeTimers()
  })

  afterEach(() => {
    client?.stop?.()
    vi.useRealTimers()
    delete globalThis.WebSocket
  })

  it('reports offline immediately when WebSocket is unavailable', () => {
    delete globalThis.WebSocket
    const onStatus = vi.fn()
    client = createRealtimeClient({ onConfig: vi.fn(), onStatus })
    expect(onStatus).toHaveBeenCalledWith('offline')
  })

  it('subscribes with the bearer token once the socket opens', () => {
    const onConfig = vi.fn()
    client = createRealtimeClient({ onConfig })
    const ws = FakeWebSocket.instances[0]
    ws.open()
    expect(ws.sent).toContainEqual({ type: 'subscribe', token: 'tok-123' })
  })

  it('applies a pushed config snapshot', () => {
    const onConfig = vi.fn()
    client = createRealtimeClient({ onConfig })
    const ws = FakeWebSocket.instances[0]
    ws.open()
    ws.receive({ event: 'business.config.changed', channel: 'config.abc', data: { business_type: 'retail' } })
    expect(onConfig).toHaveBeenCalledWith({ business_type: 'retail' })
  })

  it('ignores non-config messages (subscribed/pong)', () => {
    const onConfig = vi.fn()
    client = createRealtimeClient({ onConfig })
    const ws = FakeWebSocket.instances[0]
    ws.open()
    ws.receive({ type: 'subscribed', channel: 'config.abc' })
    ws.receive({ type: 'pong' })
    expect(onConfig).not.toHaveBeenCalled()
  })

  it('emits a notifications.changed pulse to the notification bus (content-free)', () => {
    const onConfig = vi.fn()
    const cb = vi.fn()
    const off = onNotification(cb)
    try {
      client = createRealtimeClient({ onConfig })
      const ws = FakeWebSocket.instances[0]
      ws.open()
      ws.receive({ event: 'notifications.changed', channel: 'config.abc', data: { user_id: 7 } })
      expect(cb).toHaveBeenCalledWith({ user_id: 7 })
      // The config handler is NOT invoked for a notification pulse.
      expect(onConfig).not.toHaveBeenCalled()
    } finally {
      off()
    }
  })

  it('does not emit a config snapshot to notification listeners', () => {
    const cb = vi.fn()
    const off = onNotification(cb)
    try {
      client = createRealtimeClient({ onConfig: vi.fn() })
      const ws = FakeWebSocket.instances[0]
      ws.open()
      ws.receive({ event: 'business.config.changed', data: { business_type: 'retail' } })
      expect(cb).not.toHaveBeenCalled()
    } finally {
      off()
    }
  })

  it('reconnects after a drop and reports online/offline', () => {
    const onStatus = vi.fn()
    client = createRealtimeClient({ onConfig: vi.fn(), onStatus })
    const ws = FakeWebSocket.instances[0]
    ws.open()
    expect(onStatus).toHaveBeenCalledWith('online')
    ws.close()
    expect(onStatus).toHaveBeenCalledWith('offline')
    vi.advanceTimersByTime(1000) // first retry = 1s
    expect(FakeWebSocket.instances.length).toBe(2)
  })

  it('stops retrying after stop()', () => {
    client = createRealtimeClient({ onConfig: vi.fn() })
    const ws = FakeWebSocket.instances[0]
    ws.open()
    client.stop()
    ws.close()
    vi.advanceTimersByTime(10000)
    expect(FakeWebSocket.instances.length).toBe(1)
  })
})
