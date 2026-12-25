// Urdu (and other Arabic-script) support for the PDF export.
//
// jsPDF has no complex-text layout engine: it draws glyphs left-to-right and
// only knows the glyphs in whatever font is active. Rendering Urdu correctly
// therefore needs two things, both handled here:
//
//   1. SHAPING — PersianShaper.convertArabic() maps base letters to their
//      contextual Presentation-Forms glyphs (ا ر د و → ﺍ ﺩ ﺭ ﻭ …) and turns
//      lam-alef into its ligature. The result is all BMP codepoints a Unicode
//      TrueType font can render.
//   2. ORDER — Arabic is written right-to-left, so once shaped the run is drawn
//      in visual order (reversed). This happens at the DRAW site because jsPDF
//      positions every string it is handed left-to-right.
//
// The font (Noto Sans Arabic, OFL-1.1) comes from the `noto-sans-arabic`
// package. Its TTF is imported with Vite's `?url` suffix so it is emitted as a
// standalone asset and only downloaded the first time a PDF that needs it is
// built — it never sits in the JS bundle or the initial page load.
import fontUrl from 'noto-sans-arabic/fonts/Regular.ttf?url'

export const URDU_FONT_NAME = 'NotoSansArabic'
const FONT_FILE = 'NotoSansArabic.ttf'

// Arabic script + Arabic Supplement/Extended + Arabic Presentation Forms-A/B.
// A codepoint in these ranges means the text needs the embedded font and must
// be drawn right-to-left; everything else (Latin, digits, punctuation) is left
// to the built-in Helvetica and stays left-to-right.
const ARABIC_RE = /[\u0600-\u06FF\u0750-\u077F\u08A0-\u08FF\uFB50-\uFDFF\uFE70-\uFEFF]/

/** True when `text` contains Arabic-script characters (e.g. Urdu). */
export function needsUrduFont(text) {
  return ARABIC_RE.test(String(text ?? ''))
}

// Reshapers register on `doc` at most once; jsPDF keeps the font on the
// document instance, so a per-document WeakMap avoids global mutable state.
const registered = new WeakMap()

// The reshaper module is imported once and cached for the shaping calls.
let shaperPromise = null
function getShaper() {
  if (!shaperPromise) shaperPromise = import('arabic-persian-reshaper')
  return shaperPromise
}

function arrayBufferToBase64(buf) {
  const bytes = new Uint8Array(buf)
  let binary = ''
  const CHUNK = 0x8000 // avoid blowing the call stack on large spreads
  for (let i = 0; i < bytes.length; i += CHUNK) {
    binary += String.fromCharCode.apply(null, bytes.subarray(i, i + CHUNK))
  }
  return btoa(binary)
}

/**
 * Fetch + register the embedded Urdu font on `doc`. Idempotent per document and
 * safe to call before any Urdu is drawn; resolves once the font is usable.
 *
 * @param {import('jspdf').jsPDF} doc
 * @param {(buf: ArrayBuffer) => Promise<string>} [toBase64] optional encoder
 *        (lets tests avoid `btoa`); defaults to base64 via `btoa`.
 * @returns {Promise<void>}
 */
export function registerUrduFont(doc, toBase64) {
  if (registered.has(doc)) return registered.get(doc)

  const promise = (async () => {
    // Load the reshaper up front so shaping is ready as soon as this resolves.
    await getShaper()
    const res = await fetch(fontUrl)
    if (!res.ok) throw new Error(`Could not load the Urdu font (${res.status}).`)
    const buf = await res.arrayBuffer()
    const base64 = toBase64 ? await toBase64(buf) : arrayBufferToBase64(buf)
    doc.addFileToVFS(FONT_FILE, base64)
    // One weight: register it for both styles so jspdf-autotable's bold header
    // does not fall back to Helvetica with a "font label" warning.
    doc.addFont(FONT_FILE, URDU_FONT_NAME, 'normal')
    doc.addFont(FONT_FILE, URDU_FONT_NAME, 'bold')
  })()

  registered.set(doc, promise)
  return promise
}

/**
 * Shape a string for a non-shaping renderer: contextual glyph forms + visual
 * (right-to-left) order. Returns the original string unchanged when it has no
 * Arabic script, so Latin text is never reordered.
 *
 * Async because it must await the lazily-imported reshaper; call it after
 * `await registerUrduFont(doc)` (which warms the same import).
 *
 * @param {string} text
 * @returns {Promise<string>}
 */
export async function shapeForPdf(text) {
  const s = String(text ?? '')
  if (!needsUrduFont(s)) return s
  const { PersianShaper } = await getShaper()
  // Shaped output is all BMP, so spreading it is a safe grapheme split.
  return [...PersianShaper.convertArabic(s)].reverse().join('')
}
