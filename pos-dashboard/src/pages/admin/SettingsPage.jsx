import { useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, inputCls, labelCls, PrimaryBtn } from '../../components/ui.jsx'
import { CURRENCIES, applyCurrencyConfig } from '../../utils/currency.js'
import { BUSINESS_FLAG_LABELS, businessTypeLabel } from '../../utils/business.js'
import { useBusiness } from '../../context/BusinessContext.jsx'
import BusinessTypeSelector from '../../components/admin/BusinessTypeSelector.jsx'
import { formatDateTime } from '../../utils/date.js'

const TABS = [['business', 'Business'], ['currency', 'Currency'], ['printer', 'Printer'], ['general', 'General']]
const CURRENCY_OPTIONS = Object.values(CURRENCIES).map((c) => ({ code: c.code, label: `${c.code} (${c.symbol.trim()})` }))

export default function SettingsPage() {
  const [tab, setTab] = useState('business')
  const [form, setForm] = useState(null)
  const [busy, setBusy] = useState(false)
  const [refreshing, setRefreshing] = useState(false)
  const [msg, setMsg] = useState('')
  const [err, setErr] = useState('')

  useEffect(() => {
    api.get('/settings/all').then((r) => {
      const d = r.data.data
      setForm({
        ...d,
        // Guard a missing/invalid tax_rate (would otherwise yield NaN).
        tax_rate_percent: Math.round((Number(d.tax_rate) || 0) * 10000) / 100,
        base_currency: d.base_currency || 'PKR',
        exchange_rates: d.exchange_rates || {},
      })
      if (d.currency_config || d.currency) applyCurrencyConfig(d.currency_config || d.currency)
    }).catch((e) => setErr(e.response?.data?.message || 'Failed to load settings'))
  }, [])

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
      await api.put('/settings', {
        business_name: form.business_name, business_address: form.business_address,
        business_phone: form.business_phone, business_email: form.business_email,
        currency: form.currency, base_currency: form.base_currency, exchange_rates: rates,
        invoice_prefix: form.invoice_prefix,
        receipt_width: form.receipt_width, print_receipt: form.print_receipt === '1' || form.print_receipt === true,
        receipt_footer: form.receipt_footer, tax_rate_percent: form.tax_rate_percent,
        // Per-install display overrides (fall back to the currency's defaults).
        currency_symbol: form.currency_symbol ?? cfg.symbol,
        currency_precision: Number(form.currency_precision ?? cfg.precision ?? 2),
        currency_thousands_sep: form.currency_thousands_sep ?? cfg.thousands ?? ',',
        currency_decimal_sep: form.currency_decimal_sep ?? cfg.decimal ?? '.',
        currency_position: form.currency_position ?? cfg.position ?? 'before',
        // Automatic exchange-rate refresh (provider).
        exchange_rates_auto_update: form.exchange_rates_auto_update === true || form.exchange_rates_auto_update === '1',
        exchange_rates_interval_hours: Number(form.exchange_rates_interval_hours || 24),
      })
      setMsg('Settings saved successfully.')
      setForm((f) => ({ ...f, exchange_rates: rates }))
      applyCurrencyConfig({ ...form, base_currency: form.base_currency, exchange_rates: rates })
    } catch (e2) { setErr(e2.response?.data?.message || 'Could not save settings.') } finally { setBusy(false) }
  }

  const refreshRates = async () => {
    setRefreshing(true); setErr(''); setMsg('')
    try {
      const r = await api.post('/settings/refresh-rates')
      const d = r.data.data || {}
      if (d.rates) setForm((f) => ({ ...f, exchange_rates: d.rates, exchange_rates_source: d.source, exchange_rates_updated_at: d.updated_at }))
      setMsg(r.data.message || (r.data.success ? 'Rates refreshed.' : 'Could not refresh rates.'))
      applyCurrencyConfig({ ...(form || {}), exchange_rates: d.rates || (form?.exchange_rates || {}) })
    } catch (e2) {
      setErr(e2.response?.data?.message || 'Could not refresh rates.')
    } finally { setRefreshing(false) }
  }

  if (!form) return <p className="text-sm text-slate-400">Loading…</p>

  const base = form.base_currency || 'PKR'
  const rateInputs = Object.values(CURRENCIES).filter((c) => c.code !== base)

  return (
    <div className="space-y-6">
      <PageHeader title="Settings" subtitle="Business, currency, printer and general configuration" />
      {msg && <div className="bg-emerald-50 text-emerald-700 rounded-xl px-4 py-3 text-sm">{msg}</div>}
      {err && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{err}</div>}

      <div className="flex flex-wrap gap-1 bg-white rounded-xl p-1 ring-1 ring-slate-200 w-fit">
        {TABS.map(([k, l]) => (
          <button key={k} onClick={() => setTab(k)} className={`px-3 py-1.5 rounded-lg text-sm font-medium transition ${tab === k ? 'bg-navy text-white' : 'text-slate-500 hover:text-slate-800'}`}>{l}</button>
        ))}
      </div>

      {tab === 'business' && <BusinessTypeSelector />}
      {tab === 'business' && <BusinessFlags />}

      <form onSubmit={save} className="bg-white rounded-2xl p-6 shadow-sm ring-1 ring-slate-200/60 max-w-2xl space-y-4">
        {tab === 'business' && (
          <>
            <div><label className={labelCls}>Business name</label><input {...field('business_name')} className={inputCls} /></div>
            <div><label className={labelCls}>Address</label><input {...field('business_address')} className={inputCls} /></div>
            <div className="grid grid-cols-2 gap-4">
              <div><label className={labelCls}>Phone</label><input {...field('business_phone')} className={inputCls} /></div>
              <div><label className={labelCls}>Email</label><input {...field('business_email')} className={inputCls} /></div>
            </div>
            <div className="grid grid-cols-2 gap-4">
              <div>
                <label className={labelCls}>Display currency</label>
                <select value={form?.currency ?? 'PKR'} onChange={(e) => setForm((f) => ({ ...f, currency: e.target.value }))} className={inputCls}>
                  {CURRENCY_OPTIONS.map((c) => <option key={c.code} value={c.code}>{c.label}</option>)}
                </select>
                <p className="text-xs text-slate-400 mt-1">Stored amounts are never converted; display values use the exchange rate.</p>
              </div>
              <div><label className={labelCls}>Invoice prefix</label><input {...field('invoice_prefix')} className={inputCls} placeholder="POS-" /></div>
            </div>
          </>
        )}

        {tab === 'currency' && (
          <>
            <div>
              <label className={labelCls}>Base currency (where amounts are stored)</label>
              <select value={base} onChange={(e) => setBase(e.target.value)} className={inputCls}>
                {CURRENCY_OPTIONS.map((c) => <option key={c.code} value={c.code}>{c.label}</option>)}
              </select>
              <p className="text-xs text-slate-400 mt-1">New transactions are stored in this currency. Display values are converted from it.</p>
            </div>
            <div className="grid grid-cols-2 gap-4">
              {rateInputs.map((c) => (
                <div key={c.code}>
                  <label className={labelCls}>1 {c.code} = ? {base}</label>
                  <input
                    type="number" step="0.0001" min="0"
                    value={form.exchange_rates?.[c.code] ?? ''}
                    onChange={(e) => setRate(c.code, e.target.value)}
                    className={inputCls}
                    placeholder="e.g. 278.5"
                  />
                </div>
              ))}
            </div>
            <div className="flex flex-wrap items-center gap-3 pt-1">
              <button
                type="button"
                onClick={refreshRates}
                disabled={refreshing}
                className="rounded-xl bg-white px-4 py-2.5 text-sm font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 transition disabled:opacity-60"
              >
                {refreshing ? 'Refreshing…' : 'Refresh rates from provider'}
              </button>
              {form.exchange_rates_source && (
                <span className="text-xs text-slate-400">
                  Source: {form.exchange_rates_source}
                  {form.exchange_rates_updated_at ? ` · updated ${formatDateTime(form.exchange_rates_updated_at)}` : ''}
                </span>
              )}
            </div>
            <p className="text-xs text-slate-400">Rates are units of base currency per 1 unit of target. If no provider is configured the last saved rate is always reused.</p>

            {/* Automatic provider refresh */}
            <div className="rounded-xl border border-slate-200 p-4 space-y-3">
              <div className="flex items-center justify-between gap-3">
                <div>
                  <p className="text-sm font-semibold text-slate-700">Automatic rate updates</p>
                  <p className="text-xs text-slate-400">Fetch rates from the configured provider on a schedule (requires the scheduler).</p>
                </div>
                <label className="flex items-center gap-2 text-xs text-slate-600">
                  <input
                    type="checkbox"
                    checked={form.exchange_rates_auto_update === true || form.exchange_rates_auto_update === '1'}
                    onChange={(e) => setForm((f) => ({ ...f, exchange_rates_auto_update: e.target.checked ? '1' : '0' }))}
                    className="h-4 w-4 rounded"
                  />
                  Enabled
                </label>
              </div>
              <div className="flex items-center gap-2">
                <label className="text-xs text-slate-500 shrink-0">Refresh every</label>
                <input
                  type="number" min="1" max="168"
                  value={Number(form.exchange_rates_interval_hours || 24)}
                  onChange={(e) => setForm((f) => ({ ...f, exchange_rates_interval_hours: e.target.value }))}
                  className={inputCls + ' !w-24 !py-1.5'}
                />
                <span className="text-xs text-slate-400">hours (last successful refresh is always preserved on failure)</span>
              </div>
            </div>

            {/* Per-install display format overrides */}
            <div className="rounded-xl border border-slate-200 p-4 space-y-3">
              <p className="text-sm font-semibold text-slate-700">Display format overrides</p>
              <div className="grid grid-cols-2 gap-4">
                <div><label className={labelCls}>Symbol</label><input {...field('currency_symbol')} value={form.currency_symbol ?? form.currency_config?.symbol ?? ''} onChange={(e) => setForm((f) => ({ ...f, currency_symbol: e.target.value }))} className={inputCls} placeholder={form.currency_config?.symbol} /></div>
                <div><label className={labelCls}>Decimal precision</label><input type="number" min="0" max="4" value={Number(form.currency_precision ?? form.currency_config?.precision ?? 2)} onChange={(e) => setForm((f) => ({ ...f, currency_precision: e.target.value }))} className={inputCls} /></div>
                <div><label className={labelCls}>Thousands separator</label><input {...field('currency_thousands_sep')} value={form.currency_thousands_sep ?? form.currency_config?.thousands ?? ','} onChange={(e) => setForm((f) => ({ ...f, currency_thousands_sep: e.target.value }))} className={inputCls} maxLength={4} /></div>
                <div><label className={labelCls}>Decimal separator</label><input {...field('currency_decimal_sep')} value={form.currency_decimal_sep ?? form.currency_config?.decimal ?? '.'} onChange={(e) => setForm((f) => ({ ...f, currency_decimal_sep: e.target.value }))} className={inputCls} maxLength={4} /></div>
                <div>
                  <label className={labelCls}>Symbol position</label>
                  <select value={form.currency_position ?? form.currency_config?.position ?? 'before'} onChange={(e) => setForm((f) => ({ ...f, currency_position: e.target.value }))} className={inputCls}>
                    <option value="before">Before amount (e.g. $1,000)</option>
                    <option value="after">After amount (e.g. 1,000 USD)</option>
                  </select>
                </div>
              </div>
              <p className="text-xs text-slate-400">Leave a field unchanged to keep the currency's default. Overrides apply to every amount in the app.</p>
            </div>
          </>
        )}

        {tab === 'printer' && (
          <>
            <div>
              <label className={labelCls}>Receipt width</label>
              <select {...field('receipt_width')} className={inputCls}>
                <option value="80">80mm</option>
                <option value="58">58mm</option>
              </select>
            </div>
            <label className="flex items-center gap-2 text-sm text-slate-700">
              <input type="checkbox" checked={form.print_receipt === '1' || form.print_receipt === true} onChange={(e) => setForm((f) => ({ ...f, print_receipt: e.target.checked ? '1' : '0' }))} className="h-4 w-4" />
              Print receipt automatically after checkout
            </label>
            <div><label className={labelCls}>Receipt footer message</label><input {...field('receipt_footer')} className={inputCls} /></div>
          </>
        )}

        {tab === 'general' && (
          <div>
            <label className={labelCls}>Sales tax rate (%)</label>
            <input type="number" step="0.01" min="0" max="100" {...field('tax_rate_percent')} className={inputCls} />
            <p className="text-xs text-slate-400 mt-1">Applied to every sale. The POS and backend use this value.</p>
          </div>
        )}

        <div className="pt-2">
          <PrimaryBtn type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save Settings'}</PrimaryBtn>
        </div>
      </form>
    </div>
  )
}

