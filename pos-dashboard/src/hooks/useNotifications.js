import { useCallback, useEffect, useRef, useState } from 'react'
import api from '../api/client.js'
import { readClientPrefs, notifyBrowser, playBeep } from '../utils/notify.js'
import { onNotification } from '../api/realtime.js'
import { useAuth } from '../context/AuthContext.jsx'

const POLL_MS = 30000

/**
 * Live notification state for the current user.
 * - Polls the unread counter (paused while the tab is hidden) — reliable
 *   polling fallback; no competing realtime channel.
 * - On a new unread it fires a browser notification + sound when enabled.
 * - Exposes mark-read / mark-all / delete / clear + per-type preferences.
 */
export function useNotifications() {
  // Guarded against a missing AuthProvider (isolated tests / edge renders).
  const { user } = useAuth() ?? {}
  const [unreadCount, setUnreadCount] = useState(0)
  const [recent, setRecent] = useState([])
  const [prefs, setPrefs] = useState({})
  const [loading, setLoading] = useState(false)
  const lastCount = useRef(0)
  const clientPrefs = useRef(readClientPrefs())
  const userIdRef = useRef(user?.id ?? null)
  const pulseTimer = useRef(null)
  useEffect(() => { userIdRef.current = user?.id ?? null }, [user?.id])

  const loadCount = useCallback(async () => {
    try {
      const r = await api.get('/notifications/unread-count')
      const c = Number(r.data?.data?.unread_count ?? 0)
      setUnreadCount((prev) => {
        if (c > prev && c > lastCount.current) {
          // New unread arrived while mounted -> notify (browser + sound).
          if (clientPrefs.current.browser || clientPrefs.current.sound) {
            api.get('/notifications', { params: { per_page: 5, read: 'unread' } })
              .then((lr) => {
                const n = lr.data?.data?.items?.[0]
                if (!n) return
                if (clientPrefs.current.browser) {
                  notifyBrowser(n.title, n.message || '', () => {
                    const url = n.data?.target_url
                    if (url && window.location.pathname !== url) window.location.href = url
                  })
                }
                if (clientPrefs.current.sound) playBeep()
              }).catch(() => {})
          }
        }
        lastCount.current = c
        return c
      })
    } catch { /* offline / not authed */ }
  }, [])

  const loadRecent = useCallback(async () => {
    try {
      const r = await api.get('/notifications', { params: { per_page: 10 } })
      setRecent(r.data?.data?.items || [])
    } catch { /* ignore */ }
  }, [])

  const refresh = useCallback(async () => {
    await Promise.all([loadCount(), loadRecent()])
  }, [loadCount, loadRecent])

  const loadPrefs = useCallback(async () => {
    try {
      const r = await api.get('/notifications/preferences')
      setPrefs(r.data?.data?.preferences || {})
    } catch { /* ignore */ }
  }, [])

  useEffect(() => {
    refresh(); loadPrefs()

    // Event-driven fast path: a realtime pulse (content-free, carries only the
    // recipient's user id) makes this client re-fetch its own unread count
    // without a browser refresh. Debounced so a burst of notifications for the
    // same user collapses into one refresh. Polling below stays as the reliable
    // fallback when the socket is down or no queue worker is running.
    const offPulse = onNotification((data) => {
      const uid = data?.user_id
      if (uid && userIdRef.current && Number(uid) !== Number(userIdRef.current)) return
      if (pulseTimer.current) clearTimeout(pulseTimer.current)
      pulseTimer.current = setTimeout(() => refresh(), 300)
    })

    const id = setInterval(() => { if (!document.hidden) loadCount() }, POLL_MS)
    const onVis = () => { if (!document.hidden) loadCount() }
    document.addEventListener('visibilitychange', onVis)
    return () => {
      offPulse()
      if (pulseTimer.current) clearTimeout(pulseTimer.current)
      clearInterval(id)
      document.removeEventListener('visibilitychange', onVis)
    }
  }, [refresh, loadPrefs, loadCount])

  const markRead = useCallback(async (id) => {
    try {
      await api.patch(`/notifications/${id}/read`)
      setRecent((rs) => rs.map((n) => (n.id === id ? { ...n, read: true } : n)))
      setUnreadCount((c) => Math.max(0, c - 1))
    } catch { /* ignore */ }
  }, [])

  const markAllRead = useCallback(async () => {
    try {
      await api.post('/notifications/read-all')
      setRecent((rs) => rs.map((n) => ({ ...n, read: true })))
      setUnreadCount(0)
    } catch { /* ignore */ }
  }, [])

  const remove = useCallback(async (id) => {
    try {
      await api.delete(`/notifications/${id}`)
      setRecent((rs) => rs.filter((n) => n.id !== id))
      loadCount()
    } catch { /* ignore */ }
  }, [loadCount])

  const clearAll = useCallback(async () => {
    try {
      await api.delete('/notifications')
      setRecent([]); setUnreadCount(0)
    } catch { /* ignore */ }
  }, [])

  const setPreference = useCallback(async (key, value) => {
    setPrefs((p) => ({ ...p, [key]: value }))
    try { await api.put('/notifications/preferences', { [key]: value }) } catch { /* ignore */ }
  }, [])

  return { unreadCount, recent, prefs, loading, refresh, markRead, markAllRead, remove, clearAll, setPreference }
}
