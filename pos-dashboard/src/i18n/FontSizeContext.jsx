import { createContext, useCallback, useContext, useEffect, useState } from 'react'

// UI font-size scale. Tailwind's text-* utilities are rem-based, so setting the
// root <html> font-size scales the whole app uniformly (tables, cards, POS).
export const FONT_SCALES = [
  { value: 0.85, label: 'small' },
  { value: 1.0, label: 'default' },
  { value: 1.15, label: 'large' },
  { value: 1.3, label: 'xlarge' },
]
const SCALE_KEY = 'marcopolo:fontScale'
const BASE = 16 // px; Tailwind's 1rem

const FontSizeContext = createContext(null)

const readStored = () => {
  try {
    const v = Number(localStorage.getItem(SCALE_KEY))
    return FONT_SCALES.some((s) => s.value === v) ? v : 1.0
  } catch {
    return 1.0
  }
}

export function FontSizeProvider({ children }) {
  const [scale, setScaleState] = useState(readStored)

  useEffect(() => {
    // Apply to <html> so every rem-based utility scales proportionally.
    document.documentElement.style.fontSize = `${BASE * scale}px`
    // Allow a stylesheet reset (tests / other mounts) to restore the default.
    return () => { document.documentElement.style.fontSize = '' }
  }, [scale])

  const setScale = useCallback((next) => {
    if (!FONT_SCALES.some((s) => s.value === next)) return
    setScaleState(next)
    try { localStorage.setItem(SCALE_KEY, String(next)) } catch { /* storage unavailable */ }
  }, [])

  return (
    <FontSizeContext.Provider value={{ scale, setScale }}>
      {children}
    </FontSizeContext.Provider>
  )
}

export const useFontSize = () => {
  const ctx = useContext(FontSizeContext)
  // Defensive: the app always mounts FontSizeProvider, but an isolated render
  // (tests) without one must not crash — fall back to the default scale.
  return ctx || { scale: 1.0, setScale: () => {} }
}
