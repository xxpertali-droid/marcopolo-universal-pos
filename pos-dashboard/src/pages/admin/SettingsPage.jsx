import { useEffect, useState } from 'react'
import { useLocation } from 'react-router-dom'
import api from '../../api/client.js'
import { Card, PageHeader, inputCls, labelCls, PrimaryBtn, ErrorBanner } from '../../components/ui.jsx'
import { CURRENCIES, applyCurrencyConfig } from '../../utils/currency.js'
import { BUSINESS_FLAG_LABELS, MODULE_LABELS, businessTypeLabel, normalizeBusinessType, modulesForBusinessType } from '../../utils/business.js'
import { useBusiness } from '../../context/BusinessContext.jsx'
import BusinessTypeSelector from '../../components/admin/BusinessTypeSelector.jsx'
import { formatDateTime } from '../../utils/date.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'

const TABS = [['business', 'settings.tabBusiness'], ['currency', 'settings.tabCurrency'], ['printer', 'settings.tabPrinter'], ['general', 'settings.tabGeneral']]
const CURRENCY_OPTIONS = Object.values(CURRENCIES).map((c) => ({ code: c.code, label: `${c.code} (${c.symbol.trim()})` }))
// Human-readable currency names for the exchange-rate table (spec §5). The
// backend SUPPORTED list carries code/symbol/precision only; names are display
// metadata here so the table can show "US Dollar", "British Pound", etc.
const CURRENCY_NAMES = {
  PKR: 'Pakistani Rupee', USD: 'US Dollar', GBP: 'British Pound', EUR: 'Euro',
  AED: 'UAE Dirham', SAR: 'Saudi Riyal',
}

