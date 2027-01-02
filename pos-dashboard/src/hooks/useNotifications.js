import { useCallback, useEffect, useRef, useState } from 'react'
import api from '../api/client.js'
import { readClientPrefs, notifyBrowser, playBeep } from '../utils/notify.js'

const POLL_MS = 30000

/**
 * Live notification state for the current user.
 * - Polls the unread counter (paused while the tab is hidden) — reliable
 *   polling fallback; no competing realtime channel.
 * - On a new unread it fires a browser notification + sound when enabled.
 * - Exposes mark-read / mark-all / delete / clear + per-type preferences.
 *
 * Mount cost is ONE request (the unread counter). The recent list is fetched
 * when the bell panel opens (refresh()) and preferences only when the caller
 * opts in with `{ withPrefs: true }` — the topbar bell never needs them, so
 * every admin page no longer fires /notifications + /notifications/preferences
 * just to show a badge.
 */
export function useNotifications({ withPrefs = false } = {}) {
  const [unreadCount, setUnreadCount] = useState(0)
  const [recent, setRecent] = useState([])
  const [prefs, setPrefs] = useState({})
  const [loading, setLoading] = useState(false)
  const lastCount = useRef(0)
  const clientPrefs = useRef(readClientPrefs())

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
    loadCount()
    if (withPrefs) loadPrefs()
    const id = setInterval(() => { if (!document.hidden) loadCount() }, POLL_MS)
    const onVis = () => { if (!document.hidden) loadCount() }
    document.addEventListener('visibilitychange', onVis)
    return () => { clearInterval(id); document.removeEventListener('visibilitychange', onVis) }
  }, [withPrefs, loadPrefs, loadCount])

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
