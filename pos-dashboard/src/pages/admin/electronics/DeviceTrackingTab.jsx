import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt } from '../../../components/ui.jsx'
import { useCurrency } from '../../../utils/currency.js'

const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || []))

// Device tracking: IMEI lookup, lifecycle timeline, used/refurbished inventory,
// activation and customer device history.
export default function DeviceTrackingTab() {
  useCurrency()
  const { t } = useLocale()
  const [query, setQuery] = useState('')
  const [result, setResult] = useState(null)
  const [used, setUsed] = useState([])
  const [phone, setPhone] = useState('')
  const [customerDevices, setCustomerDevices] = useState(null)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const loadUsed = useCallback(async () => {
    try {
      const r = await api.get('/electronics/used-devices')
      setUsed(toList(r.data?.data))
    } catch (e) { setError(e.response?.data?.message || t('electronics.errLoadDevices')) }
  }, [t])
  useEffect(() => { loadUsed() }, [loadUsed])

  const lookup = async (e) => {
    e.preventDefault(); setError(''); setMsg('')
    try {
      const r = await api.get('/electronics/device/lookup', { params: { query } })
      setResult(r.data?.data)
      if (!r.data?.data) setMsg(t('electronics.noDeviceFound'))
    } catch (e2) { setError(e2.response?.data?.message || t('electronics.errLookupDevice')) }
  }

  const act = async (path, body) => {
    setError(''); setMsg('')
    try {
      const r = await api.post(path, body || {})
      setMsg(r.data?.message || t('common.done'))
      loadUsed()
    } catch (e) { setError(e.response?.data?.message || t('electronics.errDeviceAction')) }
  }

  const lookupCustomer = async (e) => {
    e.preventDefault(); setError(''); setMsg('')
    try {
      const r = await api.get('/electronics/customers/devices-by-phone', { params: { phone } })
      setCustomerDevices(r.data?.data)
    } catch (e2) { setError(e2.response?.data?.message || t('electronics.errCustomerDevices')) }
  }

  return (
    <div className="space-y-4">
      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-4">{t('electronics.lookupDeviceTitle')}</h3>
        <form onSubmit={lookup} className="flex flex-wrap items-end gap-3">
          <div className="flex-1 min-w-[220px]">
            <label className={labelCls} htmlFor="el-lookup-query">{t('electronics.imeiOrSerial')}</label>
            <input id="el-lookup-query" className={inputCls} value={query} onChange={(e) => setQuery(e.target.value)} placeholder={t('electronics.imeiPlaceholder')} required />
          </div>
          <PrimaryBtn type="submit">{t('common.lookup')}</PrimaryBtn>
        </form>
        {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
        {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}

        {result && (
          <div className="mt-5 rounded-lg border border-slate-200 p-4 bg-slate-50/50 space-y-2 text-sm">
            <p className="font-mono text-slate-800">{result.serial.serial_number}</p>
            <p className="text-slate-500">{result.serial.product?.name || '—'} · {t('electronics.condition')}: {t(`electronics.condition.${result.serial.condition || 'new'}`)}</p>
            {result.serial.imei1 && <p className="text-slate-500">IMEI 1: <span className="font-mono">{result.serial.imei1}</span></p>}
            {result.serial.imei2 && <p className="text-slate-500">IMEI 2: <span className="font-mono">{result.serial.imei2}</span></p>}
            {result.serial.customer && <p className="text-slate-500">{t('electronics.owner')}: {result.serial.customer.name} ({result.serial.customer.phone || '—'})</p>}
            {result.warranty && <p className="text-slate-500">{t('electronics.tabWarranties')}: {result.warranty.start_date} → {result.warranty.end_date} ({t(`electronics.status.${result.warranty.status}`)})</p>}
            <p className="text-xs text-slate-400">{t('electronics.eventsCount', { count: result.events?.length || 0 })}</p>
            {(result.events || []).slice(0, 12).map((ev) => (
              <p key={ev.id} className="text-xs text-slate-500">• {ev.event} — {ev.description || ''}</p>
            ))}
          </div>
        )}
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-4">{t('electronics.usedDevicesTitle')}</h3>
        {used.length === 0 ? <EmptyState label={t('electronics.emptyUsedDevices')} /> : (
          <div className="overflow-auto rounded-lg border border-slate-200">
            <div className="overflow-x-auto"><table className="w-full text-sm">
              <thead className="bg-slate-50 text-slate-500 text-start">
                <tr>
                  <th className="px-3 py-2 font-medium">{t('electronics.serialImei')}</th>
                  <th className="px-3 py-2 font-medium">{t('common.product')}</th>
                  <th className="px-3 py-2 font-medium">{t('electronics.condition')}</th>
                  <th className="px-3 py-2 font-medium">{t('common.status')}</th>
                  <th className="px-3 py-2 font-medium text-end">{t('electronics.cost')}</th>
                  <th className="px-3 py-2 font-medium text-end">{t('common.actions')}</th>
                </tr>
              </thead>
              <tbody>
                {used.map((s) => (
                  <tr key={s.id} className="border-t border-slate-100">
                    <td className="px-3 py-2 font-mono text-slate-700">{s.serial_number}</td>
                    <td className="px-3 py-2 text-slate-500">{s.product?.name || '—'}</td>
                    <td className="px-3 py-2 text-slate-500">{t(`electronics.condition.${s.condition || 'new'}`)}</td>
                    <td className="px-3 py-2 text-slate-500">{t(`electronics.status.${s.status}`)}</td>
                    <td className="px-3 py-2 text-end">{fmt(s.cost_price)}</td>
                    <td className="px-3 py-2 text-end space-x-1">
                      {!s.activated_at && <GhostBtn onClick={() => act(`/electronics/serials/${s.id}/activate`)} className="!py-1 !px-2 text-xs">{t('electronics.activate')}</GhostBtn>}
                      {s.condition !== 'refurbished' && <GhostBtn onClick={() => act(`/electronics/serials/${s.id}/refurbish`, { grade: 'A' })} className="!py-1 !px-2 text-xs">{t('electronics.refurbish')}</GhostBtn>}
                      <GhostBtn onClick={() => act(`/electronics/serials/${s.id}/scrap`)} className="!py-1 !px-2 text-xs">{t('electronics.scrap')}</GhostBtn>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table></div>
          </div>
        )}
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-4">{t('electronics.customerDevicesTitle')}</h3>
        <form onSubmit={lookupCustomer} className="flex flex-wrap items-end gap-3">
          <div className="flex-1 min-w-[200px]">
            <label className={labelCls} htmlFor="el-customer-phone">{t('common.phone')}</label>
            <input id="el-customer-phone" className={inputCls} value={phone} onChange={(e) => setPhone(e.target.value)} required />
          </div>
          <PrimaryBtn type="submit">{t('common.lookup')}</PrimaryBtn>
        </form>
        {customerDevices && (
          <div className="mt-4 space-y-2">
            {(customerDevices.customers || []).map((c) => (
              <p key={c.id} className="text-sm text-slate-600">{c.name} · {c.phone}</p>
            ))}
            {(customerDevices.devices || []).length === 0
              ? <EmptyState label={t('electronics.emptyCustomerDevices')} />
              : (customerDevices.devices || []).map((d) => (
                <p key={d.id} className="text-xs text-slate-500 font-mono">{d.serial_number} — {d.product?.name || '—'} ({t(`electronics.status.${d.status}`)})</p>
              ))}
          </div>
        )}
      </Card>
    </div>
  )
}
