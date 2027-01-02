import { useCallback, useEffect, useRef, useState } from 'react'
import api from '../api/client.js'
import { useAuth } from '../context/AuthContext.jsx'
import { useBusiness } from '../context/BusinessContext.jsx'
import { useLocale } from '../i18n/LocaleContext.jsx'
import {
  CURRENCY_OPTIONS,
  applyCurrencySwitch,
  getCurrencyConfig,
  isDisplayCurrencyActive,
  restoreCurrencyConfig,
  useCurrency,
} from '../utils/currency.js'
import { roleAtLeast } from '../utils/business.js'
import SelectMenu from './SelectMenu.jsx'
import { Icon } from '../icons.jsx'

const ERROR_TIMEOUT_MS = 5000

/**
 * Compact display-currency picker for the Topbar and POS header, placed beside
 * the Language and Font-size controls.
 *
 * It drives the existing Global Currency Engine — there is no second currency
 * system here:
 *   - the active code/symbol/rates come from `utils/currency.js` (the same
 *     store every monetary value on screen reads through `formatMoney`), so a
 *     switch re-renders every visible amount immediately, with no reload;
 *   - the choice is persisted through the existing `PUT /settings { currency }`
 *     API (admin-only, like every other business setting), and the canonical
 *     snapshot is reloaded so symbol overrides/rates stay in sync;
 *   - a failed save rolls the store back and surfaces the error.
 *
 * Non-admin users see the current currency read-only: changing it is a
 * business-wide setting that also drives the backend's sale-time currency
 * snapshot, so a cashier must not be able to diverge from it.
 */
export default function CurrencySelector({ dark = false }) {
  const { t } = useLocale()
  const { user } = useAuth() || {}
  const { reload } = useBusiness() || {}
  const { config } = useCurrency()
  const [saving, setSaving] = useState(false)
  const [err, setErr] = useState('')
  const timerRef = useRef(null)

  useEffect(() => () => { if (timerRef.current) clearTimeout(timerRef.current) }, [])

  const canEdit = roleAtLeast(user?.role, 'admin')
  const base = config.baseCurrency || 'PKR'
  const rateAvailable = useCallback((code) => {
    const c = String(code || '').toUpperCase()
    return c === base || Number((config.rates && config.rates[c]) || 0) > 0
  }, [base, config.rates])

  const showError = useCallback((message) => {
    setErr(message)
    if (timerRef.current) clearTimeout(timerRef.current)
    timerRef.current = setTimeout(() => setErr(''), ERROR_TIMEOUT_MS)
  }, [])

  const handleChange = async (code) => {
    if (!canEdit || saving) return
    const next = String(code || '').toUpperCase()
    if (next === String(config.code || '').toUpperCase()) return
    const prev = applyCurrencySwitch(next)
    if (!prev) return
    setSaving(true)
    setErr('')
    try {
      // Existing Global Currency Engine API — persist the business display
      // currency. The backend broadcasts the new config to every client.
      await api.put('/settings', { currency: next })
      // Pull the canonical snapshot (symbol override, rates) so this tab
      // agrees with the server even when the realtime fan-out is offline.
      await reload?.()
      // If the chosen currency still has no exchange rate (e.g. the base
      // currency was just changed, which clears rates), amounts would fall
      // back to the base currency. Reuse the existing provider-refresh endpoint
      // so the switch actually converts — best effort: a non-super-owner or a
      // provider outage just leaves the "No rate" hint in place.
      const after = getCurrencyConfig()
      if (!isDisplayCurrencyActive({ ...after, code: next })) {
        try {
          await api.post('/settings/refresh-rates')
          await reload?.()
        } catch { /* no rate — the selector keeps its no-rate hint */ }
      }
    } catch (e) {
      restoreCurrencyConfig(prev)
      showError(e?.response?.data?.message || t('topbar.currencySaveError'))
    } finally {
      setSaving(false)
    }
  }

  const options = CURRENCY_OPTIONS.map((c) => {
    const hasRate = rateAvailable(c.code)
    return {
      value: c.code,
      label: `${c.code} — ${t(`currency.${c.code}`)}`,
      description: hasRate ? c.symbol : t('topbar.currencyNoRateOption', { base }),
      leading: (
        <span
          className="flex h-7 w-9 shrink-0 items-center justify-center rounded-lg bg-navy-50 text-[11px] font-bold text-navy"
          aria-hidden="true"
        >
          {c.glyph}
        </span>
      ),
      trigger: (
        <span className="inline-flex items-center gap-1.5">
          <span className="text-sm font-bold leading-none">{c.glyph}</span>
          <span>{c.code}</span>
          {!hasRate && <span className="h-1.5 w-1.5 rounded-full bg-amber-500" aria-hidden="true" />}
        </span>
      ),
    }
  })

  const activeCode = String(config.code || base).toUpperCase()
  const current = CURRENCY_OPTIONS.find((c) => c.code === activeCode) || CURRENCY_OPTIONS[0]
  const activeOk = isDisplayCurrencyActive(config)
  const disabled = !canEdit || saving
  const title = !canEdit
    ? t('topbar.currencyAdminOnly')
    : (activeOk ? undefined : t('topbar.currencyNoRate', { code: current.code, base }))

  return (
    <div className="relative flex items-center">
      <SelectMenu
        value={activeCode}
        onChange={handleChange}
        label={t('topbar.currency')}
        title={title}
        disabled={disabled}
        tone={dark ? 'dark' : 'light'}
        menuMinWidth={248}
        leading={<Icon name="coins" className={`h-4 w-4 ${dark ? 'text-slate-200' : 'text-navy'}`} />}
        options={options}
      />
      {err && (
        <div
          role="alert"
          className="absolute end-0 top-full z-40 mt-2 w-64 rounded-xl border border-crimson-100 bg-white px-3 py-2 text-xs font-medium text-crimson-700 shadow-[0_12px_32px_-12px_rgba(16,14,46,0.35)]"
        >
          {err}
        </div>
      )}
    </div>
  )
}