export default function SettingsPage() {
  const { t } = useLocale()
  const location = useLocation()

  // Each sidebar entry (Business / Printer / General Settings) is a separate
  // route over this SAME page. Map the route to its tab so "General Settings"
  // opens the general tab and "Printer Settings" the printer tab — previously
  // every route defaulted to the Business tab, so they all looked identical.
  const tabForPath = (path) =>
    path.includes('printer-settings') ? 'printer'
      : path.includes('general-settings') ? 'general'
        : 'business'

  const [tab, setTab] = useState(() => tabForPath(location.pathname))

  // Follow the route when the user switches settings entries in the sidebar.
  useEffect(() => {
    setTab(tabForPath(location.pathname))
  }, [location.pathname])
  const [form, setForm] = useState(null)
  const [busy, setBusy] = useState(false)
  const [refreshing, setRefreshing] = useState(false)
  const [msg, setMsg] = useState('')
  const [err, setErr] = useState('')
  // Whether the admin has explicitly changed the display currency in this form.
  // A country change auto-derives the currency but is NOT a manual override, so
  // the backend only marks the currency as manually set when it was truly touched.
  const [currencyTouched, setCurrencyTouched] = useState(false)
  // Searchable / filterable exchange-rate table (spec §5): search text + the
  // active availability filter (all | available | missing).
  const [rateSearch, setRateSearch] = useState('')
  const [rateFilter, setRateFilter] = useState('all')

  useEffect(() => {
    api.get('/settings/all').then((r) => {
      const d = r.data?.data
      if (!d) throw new Error(t('settings.errShape'))
      setForm({
        ...d,
        // Guard a missing/invalid tax_rate (would otherwise yield NaN).
        tax_rate_percent: Math.round((Number(d.tax_rate) || 0) * 10000) / 100,
        base_currency: d.base_currency || 'PKR',
        exchange_rates: d.exchange_rates || {},
      })
      if (d.currency_config || d.currency) applyCurrencyConfig(d.currency_config || d.currency)
    }).catch((e) => {
      // Surface the precise reason, never a generic "failed to load":
      //   - a backend message (e.g. a 4xx/5xx `{success:false, message}`) when present;
      //   - a thrown Error's own message (e.g. the errShape guard above), which has
      //     no axios `.response` but carries the real reason we raised;
      //   - a clear 401 / 403 / network hint otherwise.
      const status = e?.response?.status
      const backendMsg = e?.response?.data?.message
      if (backendMsg) { setErr(backendMsg); return }
      if (e instanceof Error && e.message && !e.response) { setErr(e.message); return }
      if (status === 401) { setErr(t('settings.errUnauthorized')); return }
      if (status === 403) { setErr(t('settings.errForbidden')); return }
      setErr(t('settings.errLoad'))
    })
  }, [t])

  const field = (k) => ({ value: form?.[k] ?? '', onChange: (e) => setForm((f) => ({ ...f, [k]: e.target.value })) })

  // Changing the base currency invalidates cross-rates (they are stored relative
  // to the old base) — clear them so a stale/wrong rate is never silently used.
  const setBase = (code) => setForm((f) => ({ ...f, base_currency: code, exchange_rates: {} }))

  const setRate = (code, v) => setForm((f) => ({ ...f, exchange_rates: { ...(f.exchange_rates || {}), [code]: v } }))

  const save = async (e) => {
    e.preventDefault()
    setBusy(true); setMsg(''); setErr('')
    try {
      const rates = {}
      for (const c of Object.keys(form.exchange_rates || {})) {
        if (form.exchange_rates[c] !== '' && Number(form.exchange_rates[c]) > 0) rates[c] = Number(form.exchange_rates[c])
      }
      const cfg = form.currency_config || {}
      // Resolve the symbol to send. The override follows the ACTIVE currency:
      //  - a symbol the admin typed that differs from BOTH the active currency's
      //    default and the previously-loaded currency's symbol is a genuine
      //    custom override for the active currency → keep it;
      //  - anything else (stale old-currency symbol, or equal to the default) →
      //    send the active currency's intrinsic symbol, so the backend stores no
      //    cross-currency override.
      const activeMeta = CURRENCIES[form.currency] || CURRENCIES[cfg.code] || CURRENCIES.PKR
      const prevMeta = CURRENCIES[cfg.code] || activeMeta
      const typed = form.currency_symbol
      const isCustom = !!typed && typed !== activeMeta.symbol && typed !== prevMeta.symbol
      const symbolOverride = isCustom ? typed : activeMeta.symbol
      const payload = {
        business_name: form.business_name, business_address: form.business_address,
        business_phone: form.business_phone, business_email: form.business_email,
        base_currency: form.base_currency, exchange_rates: rates,
        country: form.country,
        invoice_prefix: form.invoice_prefix,
        receipt_width: form.receipt_width, print_receipt: form.print_receipt === '1' || form.print_receipt === true,
        receipt_footer: form.receipt_footer, tax_rate_percent: form.tax_rate_percent,
        // Per-install display overrides (fall back to the currency's defaults).
        // The symbol override must follow the ACTIVE currency. On a currency
        // switch the form still holds the OLD currency's symbol (e.g. 'Rs' from
        // PKR); sending it would render USD as 'Rs'. Keep only a symbol the admin
        // explicitly typed for the CURRENTLY selected currency; otherwise send
        // that currency's intrinsic symbol (the backend treats an equal-to-default
        // symbol as "no override").
        currency_symbol: symbolOverride,
        // Precision is a display invariant for all six supported currencies
        // (exactly 2 decimal places) — never overridable to another value.
        currency_precision: 2,
        currency_thousands_sep: form.currency_thousands_sep ?? cfg.thousands ?? ',',
        currency_decimal_sep: form.currency_decimal_sep ?? cfg.decimal ?? '.',
        currency_position: form.currency_position ?? cfg.position ?? 'before',
        // Automatic exchange-rate refresh (provider).
        exchange_rates_auto_update: form.exchange_rates_auto_update === true || form.exchange_rates_auto_update === '1',
        exchange_rates_interval_hours: Number(form.exchange_rates_interval_hours || 24),
      }
      // Only send the currency when the admin explicitly chose it. Otherwise the
      // backend auto-derives it from the (possibly changed) country, so a country
      // change is never recorded as a manual currency override.
      if (currencyTouched) payload.currency = form.currency
      await api.put('/settings', payload)
      setMsg(t('settings.msgSaved'))
      // The server has now persisted this base currency. Update the loaded
      // snapshot so the "save the base first" guard on refreshRates() compares
      // against the NEW persisted base — otherwise it keeps firing after a
      // successful save (the guard exists to stop a refresh running against a
      // base that has not been saved yet).
      const savedCurrency = payload.currency ?? form.currency ?? cfg.code
      setForm((f) => ({
        ...f,
        exchange_rates: rates,
        currency_config: {
          ...(f.currency_config || {}),
          base_currency: form.base_currency,
          code: savedCurrency,
          symbol: symbolOverride,
        },
      }))
      // Apply the NEWLY chosen currency (form.currency), never the stale
      // currency_config.code that ...form would otherwise spread first — an
      // admin who switches PKR→USD would otherwise keep seeing PKR until reload.
      applyCurrencyConfig({ ...form, code: form.currency, base_currency: form.base_currency, exchange_rates: rates })
    } catch (e2) { setErr(e2.response?.data?.message || t('settings.errSave')) } finally { setBusy(false) }
  }

  const refreshRates = async () => {
    setRefreshing(true); setErr(''); setMsg('')
    try {
      // A provider refresh derives every rate from the PERSISTED base currency
      // (CurrencyService::refreshFromProvider reads baseCurrency() from the DB).
      // If the admin has changed the base in this form but not yet saved it, a
      // refresh would return rates anchored to the OLD base and the table would
      // show them under the NEW base heading (e.g. "GBP" with PKR-anchored
      // numbers, PKR row = 1). Refuse and ask them to save first instead of
      // displaying wrong rates.
      const persistedBase = String(form?.currency_config?.base_currency || '').toUpperCase()
      const formBase = String(form?.base_currency || '').toUpperCase()
      if (persistedBase && formBase && formBase !== persistedBase) {
        setErr(t('settings.refreshSaveBaseFirst', { base: formBase }))
        return
      }
      const r = await api.post('/settings/refresh-rates')
      const d = r.data.data || {}
      if (d.rates) setForm((f) => ({ ...f, exchange_rates: d.rates, exchange_rates_source: d.source, exchange_rates_updated_at: d.updated_at, exchange_rates_status: d.status || f.exchange_rates_status }))
      setMsg(r.data.message || (r.data.success ? t('settings.msgRatesRefreshed') : t('settings.errRates')))
      applyCurrencyConfig({ ...(form || {}), exchange_rates: d.rates || (form?.exchange_rates || {}) })
    } catch (e2) {
      setErr(e2.response?.data?.message || t('settings.errRates'))
    } finally { setRefreshing(false) }
  }

  if (!form) {
    // Load failed → surface the actual error (don't hide it behind infinite "Loading…").
    return err
      ? (
        <div className="max-w-2xl mx-auto p-6">
          <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{err}</div>
          <button
            type="button"
            onClick={() => { setErr(''); window.location.reload() }}
            className="mt-3 text-sm font-semibold text-navy hover:underline"
          >
            {t('common.retry')}
          </button>        </div>
      )
      : <p className="text-sm text-slate-400">{t('common.loading')}…</p>
  }

  const base = form.base_currency || 'PKR'
  // Spec §5: a searchable exchange-rate table. Every supported currency is a
  // row; a row with a saved rate is "available", without one it is "missing"
  // (never invented — a missing rate simply shows no value and the Status
  // column reflects it). Manual rate editing is retained per-row (an admin may
  // still set a rate explicitly), but the 60+ blanket inputs are gone.
  const rateStatus = form.exchange_rates_status || {}
  const missingRates = new Set(rateStatus.unsupported_currencies || [])
  const rows = Object.values(CURRENCIES)
    .map((c) => ({
      ...c,
      name: CURRENCY_NAMES[c.code] || c.code,
      hasRate: c.code === base || Number(form.exchange_rates?.[c.code]) > 0,
      rate: c.code === base ? 1 : Number(form.exchange_rates?.[c.code]) || null,
    }))
    .filter((c) => {
      if (rateFilter === 'available') return c.hasRate
      if (rateFilter === 'missing') return !c.hasRate
      return true
    })
    .filter((c) => {
      if (!rateSearch.trim()) return true
      const q = rateSearch.trim().toLowerCase()
      return c.code.toLowerCase().includes(q) || c.name?.toLowerCase().includes(q) || c.symbol.toLowerCase().includes(q)
    })

  return (
    <div className="space-y-6">
      <PageHeader title={t('settings.title')} subtitle={t('settings.subtitle')} />
      {msg && <div className="bg-emerald-50 text-emerald-700 rounded-xl px-4 py-3 text-sm">{msg}</div>}
      {err && <ErrorBanner message={err} />}

      <div className="flex flex-wrap gap-1 bg-white rounded-xl p-1 ring-1 ring-slate-200 w-fit">
        {TABS.map(([k, l]) => (
          <button key={k} onClick={() => setTab(k)} className={`px-3 py-1.5 rounded-lg text-sm font-medium transition ${tab === k ? 'bg-navy text-white' : 'text-slate-500 hover:text-slate-800'}`}>{t(l)}</button>
        ))}
      </div>

      {tab === 'business' && <BusinessTypeSelector />}
      {tab === 'business' && <BusinessModules />}
      {tab === 'business' && <BusinessFlags />}

      <form onSubmit={save} className="bg-white rounded-2xl p-6 shadow-sm ring-1 ring-slate-200/60 max-w-2xl space-y-4">
        {tab === 'business' && (
          <>
            <div><label className={labelCls}>{t('settings.businessName')}</label><input {...field('business_name')} className={inputCls} /></div>
            <div><label className={labelCls}>{t('settings.address')}</label><input {...field('business_address')} className={inputCls} /></div>
            <div className="grid grid-cols-2 gap-4">
              <div><label className={labelCls}>{t('settings.phone')}</label><input {...field('business_phone')} className={inputCls} /></div>
              <div><label className={labelCls}>{t('settings.email')}</label><input {...field('business_email')} className={inputCls} /></div>
            </div>
            <div>
              <label className={labelCls}>{t('settings.country')}</label>
              <select
                value={form?.country ?? ''}
                onChange={(e) => {
                  const code = e.target.value
                  setForm((f) => {
                    // Auto-derive the display currency from the selected country
                    // UNLESS the admin has explicitly chosen a currency (mirrors
                    // CurrencyService::applyAutoCurrency on the backend — a manual
                    // choice is never silently replaced). A country whose official
                    // currency is NOT supported (e.g. IN → INR) never sets an
                    // unsupported currency: the current currency is kept.
                    const countryCur = f.countries?.[code]?.[1]
                    const cur = f.currency_manually_set
                      ? f.currency
                      : (CURRENCIES[countryCur] ? countryCur : f.currency)
                    return { ...f, country: code, currency: cur }
                  })
                  setCurrencyTouched(false)
                }}
                className={inputCls}
              >
                {(form?.countries ? Object.entries(form.countries) : []).map(([code, [name, cur]]) => (
                  <option key={code} value={code}>{name} ({code})</option>
                ))}
              </select>
              <p className="text-xs text-slate-400 mt-1">
                {form?.country_configured
                  ? t('settings.countryDetected')
                  : t('settings.countryNote')}
              </p>
            </div>
            <div className="grid grid-cols-2 gap-4">
              <div>
                <label className={labelCls}>{t('settings.displayCurrency')}</label>
                <select value={form?.currency ?? 'PKR'} onChange={(e) => { setCurrencyTouched(true); setForm((f) => ({ ...f, currency: e.target.value })) }} className={inputCls}>
                  {CURRENCY_OPTIONS.map((c) => <option key={c.code} value={c.code}>{c.label}</option>)}
                </select>
                <p className="text-xs text-slate-400 mt-1">{t('settings.currencyNote')}</p>
              </div>
              <div><label className={labelCls}>{t('settings.invoicePrefix')}</label><input {...field('invoice_prefix')} className={inputCls} placeholder="POS-" /></div>
            </div>
          </>
        )}

        {tab === 'currency' && (
          <>
            <div>
              <label htmlFor="settings-base-currency" className={labelCls}>{t('settings.baseCurrency')}</label>
              <select id="settings-base-currency" value={base} onChange={(e) => setBase(e.target.value)} className={inputCls}>
                {CURRENCY_OPTIONS.map((c) => <option key={c.code} value={c.code}>{c.label}</option>)}
              </select>
              <p className="text-xs text-slate-400 mt-1">{t('settings.baseCurrencyNote')}</p>
            </div>

            {/* Refresh status strip (spec §5): last update, provider, next
                scheduled refresh, failed/unsupported counts. */}
            <div className="rounded-xl border border-slate-200 p-4 space-y-2 text-sm">
              <div className="flex flex-wrap items-center gap-x-6 gap-y-1">
                <span className="text-slate-500">
                  {t('settings.lastSuccessful')}:{' '}
                  <span className="font-medium text-slate-700">
                    {form.exchange_rates_updated_at ? formatDateTime(form.exchange_rates_updated_at) : t('settings.never')}
                  </span>
                </span>
                <span className="text-slate-500">
                  {t('settings.dataProvider')}:{' '}
                  <span className="font-medium text-slate-700">{form.exchange_rates_source || t('settings.none')}</span>
                </span>
                {rateStatus.next_scheduled && (
                  <span className="text-slate-500">
                    {t('settings.nextScheduled')}:{' '}
                    <span className="font-medium text-slate-700">{formatDateTime(rateStatus.next_scheduled)}</span>
                  </span>
                )}
              </div>
              <div className="flex flex-wrap items-center gap-x-6 gap-y-1 text-xs text-slate-400">
                <span>{t('settings.failedRefreshes', { count: rateStatus.failed_refreshes ?? 0 })}</span>
                <span>{t('settings.unsupportedCount', { count: rateStatus.unsupported_count ?? 0 })}</span>
                <span>{t('settings.availableCount', { count: rows.filter((r) => r.hasRate).length, total: Object.keys(CURRENCIES).length })}</span>
              </div>
            </div>

            {/* Search + filter (spec §5) */}
            <div className="flex flex-wrap items-center gap-3">
              <input
                type="search"
                value={rateSearch}
                onChange={(e) => setRateSearch(e.target.value)}
                placeholder={t('settings.searchCurrency')}
                className={inputCls + ' !w-56'}
              />
              <select value={rateFilter} onChange={(e) => setRateFilter(e.target.value)} className={inputCls + ' !w-40'}>
                <option value="all">{t('settings.filterAll')}</option>
                <option value="available">{t('settings.filterAvailable')}</option>
                <option value="missing">{t('settings.filterMissing')}</option>
              </select>
              <button
                type="button"
                onClick={refreshRates}
                disabled={refreshing}
                className="rounded-xl bg-navy px-4 py-2.5 text-sm font-medium text-white hover:bg-navy/90 transition disabled:opacity-60"
              >
                {refreshing ? t('settings.refreshing') : t('settings.refreshRates')}
              </button>
            </div>

            {/* Exchange-rate table: Currency | Code | Symbol | Exchange Rate | Provider | Last Updated | Status */}
            <div className="overflow-x-auto rounded-xl border border-slate-200">
              <table className="w-full min-w-[720px] text-sm">
                <thead>
                  <tr className="bg-slate-50 text-start text-xs uppercase tracking-wide text-slate-500">
                    <th className="whitespace-nowrap px-3 py-2 font-medium">{t('settings.thCurrency')}</th>
                    <th className="whitespace-nowrap px-3 py-2 font-medium">{t('settings.thCode')}</th>
                    <th className="whitespace-nowrap px-3 py-2 font-medium">{t('settings.thSymbol')}</th>
                    <th className="whitespace-nowrap px-3 py-2 font-medium">{t('settings.thRate')}</th>
                    <th className="whitespace-nowrap px-3 py-2 font-medium">{t('settings.thProvider')}</th>
                    <th className="whitespace-nowrap px-3 py-2 font-medium">{t('settings.thUpdated')}</th>
                    <th className="whitespace-nowrap px-3 py-2 font-medium">{t('settings.thStatus')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {rows.map((c) => (
                    <tr key={c.code} className="hover:bg-slate-50/60">
                      <td className="whitespace-nowrap px-3 py-2 text-slate-700">{c.name || c.code}</td>
                      <td className="whitespace-nowrap px-3 py-2 font-medium text-slate-800">{c.code}</td>
                      <td className="whitespace-nowrap px-3 py-2 text-slate-500">{c.symbol.trim()}</td>
                      <td className="whitespace-nowrap px-3 py-2">
                        {c.code === base ? (
                          <span className="text-slate-400">1 {c.code} = 1 {base}</span>
                        ) : (
                          <input
                            // Provider-derived rates are rounded to 8 decimals
                            // (CurrencyService::setRates), so a fixed step like
                            // 0.0001 rejects valid values (e.g. 0.00334) with the
                            // browser's native "nearest valid value" error and
                            // blocks saving. step="any" lets the backend's own
                            // numeric|gt:0 validation be the gate instead.
                            type="number" step="any" min="0"
                            value={form.exchange_rates?.[c.code] ?? ''}
                            onChange={(e) => setRate(c.code, e.target.value)}
                            className={inputCls + ' !py-1 !w-40'}
                            placeholder={t('settings.ratePlaceholder')}
                          />
                        )}
                      </td>
                      <td className="whitespace-nowrap px-3 py-2 text-slate-500">{c.code === base ? '—' : (form.exchange_rates_source || t('settings.none'))}</td>
                      <td className="whitespace-nowrap px-3 py-2 text-slate-500">
                        {c.code === base
                          ? '—'
                          : (form.exchange_rates_updated_at ? formatDateTime(form.exchange_rates_updated_at) : t('settings.never'))}
                      </td>
                      <td className="whitespace-nowrap px-3 py-2">
                        {c.hasRate
                          ? <span className="inline-flex items-center gap-1 text-emerald-600 text-xs font-medium">{t('settings.available')}</span>
                          : <span className="inline-flex items-center gap-1 text-amber-600 text-xs font-medium">{t('settings.missing')}</span>}
                      </td>
                    </tr>
                  ))}
                  {rows.length === 0 && (
                    <tr><td colSpan={7} className="px-3 py-6 text-center text-sm text-slate-400">{t('settings.noMatches')}</td></tr>
                  )}
                </tbody>
              </table>
            </div>

            <p className="text-xs text-slate-400">{t('settings.rateNote')}</p>

            {/* Automatic provider refresh */}
            <div className="rounded-xl border border-slate-200 p-4 space-y-3">
              <div className="flex items-center justify-between gap-3">
                <div>
                  <p className="text-sm font-semibold text-slate-700">{t('settings.autoTitle')}</p>
                  <p className="text-xs text-slate-400">{t('settings.autoDesc')}</p>
                </div>
                <label className="flex items-center gap-2 text-xs text-slate-600">
                  <input
                    type="checkbox"
                    checked={form.exchange_rates_auto_update === true || form.exchange_rates_auto_update === '1'}
                    onChange={(e) => setForm((f) => ({ ...f, exchange_rates_auto_update: e.target.checked ? '1' : '0' }))}
                    className="h-4 w-4 rounded"
                  />
                  {t('settings.enabled')}
                </label>
              </div>
              <div className="flex items-center gap-2">
                <label className="text-xs text-slate-500 shrink-0">{t('settings.refreshEvery')}</label>
                <input
                  type="number" min="1" max="168"
                  value={Number(form.exchange_rates_interval_hours || 24)}
                  onChange={(e) => setForm((f) => ({ ...f, exchange_rates_interval_hours: e.target.value }))}
                  className={inputCls + ' !w-24 !py-1.5'}
                />
                <span className="text-xs text-slate-400">{t('settings.hours')}</span>
              </div>
            </div>

            {/* Per-install display format overrides */}
            <div className="rounded-xl border border-slate-200 p-4 space-y-3">
              <p className="text-sm font-semibold text-slate-700">{t('settings.displayOverrides')}</p>
              <div className="grid grid-cols-2 gap-4">
                <div><label className={labelCls}>{t('settings.symbol')}</label><input {...field('currency_symbol')} value={form.currency_symbol ?? form.currency_config?.symbol ?? ''} onChange={(e) => setForm((f) => ({ ...f, currency_symbol: e.target.value }))} className={inputCls} placeholder={form.currency_config?.symbol} /></div>
                <div><label className={labelCls}>{t('settings.decimalPrecision')}</label><input type="number" min="0" max="4" value={2} disabled className={inputCls + ' opacity-60'} /></div>
                <div><label className={labelCls}>{t('settings.thousandsSep')}</label><input {...field('currency_thousands_sep')} value={form.currency_thousands_sep ?? form.currency_config?.thousands ?? ','} onChange={(e) => setForm((f) => ({ ...f, currency_thousands_sep: e.target.value }))} className={inputCls} maxLength={4} /></div>
                <div><label className={labelCls}>{t('settings.decimalSep')}</label><input {...field('currency_decimal_sep')} value={form.currency_decimal_sep ?? form.currency_config?.decimal ?? '.'} onChange={(e) => setForm((f) => ({ ...f, currency_decimal_sep: e.target.value }))} className={inputCls} maxLength={4} /></div>
                <div>
                  <label className={labelCls}>{t('settings.symbolPosition')}</label>
                  <select value={form.currency_position ?? form.currency_config?.position ?? 'before'} onChange={(e) => setForm((f) => ({ ...f, currency_position: e.target.value }))} className={inputCls}>
                    <option value="before">{t('settings.positionBefore')}</option>
                    <option value="after">{t('settings.positionAfter')}</option>
                  </select>
                </div>
              </div>
              <p className="text-xs text-slate-400">{t('settings.overrideNote')}</p>
            </div>
          </>
        )}

        {tab === 'printer' && (
          <>
            <div>
              <label className={labelCls}>{t('settings.receiptWidth')}</label>
              <select {...field('receipt_width')} className={inputCls}>
                <option value="80">80mm</option>
                <option value="58">58mm</option>
              </select>
            </div>
            <label className="flex items-center gap-2 text-sm text-slate-700">
              <input type="checkbox" checked={form.print_receipt === '1' || form.print_receipt === true} onChange={(e) => setForm((f) => ({ ...f, print_receipt: e.target.checked ? '1' : '0' }))} className="h-4 w-4" />
              {t('settings.printReceipt')}
            </label>
            <div><label className={labelCls}>{t('settings.receiptFooter')}</label><input {...field('receipt_footer')} className={inputCls} /></div>
          </>
        )}

        {tab === 'general' && (
          <div>
            <label className={labelCls}>{t('settings.taxRate')}</label>
            <input type="number" step="0.01" min="0" max="100" {...field('tax_rate_percent')} className={inputCls} />
            <p className="text-xs text-slate-400 mt-1">{t('settings.taxRateNote')}</p>
          </div>
        )}

        <div className="pt-2">
          <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('settings.saveSettings')}</PrimaryBtn>
        </div>
      </form>
    </div>
  )
}

