import { createContext, useCallback, useContext, useEffect, useState } from 'react'
import api, { getToken } from '../api/client.js'
import { en } from './en.js'
import { romanUr } from './romanUr.js'
import { ur } from './ur.js'

export const SUPPORTED_LOCALES = ['en', 'roman-ur', 'ur']
// Display labels shown in every language picker (Topbar, POS header, profile).
export const LOCALE_LABELS = { en: 'English', 'roman-ur': 'Roman Urdu', ur: 'اردو' }
const LOCALE_KEY = 'marcopolo:locale'

const LocaleContext = createContext(null)

const applyDir = (locale) => {
  const root = document.documentElement
  root.setAttribute('dir', locale === 'ur' ? 'rtl' : 'ltr')
  // Keep the document language in step with the UI language too. Without this
  // the page stays `lang="en"` in Urdu/Roman-Urdu mode, so screen readers pick
  // the English voice and spell-check treats Urdu text as misspelled English.
  root.setAttribute('lang', locale === 'ur' ? 'ur' : locale === 'roman-ur' ? 'ur-Latn' : 'en')
}

const readStored = () => {
  const v = localStorage.getItem(LOCALE_KEY)
  return SUPPORTED_LOCALES.includes(v) ? v : 'en'
}

export function LocaleProvider({ children }) {
  const [locale, setLocaleState] = useState(readStored)

  // Reflect the direction attribute on mount and whenever the locale changes.
  useEffect(() => { applyDir(locale) }, [locale])

  const t = useCallback((key, vars) => {
    const dict = { en, 'roman-ur': romanUr, ur }[locale] || en
    const str = dict[key] != null ? dict[key] : (en[key] != null ? en[key] : key)
    if (!vars) return str
    // Interpolate {n}/{cur}/{last}/… placeholders; existing callers that use
    // `.replace()` manually keep working (a no-op replace on a bare string).
    const hasReact = Object.values(vars).some((v) => v != null && typeof v !== 'string' && typeof v !== 'number')
    if (!hasReact) {
      return str.replace(/\{(\w+)\}/g, (m, k) => (vars[k] != null ? String(vars[k]) : m))
    }
    // When a replacement is a React node (e.g. <strong>RESET</strong>), build an
    // array of children instead of a string so the markup survives interpolation
    // instead of becoming "[object Object]".
    const parts = []
    let last = 0
    const re = /\{(\w+)\}/g
    let m
    while ((m = re.exec(str)) !== null) {
      parts.push(str.slice(last, m.index))
      parts.push(vars[m[1]] != null ? vars[m[1]] : m[0])
      last = m.index + m[0].length
    }
    parts.push(str.slice(last))
    return parts
  }, [locale])

  const setLocale = useCallback((next) => {
    if (!SUPPORTED_LOCALES.includes(next)) return
    setLocaleState(next)
    localStorage.setItem(LOCALE_KEY, next)
    applyDir(next)
    // Persist the preference to the backend when authenticated.
    if (getToken()) {
      api.put('/auth/preferences', { locale: next }).catch(() => {})
    }
  }, [])

  // Called by AuthContext once the user is known (login / me) so a user-level
  // preference takes precedence over the stored value.
  const syncFromUser = useCallback((userLocale) => {
    if (!SUPPORTED_LOCALES.includes(userLocale)) return
    setLocaleState(userLocale)
    localStorage.setItem(LOCALE_KEY, userLocale)
    applyDir(userLocale)
  }, [])

  return (
    <LocaleContext.Provider value={{ locale, t, setLocale, syncFromUser }}>
      {children}
    </LocaleContext.Provider>
  )
}

export const useLocale = () => useContext(LocaleContext)
