// Lightweight connectivity + offline-held-orders store.
// Held orders are persisted server-side when online and in localStorage when
// offline, then pushed to the server on reconnect (see PosPage sync logic).

const HELD_KEY = 'marcopolo_held_orders'

export const isOnline = () => typeof navigator !== 'undefined' && navigator.onLine !== false

export function onOnline(fn) {
  window.addEventListener('online', fn)
  return () => window.removeEventListener('online', fn)
}

export function onOffline(fn) {
  window.addEventListener('offline', fn)
  return () => window.removeEventListener('offline', fn)
}

export function readLocalHeld() {
  try { return JSON.parse(localStorage.getItem(HELD_KEY) || '[]') } catch { return [] }
}

export function writeLocalHeld(list) {
  try { localStorage.setItem(HELD_KEY, JSON.stringify(list)) } catch { /* storage unavailable */ }
}

export function addLocalHeld(order) {
  const list = readLocalHeld()
  const localId = `local-${Date.now()}-${Math.random().toString(36).slice(2, 7)}`
  writeLocalHeld([{ ...order, localId, sync: 'pending' }, ...list])
  return localId
}

export function removeLocalHeld(localId) {
  writeLocalHeld(readLocalHeld().filter((o) => o.localId !== localId))
}
