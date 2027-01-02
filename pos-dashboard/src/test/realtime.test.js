import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'

vi.mock('../api/client.js', () => ({ getToken: () => 'tok-123' }))

import { createRealtimeClient } from '../api/realtime.js'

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
    vi.stubEnv('VITE_REALTIME_WS_URL', 'ws://127.0.0.1:6001')
    vi.useFakeTimers()
  })

  afterEach(() => {
    client?.stop?.()
    vi.useRealTimers()
    vi.unstubAllEnvs()
    delete globalThis.WebSocket
  })

  it('reports offline immediately when WebSocket is unavailable', () => {
    delete globalThis.WebSocket
    const onStatus = vi.fn()
    client = createRealtimeClient({ onConfig: vi.fn(), onStatus })
    expect(onStatus).toHaveBeenCalledWith('offline')
  })

  it('stays offline without connecting when no endpoint is configured', () => {
    vi.stubEnv('VITE_REALTIME_WS_URL', '')
    const onStatus = vi.fn()
    client = createRealtimeClient({ onConfig: vi.fn(), onStatus })
    expect(onStatus).toHaveBeenCalledWith('offline')
    expect(FakeWebSocket.instances.length).toBe(0)
  })

  it('subscribes with the bearer token once the socket opens', () => {
    const onConfig = vi.fn()
    client = createRealtimeClient({ onConfig })
    const ws = FakeWebSocket.instances[0]
    expect(ws.url).toBe('ws://127.0.0.1:6001')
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
