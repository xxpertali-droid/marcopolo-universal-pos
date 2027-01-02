import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn } from '../../../components/ui.jsx'

const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || []))
const STATUSES = ['pending', 'sent', 'replacement_received', 'credited', 'rejected', 'closed']
const TYPES = ['repair', 'replacement', 'credit']

// RMA management: return a device to the supplier for repair / replacement / credit.
export default function RmaTab() {
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [form, setForm] = useState({ customer_name: '', customer_phone: '', serial_number: '', reason: '', claim_type: 'repair' })
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try { const r = await api.get('/electronics/rma'); setRows(toList(r.data?.data)) }
    catch (e) { setError(e.response?.data?.message || t('electronics.errLoadRma')) }
  }, [t])
  useEffect(() => { load() }, [load])

  const create = async (e) => {
    e.preventDefault(); setError(''); setMsg('')
    try {
      const r = await api.post('/electronics/rma', form)
      setMsg(r.data?.message || t('electronics.msgRmaCreated'))
      setForm({ customer_name: '', customer_phone: '', serial_number: '', reason: '', claim_type: 'repair' })
      load()
    } catch (e2) { setError(e2.response?.data?.message || t('electronics.errCreateRma')) }
  }

  const setStatus = async (r, status) => {
    setError(''); setMsg('')
    try { await api.patch(`/electronics/rma/${r.id}/status`, { status }); load() }
    catch (e) { setError(e.response?.data?.message || t('electronics.errUpdateRma')) }
  }

  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-4">{t('electronics.newRmaTitle')}</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
        <div><label className={labelCls}>{t('common.customer')}</label><input className={inputCls} value={form.customer_name} onChange={(e) => setForm({ ...form, customer_name: e.target.value })} /></div>
        <div><label className={labelCls}>{t('common.phone')}</label><input className={inputCls} value={form.customer_phone} onChange={(e) => setForm({ ...form, customer_phone: e.target.value })} /></div>
        <div><label className={labelCls}>{t('electronics.serialImei')}</label><input className={inputCls} value={form.serial_number} onChange={(e) => setForm({ ...form, serial_number: e.target.value })} required /></div>
        <div><label className={labelCls}>{t('common.type')}</label>
          <select className={inputCls} value={form.claim_type} onChange={(e) => setForm({ ...form, claim_type: e.target.value })}>
            {TYPES.map((x) => <option key={x} value={x}>{t(`electronics.rmaType.${x}`)}</option>)}
          </select>
        </div>
        <div><label className={labelCls}>{t('common.reason')}</label><input className={inputCls} value={form.reason} onChange={(e) => setForm({ ...form, reason: e.target.value })} required /></div>
        <div className="flex items-end"><PrimaryBtn type="submit">{t('electronics.createRma')}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}

      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-start">
            <tr><th className="px-3 py-2 font-medium">{t('common.code')}</th><th className="px-3 py-2 font-medium">{t('electronics.serialImei')}</th><th className="px-3 py-2 font-medium">{t('common.type')}</th><th className="px-3 py-2 font-medium">{t('common.reason')}</th><th className="px-3 py-2 font-medium">{t('common.status')}</th><th className="px-3 py-2 font-medium text-end">{t('common.actions')}</th></tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id} className="border-t border-slate-100">
                <td className="px-3 py-2 font-mono text-slate-700">{r.rma_number}</td>
                <td className="px-3 py-2 font-mono text-xs text-slate-500">{r.serial?.serial_number || '—'}</td>
                <td className="px-3 py-2 text-slate-500">{t(`electronics.rmaType.${r.claim_type}`)}</td>
                <td className="px-3 py-2 text-slate-500 max-w-[200px] truncate">{r.reason}</td>
                <td className="px-3 py-2">
                  <select className={inputCls} value={r.status} onChange={(e) => setStatus(r, e.target.value)}>
                    {STATUSES.map((s) => <option key={s} value={s}>{t(`electronics.status.${s}`)}</option>)}
                  </select>
                </td>
                <td className="px-3 py-2 text-end text-xs text-slate-400">{r.supplier_rma_number || '—'}</td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="6" className="px-3 py-6 text-center text-slate-400"><EmptyState label={t('electronics.emptyRma')} /></td></tr>}
          </tbody>
        </table>
      </div>
    </Card>
  )
}
