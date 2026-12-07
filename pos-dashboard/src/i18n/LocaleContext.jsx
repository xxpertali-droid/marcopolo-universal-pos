import { createContext, useCallback, useContext, useEffect, useState } from 'react'
import api, { getToken } from '../api/client.js'
import { dictionaries } from './dictionaries.js'

export const SUPPORTED_LOCALES = ['en', 'roman-ur', 'ur']
const LOCALE_KEY = 'marcopolo:locale'

const LocaleContext = createContext(null)

const applyDir = (locale) => {
  document.documentElement.setAttribute('dir', locale === 'ur' ? 'rtl' : 'ltr')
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
    const dict = dictionaries[locale] || dictionaries.en
    const str = dict[key] != null ? dict[key] : (dictionaries.en[key] != null ? dictionaries.en[key] : key)
    if (!vars) return str
    // Interpolate {n}/{cur}/{last}/… placeholders; existing callers that use
    // `.replace()` manually keep working (a no-op replace on a bare string).
    return str.replace(/\{(\w+)\}/g, (m, k) => (vars[k] != null ? String(vars[k]) : m))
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
