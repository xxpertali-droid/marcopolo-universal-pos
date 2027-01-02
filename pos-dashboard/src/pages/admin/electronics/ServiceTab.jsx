import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, fmt } from '../../../components/ui.jsx'
import { useCurrency } from '../../../utils/currency.js'

const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || []))

// Repair operations: service centres, technicians and the repair-parts inventory.
export default function ServiceTab() {
  useCurrency()
  const { t } = useLocale()
  const [centers, setCenters] = useState([])
  const [techs, setTechs] = useState([])
  const [parts, setParts] = useState([])
  const [partSearch, setPartSearch] = useState('')
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')
  const [centerForm, setCenterForm] = useState({ name: '', contact_person: '', phone: '', email: '', address: '' })
  const [techForm, setTechForm] = useState({ name: '', phone: '', specialization: '', service_center_id: '' })

  const load = useCallback(async () => {
    try {
      const [c, te, pa] = await Promise.all([
        api.get('/electronics/service-centers'),
        api.get('/electronics/technicians'),
        api.get('/electronics/repair-parts', { params: partSearch ? { search: partSearch } : {} }),
      ])
      setCenters(toList(c.data?.data))
      setTechs(toList(te.data?.data))
      setParts(toList(pa.data?.data))
    } catch (e) { setError(e.response?.data?.message || t('electronics.errLoadService')) }
  }, [t, partSearch])
  useEffect(() => { load() }, [load])

  const run = async (fn) => {
    setError(''); setMsg('')
    try { const r = await fn(); setMsg(r.data?.message || t('common.done')); load(); return true }
    catch (e) { setError(e.response?.data?.message || t('electronics.errSaveService')); return false }
  }

  const saveCenter = (e) => {
    e.preventDefault()
    run(() => api.post('/electronics/service-centers', centerForm))
      .then((ok) => ok && setCenterForm({ name: '', contact_person: '', phone: '', email: '', address: '' }))
  }
  const saveTech = (e) => {
    e.preventDefault()
    run(() => api.post('/electronics/technicians', {
      ...techForm, service_center_id: techForm.service_center_id ? Number(techForm.service_center_id) : undefined,
    })).then((ok) => ok && setTechForm({ name: '', phone: '', specialization: '', service_center_id: '' }))
  }

  return (
    <div className="space-y-4">
      {msg && <p className="text-sm text-emerald-600">{msg}</p>}
      {error && <p className="text-sm text-rose-600">{error}</p>}

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('electronics.serviceCentersTitle')}</h3>
        <form onSubmit={saveCenter} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 mb-4">
          <div><label className={labelCls}>{t('common.name')}</label><input className={inputCls} value={centerForm.name} onChange={(e) => setCenterForm({ ...centerForm, name: e.target.value })} required /></div>
          <div><label className={labelCls}>{t('electronics.contactPerson')}</label><input className={inputCls} value={centerForm.contact_person} onChange={(e) => setCenterForm({ ...centerForm, contact_person: e.target.value })} /></div>
          <div><label className={labelCls}>{t('common.phone')}</label><input className={inputCls} value={centerForm.phone} onChange={(e) => setCenterForm({ ...centerForm, phone: e.target.value })} /></div>
          <div><label className={labelCls}>{t('common.email')}</label><input type="email" className={inputCls} value={centerForm.email} onChange={(e) => setCenterForm({ ...centerForm, email: e.target.value })} /></div>
          <div className="flex items-end"><PrimaryBtn type="submit">{t('common.add')}</PrimaryBtn></div>
        </form>
        <div className="overflow-auto rounded-lg border border-slate-200">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-slate-500 text-start"><tr><th className="px-3 py-2 font-medium">{t('common.name')}</th><th className="px-3 py-2 font-medium">{t('common.phone')}</th><th className="px-3 py-2 font-medium">{t('electronics.contactPerson')}</th><th className="px-3 py-2 font-medium text-end">{t('electronics.technicians')}</th></tr></thead>
            <tbody>
              {centers.map((c) => (
                <tr key={c.id} className="border-t border-slate-100">
                  <td className="px-3 py-2 text-slate-700">{c.name}</td>
                  <td className="px-3 py-2 text-slate-500">{c.phone || '—'}</td>
                  <td className="px-3 py-2 text-slate-500">{c.contact_person || '—'}</td>
                  <td className="px-3 py-2 text-end">{c.technicians_count ?? '—'}</td>
                </tr>
              ))}
              {centers.length === 0 && <tr><td colSpan="4" className="px-3 py-6 text-center text-slate-400">{t('common.noData')}</td></tr>}
            </tbody>
          </table>
        </div>
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('electronics.techniciansTitle')}</h3>
        <form onSubmit={saveTech} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3 mb-4">
          <div><label className={labelCls}>{t('common.name')}</label><input className={inputCls} value={techForm.name} onChange={(e) => setTechForm({ ...techForm, name: e.target.value })} required /></div>
          <div><label className={labelCls}>{t('common.phone')}</label><input className={inputCls} value={techForm.phone} onChange={(e) => setTechForm({ ...techForm, phone: e.target.value })} /></div>
          <div><label className={labelCls}>{t('electronics.specialization')}</label><input className={inputCls} value={techForm.specialization} onChange={(e) => setTechForm({ ...techForm, specialization: e.target.value })} /></div>
          <div><label className={labelCls}>{t('electronics.serviceCenter')}</label>
            <select className={inputCls} value={techForm.service_center_id} onChange={(e) => setTechForm({ ...techForm, service_center_id: e.target.value })}>
              <option value="">—</option>{centers.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </select>
          </div>
          <div className="flex items-end"><PrimaryBtn type="submit">{t('common.add')}</PrimaryBtn></div>
        </form>
        <div className="overflow-auto rounded-lg border border-slate-200">
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-slate-500 text-start"><tr><th className="px-3 py-2 font-medium">{t('common.name')}</th><th className="px-3 py-2 font-medium">{t('common.phone')}</th><th className="px-3 py-2 font-medium">{t('electronics.specialization')}</th><th className="px-3 py-2 font-medium">{t('electronics.serviceCenter')}</th><th className="px-3 py-2 font-medium text-end">{t('electronics.repairs')}</th></tr></thead>
            <tbody>
              {techs.map((x) => (
                <tr key={x.id} className="border-t border-slate-100">
                  <td className="px-3 py-2 text-slate-700">{x.name}</td>
                  <td className="px-3 py-2 text-slate-500">{x.phone || '—'}</td>
                  <td className="px-3 py-2 text-slate-500">{x.specialization || '—'}</td>
                  <td className="px-3 py-2 text-slate-500">{x.service_center?.name || '—'}</td>
                  <td className="px-3 py-2 text-end">{x.repairs_count ?? '—'}</td>
                </tr>
              ))}
              {techs.length === 0 && <tr><td colSpan="5" className="px-3 py-6 text-center text-slate-400">{t('common.noData')}</td></tr>}
            </tbody>
          </table>
        </div>
      </Card>

      <Card className="p-5">
        <div className="flex flex-wrap items-end justify-between gap-3 mb-3">
          <h3 className="text-base font-semibold text-slate-800">{t('electronics.repairPartsTitle')}</h3>
          <div className="w-56"><input className={inputCls} value={partSearch} onChange={(e) => setPartSearch(e.target.value)} placeholder={t('common.search')} /></div>
        </div>
        {parts.length === 0 ? <EmptyState label={t('common.noData')} /> : (
          <div className="overflow-auto rounded-lg border border-slate-200">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 text-slate-500 text-start"><tr><th className="px-3 py-2 font-medium">{t('common.product')}</th><th className="px-3 py-2 font-medium">{t('common.category')}</th><th className="px-3 py-2 font-medium text-end">{t('common.stock')}</th><th className="px-3 py-2 font-medium text-end">{t('electronics.cost')}</th><th className="px-3 py-2 font-medium text-end">{t('common.price')}</th></tr></thead>
              <tbody>
                {parts.map((p) => (
                  <tr key={p.id} className="border-t border-slate-100">
                    <td className="px-3 py-2 text-slate-700">{p.name}</td>
                    <td className="px-3 py-2 text-slate-500">{p.category || '—'}</td>
                    <td className={`px-3 py-2 text-end ${(p.stock_quantity || 0) <= (p.low_stock_threshold || 0) ? 'text-rose-600 font-semibold' : ''}`}>{p.stock_quantity}</td>
                    <td className="px-3 py-2 text-end">{fmt(p.purchase_price)}</td>
                    <td className="px-3 py-2 text-end">{fmt(p.selling_price)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>
    </div>
  )
}
