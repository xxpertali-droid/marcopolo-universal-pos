import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { Card, PageHeader, TableShell, EmptyState, fmt, thCls, tdCls, inputCls, labelCls, PrimaryBtn, GhostBtn } from '../../components/ui.jsx'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../utils/currency.js'
import { formatDate } from '../../utils/date.js'

const dt = (iso) => (iso ? formatDate(iso, { month: 'short', day: 'numeric', year: 'numeric' }) : '—')
const TYPES = [
  ['asset', 'accounts.asset'], ['liability', 'accounts.liability'], ['equity', 'accounts.equity'], ['income', 'accounts.income'], ['expense', 'accounts.expense'],
]
const typeBadge = (type) => ({
  asset: 'bg-sky-100 text-sky-700', liability: 'bg-amber-100 text-amber-700', equity: 'bg-indigo-100 text-indigo-700',
  income: 'bg-emerald-100 text-emerald-700', expense: 'bg-crimson-100 text-crimson-700',
}[type] || 'bg-slate-100 text-slate-600')

const TABS = [
  ['chart', 'accounts.chartOfAccounts'],
  ['reports', 'accounts.reports'],
  ['transfer', 'accounts.transfer'],
  ['statement', 'accounts.statement'],
]

export default function AccountsPage() {
  useCurrency()
  const { t } = useLocale()
  const [tab, setTab] = useState('chart')
  const [accounts, setAccounts] = useState([])
  const [typeFilter, setTypeFilter] = useState('')
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)

  // Chart form
  const [showForm, setShowForm] = useState(false)
  const [form, setForm] = useState({ code: '', name: '', type: 'asset', opening_balance: '' })

  // Reports
  const [trial, setTrial] = useState(null)
  const [pnl, setPnl] = useState(null)

  // Transfer
  const [transfer, setTransfer] = useState({ from: '', to: '', amount: '', date: '', description: '' })

  // Statement
  const [stmtAccount, setStmtAccount] = useState('')
  const [stmt, setStmt] = useState(null)

  const loadAccounts = useCallback(async () => {
    try {
      const r = await api.get('/accounts', { params: typeFilter ? { type: typeFilter } : {} })
      setAccounts(r.data.data)
      setError('')
    } catch (e) { setError(e.response?.data?.message || t('accounts.loadError')) }
  }, [typeFilter, t])

  useEffect(() => { loadAccounts() }, [loadAccounts])

  const loadReports = async () => {
    try {
      const [tb, pnlRes] = await Promise.all([api.get('/accounts/trial-balance'), api.get('/accounts/income-statement')])
      setTrial(tb.data.data); setPnl(pnlRes.data.data); setError('')
    } catch (e) { setError(e.response?.data?.message || t('accounts.reportsError')) }
  }

  const createAccount = async (e) => {
    e.preventDefault(); setBusy(true); setError('')
    try {
      await api.post('/accounts', { ...form, opening_balance: Number(form.opening_balance) || 0 })
      setShowForm(false); setForm({ code: '', name: '', type: 'asset', opening_balance: '' })
      await loadAccounts()
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : err.response?.data?.message || t('accounts.createError'))
    } finally { setBusy(false) }
  }

  const doTransfer = async (e) => {
    e.preventDefault(); setBusy(true); setError('')
    // Client-side guard: a transfer needs two different accounts, a positive
    // amount and a date — otherwise the backend would store an empty/duplicate.
    const amount = Number(transfer.amount) || 0
    if (!transfer.from || !transfer.to || transfer.from === transfer.to || !(amount > 0) || !transfer.date) {
      setError(t('accounts.invalidTransfer'))
      setBusy(false)
      return
    }
    try {
      await api.post('/accounts/transfer', { ...transfer, amount })
      setTransfer({ from: '', to: '', amount: '', date: '', description: '' })
      await loadAccounts()
      setError('')
    } catch (err) {
      setError(err.response?.data?.errors ? Object.values(err.response.data.errors).flat().join(' · ') : err.response?.data?.message || t('accounts.transferError'))
    } finally { setBusy(false) }
  }

  const loadStatement = async (id) => {
    if (!id) { setStmt(null); return }
    try { const r = await api.get(`/accounts/${id}/statement`); setStmt(r.data.data); setError('') }
    catch (e) { setError(e.response?.data?.message || t('accounts.statementError')) }
  }

  const showTab = (k) => { setTab(k); if (k === 'reports') loadReports() }

  return (
    <div className="space-y-6">
      <PageHeader title={t('nav.accounts')} subtitle={t('accounts.subtitle')} />

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      <div className="flex flex-wrap gap-1 bg-white rounded-xl p-1 ring-1 ring-slate-200 w-fit">
        {TABS.map(([k, l]) => (
          <button key={k} onClick={() => showTab(k)} className={`px-3 py-1.5 rounded-lg text-sm font-medium transition ${tab === k ? 'bg-navy text-white' : 'text-slate-500 hover:text-slate-800'}`}>{t(l)}</button>
        ))}
      </div>

      {tab === 'chart' && (
        <div className="space-y-4">
          <div className="flex flex-wrap items-center gap-2">
            <select value={typeFilter} onChange={(e) => setTypeFilter(e.target.value)} className={inputCls + ' w-44'}>
              <option value="">{t('accounts.allTypes')}</option>
              {TYPES.map(([v, l]) => <option key={v} value={v}>{t(l)}</option>)}
            </select>
            <PrimaryBtn onClick={() => setShowForm((s) => !s)}>{showForm ? t('common.cancel') : t('accounts.addAccount')}</PrimaryBtn>
          </div>

          {showForm && (
            <form onSubmit={createAccount} className="bg-white rounded-2xl p-5 shadow-sm ring-1 ring-slate-200/60 grid grid-cols-1 sm:grid-cols-2 gap-4">
              <div><label className={labelCls}>{t('common.code')}</label><input value={form.code} onChange={(e) => setForm({ ...form, code: e.target.value })} className={inputCls} placeholder={t('accounts.codePlaceholder')} required /></div>
              <div><label className={labelCls}>{t('common.name')}</label><input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} className={inputCls} placeholder={t('accounts.namePlaceholder')} required /></div>
              <div>
                <label className={labelCls}>{t('accounts.type')}</label>
                <select value={form.type} onChange={(e) => setForm({ ...form, type: e.target.value })} className={inputCls}>
                  {TYPES.map(([v, l]) => <option key={v} value={v}>{t(l)}</option>)}
                </select>
              </div>
              <div><label className={labelCls}>{t('accounts.openingBalance')}</label><input type="number" step="0.01" value={form.opening_balance} onChange={(e) => setForm({ ...form, opening_balance: e.target.value })} className={inputCls} placeholder="0.00" /></div>
              <div className="sm:col-span-2"><PrimaryBtn type="submit" disabled={busy}>{busy ? t('accounts.creating') : t('accounts.createAccount')}</PrimaryBtn></div>
            </form>
          )}

          <TableShell>
            <thead>
              <tr className="border-b border-slate-100 bg-slate-50/60">
                <th className={thCls}>{t('common.code')}</th><th className={thCls}>{t('common.name')}</th><th className={thCls}>{t('accounts.type')}</th>
                <th className={`${thCls} text-right`}>{t('accounts.opening')}</th><th className={`${thCls} text-right`}>{t('accounts.transactions')}</th><th className={`${thCls} text-right`}>{t('customers.balance')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {accounts.map((a) => (
                <tr key={a.id} className="hover:bg-slate-50">
                  <td className={`${tdCls} font-mono text-xs text-slate-500`}>{a.code}</td>
                  <td className={`${tdCls} font-medium text-slate-900`}>{a.name}{a.is_system ? <span className="ml-2 text-[10px] text-slate-400">{t('accounts.system')}</span> : ''}</td>
                  <td className={tdCls}><span className={`rounded-full px-2 py-0.5 text-[10px] font-semibold uppercase ${typeBadge(a.type)}`}>{a.type}</span></td>
                  <td className={`${tdCls} text-right text-slate-500`}>{fmt(a.opening_balance)}</td>
                  <td className={`${tdCls} text-right text-slate-500`}>{a.transactions_count}</td>
                  <td className={`${tdCls} text-right font-bold ${Number(a.balance) < 0 ? 'text-crimson-600' : 'text-slate-900'}`}>{fmt(a.balance)}</td>
                </tr>
              ))}
            </tbody>
          </TableShell>
          {accounts.length === 0 && <Card><EmptyState label={t('accounts.empty')} /></Card>}
        </div>
      )}

      {tab === 'reports' && (
        <div className="grid gap-4 lg:grid-cols-2">
          <Card className="p-5">
            <h2 className="font-semibold text-slate-800 mb-4">{t('accounts.trialBalance')}</h2>
            {trial && (
              <>
                <div className="flex justify-between text-sm mb-3"><span className="text-slate-500">{t('accounts.totalDebits')}</span><span className="font-bold">{fmt(trial.total_debits)}</span></div>
                <div className="flex justify-between text-sm mb-4"><span className="text-slate-500">{t('accounts.totalCredits')}</span><span className="font-bold">{fmt(trial.total_credits)}</span></div>
                <p className={`text-xs font-semibold ${Math.abs(Number(trial.total_debits) - Number(trial.total_credits)) < 0.01 ? 'text-emerald-600' : 'text-crimson-600'}`}>
                  {Math.abs(Number(trial.total_debits) - Number(trial.total_credits)) < 0.01 ? t('accounts.balanced') : t('accounts.outOfBalance')}
                </p>
              </>
            )}
          </Card>
          <Card className="p-5">
            <h2 className="font-semibold text-slate-800 mb-4">{t('accounts.incomeStatement')}</h2>
            {pnl && (
              <>
                <div className="flex justify-between text-sm mb-2"><span className="text-slate-500">{t('accounts.income')}</span><span className="font-bold text-emerald-600">{fmt(pnl.income)}</span></div>
                <div className="flex justify-between text-sm mb-2"><span className="text-slate-500">{t('accounts.expenses')}</span><span className="font-bold text-crimson-600">{fmt(pnl.expenses)}</span></div>
                <div className="flex justify-between text-base border-t border-slate-100 pt-2"><span className="font-semibold">{t('accounts.netProfit')}</span><span className="font-extrabold text-navy">{fmt(pnl.net_profit)}</span></div>
              </>
            )}
          </Card>
        </div>
      )}

      {tab === 'transfer' && (
        <Card className="p-5 max-w-lg">
          <h2 className="font-semibold text-slate-800 mb-4">{t('accounts.transferBetween')}</h2>
          <form onSubmit={doTransfer} className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div><label className={labelCls}>{t('accounts.fromAccount')}</label>
              <select value={transfer.from} onChange={(e) => setTransfer({ ...transfer, from: e.target.value })} className={inputCls} required>
                <option value="">{t('accounts.select')}</option>
                {accounts.map((a) => <option key={a.id} value={a.id}>{a.name} ({a.code})</option>)}
              </select></div>
            <div><label className={labelCls}>{t('accounts.toAccount')}</label>
              <select value={transfer.to} onChange={(e) => setTransfer({ ...transfer, to: e.target.value })} className={inputCls} required>
                <option value="">{t('accounts.select')}</option>
                {accounts.map((a) => <option key={a.id} value={a.id}>{a.name} ({a.code})</option>)}
              </select></div>
            <div><label className={labelCls}>{t('common.amount')}</label><input type="number" step="0.01" min="0.01" value={transfer.amount} onChange={(e) => setTransfer({ ...transfer, amount: e.target.value })} className={inputCls} placeholder="0.00" required /></div>
            <div><label className={labelCls}>{t('common.date')}</label><input type="date" required value={transfer.date} onChange={(e) => setTransfer({ ...transfer, date: e.target.value })} className={inputCls} /></div>
            <div className="sm:col-span-2"><label className={labelCls}>{t('accounts.description')}</label><input value={transfer.description} onChange={(e) => setTransfer({ ...transfer, description: e.target.value })} className={inputCls} placeholder={t('accounts.optional')} /></div>
            <div className="sm:col-span-2"><PrimaryBtn type="submit" disabled={busy}>{busy ? t('accounts.transferring') : t('accounts.transfer')}</PrimaryBtn></div>
          </form>
        </Card>
      )}

      {tab === 'statement' && (
        <div className="space-y-4">
          <Card className="p-4 max-w-sm">
            <label className={labelCls}>{t('accounts.account')}</label>
            <select value={stmtAccount} onChange={(e) => { setStmtAccount(e.target.value); loadStatement(e.target.value) }} className={inputCls}>
              <option value="">{t('accounts.selectAccount')}</option>
              {accounts.map((a) => <option key={a.id} value={a.id}>{a.name} ({a.code})</option>)}
            </select>
          </Card>
          {stmt && (
            <Card className="p-5">
              <div className="flex items-center justify-between mb-4">
                <div>
                  <h2 className="font-semibold text-slate-800">{stmt.account.name}</h2>
                  <p className="text-xs text-slate-500">{t('accounts.openingCurrent').replace('{opening}', fmt(stmt.opening_balance)).replace('{current}', fmt(stmt.balance))}</p>
                </div>
                <span className="text-lg font-extrabold text-navy">{fmt(stmt.balance)}</span>
              </div>
              <TableShell>
                <thead>
                  <tr className="border-b border-slate-100 bg-slate-50/60">
                    <th className={thCls}>{t('common.date')}</th><th className={thCls}>{t('accounts.description')}</th><th className={thCls}>{t('accounts.reference')}</th>
                    <th className={`${thCls} text-right`}>{t('accounts.debit')}</th><th className={`${thCls} text-right`}>{t('accounts.credit')}</th><th className={`${thCls} text-right`}>{t('customers.balance')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {stmt.items.map((it) => (
                    <tr key={it.id} className="hover:bg-slate-50">
                      <td className={`${tdCls} text-slate-500`}>{dt(it.date)}</td>
                      <td className={`${tdCls} text-slate-700`}>{it.description || '—'}</td>
                      <td className={`${tdCls} text-slate-500`}>{it.reference || '—'}</td>
                      <td className={`${tdCls} text-right`}>{it.type === 'debit' ? fmt(it.amount) : ''}</td>
                      <td className={`${tdCls} text-right`}>{it.type === 'credit' ? fmt(it.amount) : ''}</td>
                      <td className={`${tdCls} text-right font-semibold`}>{fmt(it.balance)}</td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
              {stmt.items.length === 0 && <EmptyState label={t('accounts.noTransactions')} />}
            </Card>
          )}
        </div>
      )}
    </div>
  )
}
