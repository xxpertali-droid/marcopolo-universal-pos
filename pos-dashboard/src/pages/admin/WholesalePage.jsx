import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt } from '../../components/ui.jsx'
import { ModuleHeader, ModuleTabs } from '../../components/admin/ModuleShell.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { useSelectableTable } from '../../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../../components/BulkSelectionToolbar.jsx'
import { BulkConfirmModal } from '../../components/BulkConfirmModal.jsx'
import { BulkResultModal } from '../../components/BulkResultModal.jsx'
import { bulk } from '../../utils/bulkApi.js'

// Wholesale Store vertical (module: wholesale_store):
//  1. Price levels (retail / wholesale / dealer — auto-applied at billing)
//  2. Salesman master (+ commission) and delivery routes
//  3. Cheque management (received / issued, status flow)
//  4. Wholesale reports (salesman sales, route sales, cheque register)
//  Aging / ledger live under the universal Reports area.
const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || []))
const TABS = [
  { id: 'levels', key: 'wholesale.tabLevels', icon: 'tag' },
  { id: 'salesmen', key: 'wholesale.tabSalesmen', icon: 'users' },
  { id: 'routes', key: 'wholesale.tabRoutes', icon: 'branch' },
  { id: 'cheques', key: 'wholesale.tabCheques', icon: 'finance' },
  { id: 'reports', key: 'wholesale.tabReports', icon: 'reports' },
]

export default function WholesalePage() {
  const { t } = useLocale()
  const [tab, setTab] = useState('levels')
  return (
    <div className="p-6 max-w-7xl mx-auto space-y-6">
      <ModuleHeader accent="wholesale" icon="box" title={t('wholesale.title')} subtitle={t('wholesale.subtitle')} />
      <ModuleTabs tabs={TABS.map((x) => ({ id: x.id, label: t(x.key), icon: x.icon }))} active={tab} onChange={setTab} accent="wholesale" />
      {tab === 'levels' && <PriceLevelsTab />}
      {tab === 'salesmen' && <SalesmenTab />}
      {tab === 'routes' && <RoutesTab />}
      {tab === 'cheques' && <ChequesTab />}
      {tab === 'reports' && <ReportsTab />}
    </div>
  )
}

// ---- Price levels ----------------------------------------------------------
function PriceLevelsTab() {
  const { t } = useLocale()
  const [levels, setLevels] = useState([])
  const [error, setError] = useState('')
  useEffect(() => {
    api.get('/wholesale/price-levels').then((r) => setLevels(toList(r.data?.data))).catch((e) => setError(e.response?.data?.message || t('wholesale.errLevels')))
  }, [t])
  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-4">{t('wholesale.levelsTitle')}</h3>
      <p className="text-xs text-slate-400 mb-4">{t('wholesale.levelsDesc')}</p>
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
        {levels.map((l) => (
          <div key={l.code} className="rounded-lg border border-slate-200 p-4">
            <p className="font-semibold text-slate-800 capitalize">{l.label}</p>
            <p className="text-xs text-slate-400 mt-1">{t('wholesale.code')}: {l.code}</p>
          </div>
        ))}
        {levels.length === 0 && <EmptyState label={t('wholesale.noLevels')} />}
      </div>
    </Card>
  )
}

