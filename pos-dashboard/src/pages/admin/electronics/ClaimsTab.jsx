import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn } from '../../../components/ui.jsx'

const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || []))
const STATUSES = ['open', 'approved', 'rejected', 'in_repair', 'resolved', 'closed']

// Warranty claims: raise a claim against a device/warranty and progress it.
export default function ClaimsTab() {
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [form, setForm] = useState({ customer_name: '', customer_phone: '', serial_number: '', issue: '' })
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try { const r = await api.get('/electronics/warranty-claims'); setRows(toList(r.data?.data)) }
    catch (e) { setError(e.response?.data?.message || t('electronics.errLoadClaims')) }
  }, [t])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); setError(''); setMsg('')
    try {
      const r = await api.post('/electronics/warranty-claims', form)
      setMsg(r.data?.message || t('electronics.msgClaimCreated'))
      setForm({ customer_name: '', customer_phone: '', serial_number: '', issue: '' })
      load()
    } catch (e2) { setError(e2.response?.data?.message || t('electronics.errCreateClaim')) }
  }

  const setStatus = async (c, status) => {
    setError(''); setMsg('')
    try { await api.patch(`/electronics/warranty-claims/${c.id}/status`, { status }); load() }
    catch (e) { setError(e.response?.data?.message || t('electronics.errUpdateClaim')) }
  }

  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-4">{t('electronics.newClaimTitle')}</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
        <div><label className={labelCls}>{t('common.customer')}</label><input className={inputCls} value={form.customer_name} onChange={(e) => setForm({ ...form, customer_name: e.target.value })} required /></div>
        <div><label className={labelCls}>{t('common.phone')}</label><input className={inputCls} value={form.customer_phone} onChange={(e) => setForm({ ...form, customer_phone: e.target.value })} /></div>
        <div><label className={labelCls}>{t('electronics.serialImei')}</label><input className={inputCls} value={form.serial_number} onChange={(e) => setForm({ ...form, serial_number: e.target.value })} required /></div>
        <div><label className={labelCls}>{t('common.issue')}</label><input className={inputCls} value={form.issue} onChange={(e) => setForm({ ...form, issue: e.target.value })} required /></div>
        <div className="flex items-end"><PrimaryBtn type="submit">{t('electronics.createClaim')}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}

      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-start">
            <tr><th className="px-3 py-2 font-medium">{t('common.code')}</th><th className="px-3 py-2 font-medium">{t('common.customer')}</th><th className="px-3 py-2 font-medium">{t('electronics.serialImei')}</th><th className="px-3 py-2 font-medium">{t('common.issue')}</th><th className="px-3 py-2 font-medium">{t('common.status')}</th><th className="px-3 py-2 font-medium text-end">{t('common.actions')}</th></tr>
          </thead>
          <tbody>
            {rows.map((c) => (
              <tr key={c.id} className="border-t border-slate-100">
                <td className="px-3 py-2 font-mono text-slate-700">{c.claim_number}</td>
                <td className="px-3 py-2 text-slate-500">{c.customer_name}</td>
                <td className="px-3 py-2 font-mono text-xs text-slate-500">{c.serial?.serial_number || '—'}</td>
                <td className="px-3 py-2 text-slate-500 max-w-[200px] truncate">{c.issue}</td>
                <td className="px-3 py-2">
                  <select className={inputCls} value={c.status} onChange={(e) => setStatus(c, e.target.value)}>
                    {STATUSES.map((s) => <option key={s} value={s}>{t(`electronics.status.${s}`)}</option>)}
                  </select>
                </td>
                <td className="px-3 py-2 text-end"><GhostBtn onClick={() => setStatus(c, 'resolved')} className="!py-1 !px-2 text-xs">{t('electronics.resolve')}</GhostBtn></td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="6" className="px-3 py-6 text-center text-slate-400"><EmptyState label={t('electronics.emptyClaims')} /></td></tr>}
          </tbody>
        </table>
      </div>
    </Card>
  )
}