// Module activation for the ACTIVE business type. The module list comes from
// the backend's authoritative module_catalog (the per-vertical map that also
// drives nav + route + API gating), so the wizard, the selector and this
// activation panel always agree. Toggling persists an admin override for the
// active vertical only (PUT /settings { module_overrides: { key: bool } }) and
// reloads the business context — the sidebar, route guard and API gate update
// immediately with no browser refresh.
function BusinessModules() {
  const { businessType, settings: biz, reload } = useBusiness()
  const { t } = useLocale()
  const [busy, setBusy] = useState(false)
  const [msg, setMsg] = useState('')
  const [err, setErr] = useState('')

  // Authoritative per-vertical map from the backend, falling back to the
  // mirrored static map when the snapshot has not loaded yet.
  const type = normalizeBusinessType(businessType)
  const catalog = biz?.module_catalog?.[businessType] || biz?.module_catalog?.[type] || modulesForBusinessType(type)
  const active = biz?.active_modules || {}
  const entries = Object.entries(catalog || {})

  const toggle = async (key) => {
    const next = !active[key]
    setBusy(true); setMsg(''); setErr('')
    try {
      await api.put('/settings', { module_overrides: { [key]: next } })
      await reload()
      setMsg(t('settings.msgModuleUpdated'))
    } catch (e) {
      setErr(e.response?.data?.message || t('settings.errModule'))
    } finally { setBusy(false) }
  }

  if (entries.length === 0) return null

  return (
    <Card className="p-6 max-w-2xl mt-4">
      <div className="flex items-center justify-between gap-3">
        <h3 className="text-base font-bold text-slate-900">{t('settings.bizModules')}</h3>
        <span className="rounded-full bg-emerald-50 px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wide text-emerald-700">
          {businessTypeLabel(businessType, t)}
        </span>
      </div>
      <p className="text-sm text-slate-500 mt-0.5">{t('settings.bizModulesNote')}</p>
      {msg && <div className="mt-3 bg-emerald-50 text-emerald-700 rounded-xl px-4 py-3 text-sm">{msg}</div>}
      {err && <ErrorBanner message={err} className="mt-3" />}
      <div className="mt-4 space-y-3">
        {entries.map(([key]) => {
          // Translated label when a settings.module.<key> entry exists, else
          // the canonical MODULE_LABELS name (never the raw key).
          const tr = t(`settings.module.${key}`)
          const text = tr === `settings.module.${key}` ? (MODULE_LABELS[key] || key) : tr
          return (
            <label key={key} className="flex items-center justify-between gap-3 rounded-xl border border-slate-200 px-4 py-3">
              <span className="text-sm text-slate-700">{text}</span>
              <input type="checkbox" checked={!!active[key]} disabled={busy} onChange={() => toggle(key)} className="h-4 w-4 rounded" />
            </label>
          )
        })}
      </div>
    </Card>
  )
}