// ---- Salesmen --------------------------------------------------------------
function SalesmenTab() {
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [form, setForm] = useState({ name: '', phone: '', commission_percent: '5' })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')
  const [confirmBulk, setConfirmBulk] = useState(false)
  const [bulkBusy, setBulkBusy] = useState(false)
  const [bulkResult, setBulkResult] = useState(null)

  const sel = useSelectableTable({ rows, getId: (s) => s.id })

  const load = useCallback(async () => {
    try { const r = await api.get('/wholesale/salesmen'); setRows(toList(r.data?.data)) }
    catch (e) { setError(e.response?.data?.message || t('wholesale.errSalesmen')) }
  }, [t])
  useEffect(() => { load() }, [load])

  const runBulk = async (action) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulk('wholesale/salesmen', sel.selectedIds, action)
      sel.clear(); setConfirmBulk(false)
      setBulkResult(res.data.data)
      await load()
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error')); setConfirmBulk(false)
    } finally { setBulkBusy(false) }
  }

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/wholesale/salesmen', { name: form.name, phone: form.phone, commission_percent: Number(form.commission_percent) || 0 })
      setMsg(r.data?.message || t('wholesale.msgSalesman'))
      setForm({ name: '', phone: '', commission_percent: '5' }); load()
    } catch (e2) { setError(e2.response?.data?.message || t('wholesale.errCreateSalesman')) } finally { setSubmitting(false) }
  }

  const remove = async (s) => {
    try { await api.delete(`/wholesale/salesmen/${s.id}`); load() }
    catch (e) { setError(e.response?.data?.message || t('wholesale.errDeleteSalesman')) }
  }

  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-4">{t('wholesale.addSalesman')}</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-4 gap-3">
        <div><label className={labelCls} htmlFor="ws-salesman-name">{t('common.name')}</label><input id="ws-salesman-name" className={inputCls} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required /></div>
        <div><label className={labelCls}>{t('wholesale.phone')}</label><input className={inputCls} value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} /></div>
        <div><label className={labelCls}>{t('wholesale.commission')}</label><input type="number" step="any" min="0" max="100" className={inputCls} value={form.commission_percent} onChange={(e) => setForm({ ...form, commission_percent: e.target.value })} /></div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? t('common.saving') : t('common.add')}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
      <div className="mt-4">
        <BulkSelectionToolbar
          {...sel.toolbarProps}
          actions={[
            { key: 'activate', label: t('bulk.activate'), icon: 'power', tone: 'default', onClick: () => runBulk('activate') },
            { key: 'deactivate', label: t('bulk.deactivate'), icon: 'power', tone: 'default', onClick: () => runBulk('deactivate') },
            { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk(true) },
          ]}
        />
      </div>
      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <div className="overflow-x-auto"><table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 w-8"><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th><th className="px-3 py-2 font-medium">{t('common.name')}</th><th className="px-3 py-2 font-medium">{t('wholesale.phone')}</th><th className="px-3 py-2 font-medium text-right">{t('wholesale.commission')}</th><th className="px-3 py-2 font-medium text-right">{t('common.actions')}</th></tr>
          </thead>
          <tbody>
            {rows.map((s) => (
              <tr key={s.id} className={`border-t border-slate-100 ${sel.isSelected(s.id) ? 'bg-navy-50/60' : ''}`}>
                <td className="px-3 py-2"><SelectionCheckbox checked={sel.isSelected(s.id)} onChange={() => sel.toggle(s.id)} /></td>
                <td className="px-3 py-2 text-slate-700">{s.name}</td>
                <td className="px-3 py-2 text-slate-500">{s.phone || '—'}</td>
                <td className="px-3 py-2 text-right">{s.commission_percent}%</td>
                <td className="px-3 py-2 text-right"><GhostBtn onClick={() => remove(s)} className="!py-1 !px-2 text-xs">{t('common.delete')}</GhostBtn></td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="5" className="px-3 py-6 text-center text-slate-400">{t('wholesale.noSalesmen')}</td></tr>}
          </tbody>
        </table></div>
      </div>
      <BulkConfirmModal
        open={confirmBulk}
        count={sel.selectedCount}
        message={t('bulk.confirmDelete').replace('{count}', sel.selectedCount)}
        busy={bulkBusy}
        onCancel={() => setConfirmBulk(false)}
        onConfirm={() => runBulk('delete')}
      />
      <BulkResultModal result={bulkResult} onClose={() => setBulkResult(null)} />
    </Card>
  )
}

