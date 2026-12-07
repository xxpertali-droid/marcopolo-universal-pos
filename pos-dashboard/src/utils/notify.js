// Browser notification + sound helpers for MarcoPolo POS.
// Browser permission is device-scoped; preferences live in localStorage.

const KEY = 'marcopolo:notifyclient'

export const readClientPrefs = () => {
  try { return { browser: false, sound: true, ...(JSON.parse(localStorage.getItem(KEY)) || {}) } }
  catch { return { browser: false, sound: true } }
}

export const writeClientPrefs = (patch) => {
  const next = { ...readClientPrefs(), ...patch }
  try { localStorage.setItem(KEY, JSON.stringify(next)) } catch { /* quota */ }
  return next
}

export const browserPermission = () => (typeof Notification === 'undefined' ? 'unsupported' : Notification.permission)

// Ask for browser permission (call from a user gesture).
export const requestBrowserPermission = async () => {
  if (typeof Notification === 'undefined') return 'unsupported'
  if (Notification.permission === 'granted') return 'granted'
  try {
    const p = await Notification.requestPermission()
    return p
  } catch {
    return Notification.permission
  }
}

// Show a browser notification when permitted.
export const notifyBrowser = (title, body, onClick) => {
  if (typeof Notification === 'undefined' || Notification.permission !== 'granted') return
  try {
    const n = new Notification(title, { body, icon: '/icon.svg' })
    if (onClick) n.onclick = () => { window.focus(); onClick() }
  } catch { /* browser may block non-secure contexts */ }
}

// Short in-app beep via WebAudio (respects autoplay restrictions; silent fail).
export const playBeep = () => {
  try {
    const Ctx = window.AudioContext || window.webkitAudioContext
    if (!Ctx) return
    const ctx = new Ctx()
    const osc = ctx.createOscillator()
    const gain = ctx.createGain()
    osc.type = 'sine'
    osc.frequency.value = 880
    gain.gain.setValueAtTime(0.12, ctx.currentTime)
    gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + 0.35)
    osc.connect(gain); gain.connect(ctx.destination)
    osc.start(); osc.stop(ctx.currentTime + 0.35)
    setTimeout(() => ctx.close().catch(() => {}), 500)
  } catch { /* autoplay blocked */ }
}