// Business-specific configuration options for the ACTIVE business type. The
// backend returns only the active vertical's flags, so irrelevant options for
// other business types never render here. Toggling persists immediately.
function BusinessFlags() {
  const { businessType, settings: biz, reload } = useBusiness()
  const { t } = useLocale()
  const [flags, setFlags] = useState({})
  const [busy, setBusy] = useState(false)
  const [msg, setMsg] = useState('')
  const [err, setErr] = useState('')

  useEffect(() => { setFlags(biz?.business_flags || {}) }, [biz?.business_flags])

  const toggle = async (key) => {
    const next = !flags[key]
    setFlags((f) => ({ ...f, [key]: next }))
    setBusy(true); setMsg(''); setErr('')
    try {
      await api.put('/settings', { [key]: next })
      await reload()
      setMsg(t('settings.msgOptionUpdated'))
    } catch (e) {
      setFlags((f) => ({ ...f, [key]: !next })) // revert on failure
      setErr(e.response?.data?.message || t('settings.errOption'))
    } finally { setBusy(false) }
  }

  const entries = Object.entries(flags)
  if (entries.length === 0) return null

  return (
    <Card className="p-6 max-w-2xl mt-4">
      <div className="flex items-center justify-between gap-3">
        <h3 className="text-base font-bold text-slate-900">{t('settings.bizOptions')}</h3>
        <span className="rounded-full bg-emerald-50 px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wide text-emerald-700">
          {businessTypeLabel(businessType, t)}
        </span>
      </div>
      <p className="text-sm text-slate-500 mt-0.5">
        {t('settings.bizOptionsNote')}
      </p>
      {msg && <div className="mt-3 bg-emerald-50 text-emerald-700 rounded-xl px-4 py-3 text-sm">{msg}</div>}
      {err && <ErrorBanner message={err} className="mt-3" />}
      <div className="mt-4 space-y-3">
        {entries.map(([key, val]) => (
          <label key={key} className="flex items-center justify-between gap-3 rounded-xl border border-slate-200 px-4 py-3">
            <span className="text-sm text-slate-700">{BUSINESS_FLAG_LABELS[key] ? t(`settings.flag.${key}`) : key}</span>
            <input type="checkbox" checked={!!val} disabled={busy} onChange={() => toggle(key)} className="h-4 w-4 rounded" />
          </label>
        ))}
      </div>
    </Card>
  )
}