// ---- Routes ----------------------------------------------------------------
function RoutesTab() {
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [form, setForm] = useState({ name: '' })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')
  const [confirmBulk, setConfirmBulk] = useState(false)
  const [bulkBusy, setBulkBusy] = useState(false)
  const [bulkResult, setBulkResult] = useState(null)

  const sel = useSelectableTable({ rows, getId: (r) => r.id })

  const load = useCallback(async () => {
    try { const r = await api.get('/wholesale/routes'); setRows(toList(r.data?.data)) }
    catch (e) { setError(e.response?.data?.message || t('wholesale.errRoutes')) }
  }, [t])
  useEffect(() => { load() }, [load])

  const runBulk = async (action) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulk('wholesale/routes', sel.selectedIds, action)
      sel.clear(); setConfirmBulk(false)
      setBulkResult(res.data.data)
      await load()
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error')); setConfirmBulk(false)
    } finally { setBulkBusy(false) }
  }

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/wholesale/routes', { name: form.name })
      setMsg(r.data?.message || t('wholesale.msgRoute')); setForm({ name: '' }); load()
    } catch (e2) { setError(e2.response?.data?.message || t('wholesale.errCreateRoute')) } finally { setSubmitting(false) }
  }

  const remove = async (r) => {
    try { await api.delete(`/wholesale/routes/${r.id}`); load() }
    catch (e) { setError(e.response?.data?.message || t('wholesale.errDeleteRoute')) }
  }

  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-4">{t('wholesale.addRoute')}</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div><label className={labelCls}>{t('wholesale.routeName')}</label><input className={inputCls} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required /></div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? t('common.saving') : t('common.add')}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
      <div className="mt-4">
        <BulkSelectionToolbar
          {...sel.toolbarProps}
          actions={[
            { key: 'activate', label: t('bulk.activate'), icon: 'power', tone: 'default', onClick: () => runBulk('activate') },
            { key: 'deactivate', label: t('bulk.deactivate'), icon: 'power', tone: 'default', onClick: () => runBulk('deactivate') },
            { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk(true) },
          ]}
        />
      </div>
      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <div className="overflow-x-auto"><table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 w-8"><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th><th className="px-3 py-2 font-medium">{t('common.name')}</th><th className="px-3 py-2 font-medium text-right">{t('common.actions')}</th></tr>
          </thead>
          <tbody>
            {rows.map((r) => (
              <tr key={r.id} className={`border-t border-slate-100 ${sel.isSelected(r.id) ? 'bg-navy-50/60' : ''}`}>
                <td className="px-3 py-2"><SelectionCheckbox checked={sel.isSelected(r.id)} onChange={() => sel.toggle(r.id)} /></td>
                <td className="px-3 py-2 text-slate-700">{r.name}</td>
                <td className="px-3 py-2 text-right"><GhostBtn onClick={() => remove(r)} className="!py-1 !px-2 text-xs">{t('common.delete')}</GhostBtn></td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="3" className="px-3 py-6 text-center text-slate-400">{t('wholesale.noRoutes')}</td></tr>}
          </tbody>
        </table></div>
      </div>
      <BulkConfirmModal
        open={confirmBulk}
        count={sel.selectedCount}
        message={t('bulk.confirmDelete').replace('{count}', sel.selectedCount)}
        busy={bulkBusy}
        onCancel={() => setConfirmBulk(false)}
        onConfirm={() => runBulk('delete')}
      />
      <BulkResultModal result={bulkResult} onClose={() => setBulkResult(null)} />
    </Card>
  )
}