// Business-specific configuration options for the ACTIVE business type. The
// backend returns only the active vertical's flags, so irrelevant options for
// other business types never render here. Toggling persists immediately.
function BusinessFlags() {
  const { businessType, settings: biz, reload } = useBusiness()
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
      setMsg('Business option updated.')
    } catch (e) {
      setFlags((f) => ({ ...f, [key]: !next })) // revert on failure
      setErr(e.response?.data?.message || 'Could not update the option.')
    } finally { setBusy(false) }
  }

  const entries = Object.entries(flags)
  if (entries.length === 0) return null

  return (
    <Card className="p-6 max-w-2xl mt-4">
      <div className="flex items-center justify-between gap-3">
        <h3 className="text-base font-bold text-slate-900">Business-specific options</h3>
        <span className="rounded-full bg-emerald-50 px-2.5 py-0.5 text-[10px] font-bold uppercase tracking-wide text-emerald-700">
          {businessTypeLabel(businessType)}
        </span>
      </div>
      <p className="text-sm text-slate-500 mt-0.5">
        Options relevant to the active business type. Only this vertical's options are shown.
      </p>
      {msg && <div className="mt-3 bg-emerald-50 text-emerald-700 rounded-xl px-4 py-3 text-sm">{msg}</div>}
      {err && <div className="mt-3 bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{err}</div>}
      <div className="mt-4 space-y-3">
        {entries.map(([key, val]) => (
          <label key={key} className="flex items-center justify-between gap-3 rounded-xl border border-slate-200 px-4 py-3">
            <span className="text-sm text-slate-700">{BUSINESS_FLAG_LABELS[key] || key}</span>
            <input type="checkbox" checked={!!val} disabled={busy} onChange={() => toggle(key)} className="h-4 w-4 rounded" />
          </label>
        ))}
      </div>
    </Card>
  )
}