// ---- Cheques ---------------------------------------------------------------
function ChequesTab() {
  useCurrency()
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [form, setForm] = useState({ direction: 'received', bank: '', number: '', amount: '', due_date: '', party_name: '' })
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')
  const [confirmBulk, setConfirmBulk] = useState(false)
  const [bulkBusy, setBulkBusy] = useState(false)
  const [bulkResult, setBulkResult] = useState(null)

  const sel = useSelectableTable({ rows, getId: (c) => c.id })

  const load = useCallback(async () => {
    try { const r = await api.get('/wholesale/cheques'); setRows(toList(r.data?.data)) }
    catch (e) { setError(e.response?.data?.message || t('wholesale.errCheques')) }
  }, [t])
  useEffect(() => { load() }, [load])

  const runBulk = async (action, extra = {}) => {
    setBulkBusy(true); setError('')
    try {
      const res = await bulk('wholesale/cheques', sel.selectedIds, action, extra)
      sel.clear(); setConfirmBulk(false)
      setBulkResult(res.data.data)
      await load()
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error')); setConfirmBulk(false)
    } finally { setBulkBusy(false) }
  }

  const create = async (e) => {
    e.preventDefault(); if (submitting) return
    setSubmitting(true); setError(''); setMsg('')
    try {
      const r = await api.post('/wholesale/cheques', {
        direction: form.direction, bank: form.bank, number: form.number,
        amount: Number(form.amount) || 0, due_date: form.due_date || undefined, party_name: form.party_name,
      })
      setMsg(r.data?.message || t('wholesale.msgCheque'))
      setForm({ direction: 'received', bank: '', number: '', amount: '', due_date: '', party_name: '' }); load()
    } catch (e2) { setError(e2.response?.data?.message || t('wholesale.errRecordCheque')) } finally { setSubmitting(false) }
  }

  const setStatus = async (c, status) => {
    try { await api.patch(`/wholesale/cheques/${c.id}/status`, { status }); load() }
    catch (e) { setError(e.response?.data?.message || t('wholesale.errUpdateCheque')) }
  }

  return (
    <Card className="p-5">
      <h3 className="text-base font-semibold text-slate-800 mb-4">{t('wholesale.recordCheque')}</h3>
      <form onSubmit={create} className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <div>
          <label className={labelCls}>{t('wholesale.direction')}</label>
          <select className={inputCls} value={form.direction} onChange={(e) => setForm({ ...form, direction: e.target.value })}>
            <option value="received">{t('wholesale.received')}</option><option value="issued">{t('wholesale.issued')}</option>
          </select>
        </div>
        <div><label className={labelCls}>{t('wholesale.bank')}</label><input className={inputCls} value={form.bank} onChange={(e) => setForm({ ...form, bank: e.target.value })} required /></div>
        <div><label className={labelCls}>{t('wholesale.chequeNo')}</label><input className={inputCls} value={form.number} onChange={(e) => setForm({ ...form, number: e.target.value })} required /></div>
        <div><label className={labelCls}>{t('wholesale.amount')}</label><input type="number" step="any" min="0" className={inputCls} value={form.amount} onChange={(e) => setForm({ ...form, amount: e.target.value })} required /></div>
        <div><label className={labelCls}>{t('wholesale.dueDate')}</label><input type="date" className={inputCls} value={form.due_date} onChange={(e) => setForm({ ...form, due_date: e.target.value })} /></div>
        <div><label className={labelCls}>{t('wholesale.party')}</label><input className={inputCls} value={form.party_name} onChange={(e) => setForm({ ...form, party_name: e.target.value })} /></div>
        <div className="flex items-end"><PrimaryBtn disabled={submitting}>{submitting ? t('common.saving') : t('wholesale.record')}</PrimaryBtn></div>
      </form>
      {msg && <p className="text-sm text-emerald-600 mt-3">{msg}</p>}
      {error && <p className="text-sm text-rose-600 mt-3">{error}</p>}
      <div className="mt-4">
        <BulkSelectionToolbar
          {...sel.toolbarProps}
          actions={[
            { key: 'delete', label: t('bulk.delete'), icon: 'trash', tone: 'danger', onClick: () => setConfirmBulk(true) },
          ]}
        />
      </div>
      <div className="mt-6 overflow-auto rounded-lg border border-slate-200">
        <div className="overflow-x-auto"><table className="w-full text-sm">
          <thead className="bg-slate-50 text-slate-500 text-left">
            <tr><th className="px-3 py-2 w-8"><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th><th className="px-3 py-2 font-medium">{t('wholesale.bankNo')}</th><th className="px-3 py-2 font-medium">{t('wholesale.party')}</th><th className="px-3 py-2 font-medium">{t('wholesale.direction')}</th><th className="px-3 py-2 font-medium text-right">{t('wholesale.amount')}</th><th className="px-3 py-2 font-medium">{t('wholesale.due')}</th><th className="px-3 py-2 font-medium">{t('common.status')}</th></tr>
          </thead>
          <tbody>
            {rows.map((c) => (
              <tr key={c.id} className={`border-t border-slate-100 ${sel.isSelected(c.id) ? 'bg-navy-50/60' : ''}`}>
                <td className="px-3 py-2"><SelectionCheckbox checked={sel.isSelected(c.id)} onChange={() => sel.toggle(c.id)} /></td>
                <td className="px-3 py-2 text-slate-700">{c.bank} <span className="font-mono text-slate-400">#{c.number}</span></td>
                <td className="px-3 py-2 text-slate-500">{c.party_name || '—'}</td>
                <td className="px-3 py-2 text-slate-500">{c.direction}</td>
                <td className="px-3 py-2 text-right font-semibold text-navy">{fmt(c.amount)}</td>
                <td className="px-3 py-2 text-slate-500">{c.due_date || '—'}</td>
                <td className="px-3 py-2">
                  <select className={inputCls} value={c.status} onChange={(e) => setStatus(c, e.target.value)}>
                    {['pending', 'cleared', 'bounced', 'cancelled'].map((s) => <option key={s} value={s}>{t(`status.${s}`)}</option>)}
                  </select>
                </td>
              </tr>
            ))}
            {rows.length === 0 && <tr><td colSpan="7" className="px-3 py-6 text-center text-slate-400">{t('wholesale.noCheques')}</td></tr>}
          </tbody>
        </table></div>
      </div>
      <BulkConfirmModal
        open={confirmBulk}
        count={sel.selectedCount}
        message={t('bulk.confirmDelete').replace('{count}', sel.selectedCount)}
        busy={bulkBusy}
        onCancel={() => setConfirmBulk(false)}
        onConfirm={() => runBulk('delete')}
      />
      <BulkResultModal result={bulkResult} onClose={() => setBulkResult(null)} />
    </Card>
  )
}

// ---- Reports ---------------------------------------------------------------
function ReportsTab() {
  useCurrency()
  const { t } = useLocale()
  const [days, setDays] = useState(30)
  const [tab, setTab] = useState('salesman')
  const [rows, setRows] = useState([])
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const path = { salesman: '/wholesale/reports/salesman-sales', route: '/wholesale/reports/route-sales', cheque: '/wholesale/reports/cheque-register' }[tab]
      const r = await api.get(path, { params: { days } })
      setRows(toList(r.data?.data))
    } catch (e) { setError(e.response?.data?.message || t('wholesale.errReport')) } finally { setLoading(false) }
  }, [tab, days, t])
  useEffect(() => { load() }, [load])

  return (
    <Card className="p-5">
      <div className="flex items-center justify-between mb-4 flex-wrap gap-3">
        <h3 className="text-base font-semibold text-slate-800">{t('wholesale.reportsTitle')}</h3>
        <div className="flex items-center gap-2">
          {['salesman', 'route', 'cheque'].map((k) => (
            <button key={k} onClick={() => setTab(k)}
              className={`px-3 py-1.5 rounded-lg text-xs font-medium ${tab === k ? 'bg-navy text-white' : 'bg-slate-50 text-slate-600 border border-slate-200'}`}>
              {t({ salesman: 'wholesale.repSalesman', route: 'wholesale.repRoute', cheque: 'wholesale.repCheque' }[k])}
            </button>
          ))}
          <input type="number" min="1" className={inputCls} value={days} onChange={(e) => setDays(Number(e.target.value) || 30)} />
          <PrimaryBtn onClick={load}>{t('wholesale.load')}</PrimaryBtn>
        </div>
      </div>
      {error && <p className="text-sm text-rose-600 mb-3">{error}</p>}
      {loading ? <p className="text-sm text-slate-400">{t('common.loading')}…</p> : (
        rows.length === 0 ? <EmptyState label={t('wholesale.noData')} /> : (
          <div className="overflow-auto rounded-lg border border-slate-200">
            <div className="overflow-x-auto"><table className="w-full text-sm">
              <thead className="bg-slate-50 text-slate-500 text-left">
                <tr>
                  {tab === 'salesman' && <><th className="px-3 py-2 font-medium">{t('wholesale.salesman')}</th><th className="px-3 py-2 font-medium text-right">{t('wholesale.orders')}</th><th className="px-3 py-2 font-medium text-right">{t('wholesale.sales')}</th><th className="px-3 py-2 font-medium text-right">{t('wholesale.commissionCol')}</th></>}
                  {tab === 'route' && <><th className="px-3 py-2 font-medium">{t('wholesale.route')}</th><th className="px-3 py-2 font-medium text-right">{t('wholesale.orders')}</th><th className="px-3 py-2 font-medium text-right">{t('wholesale.sales')}</th></>}
                  {tab === 'cheque' && <><th className="px-3 py-2 font-medium">{t('wholesale.bankNo')}</th><th className="px-3 py-2 font-medium">{t('wholesale.party')}</th><th className="px-3 py-2 font-medium text-right">{t('wholesale.amount')}</th><th className="px-3 py-2 font-medium">{t('wholesale.due')}</th><th className="px-3 py-2 font-medium">{t('common.status')}</th></>}
                </tr>
              </thead>
              <tbody>
                {rows.map((r, i) => (
                  <tr key={r.id || r.salesman_id || r.route_id || i} className="border-t border-slate-100">
                    {tab === 'salesman' && <><td className="px-3 py-2 text-slate-700">{r.name}</td><td className="px-3 py-2 text-right">{r.orders}</td><td className="px-3 py-2 text-right">{fmt(r.sales_total)}</td><td className="px-3 py-2 text-right">{fmt(r.commission)}</td></>}
                    {tab === 'route' && <><td className="px-3 py-2 text-slate-700">{r.name}</td><td className="px-3 py-2 text-right">{r.orders}</td><td className="px-3 py-2 text-right">{fmt(r.sales_total)}</td></>}
                    {tab === 'cheque' && <><td className="px-3 py-2 text-slate-700">{r.bank} <span className="font-mono text-slate-400">#{r.number}</span></td><td className="px-3 py-2 text-slate-500">{r.party_name || '—'}</td><td className="px-3 py-2 text-right">{fmt(r.amount)}</td><td className="px-3 py-2 text-slate-500">{r.due_date || '—'}</td><td className="px-3 py-2 text-slate-500">{r.status}</td></>}
                  </tr>
                ))}
              </tbody>
            </table></div>
          </div>
        )
      )}
    </Card>
  )
}
